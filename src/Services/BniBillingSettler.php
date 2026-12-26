<?php

namespace ESolution\BNIPayment\Services;

use ElgiborSolution\Support\Payments\Amount;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\BNIPayment\Events\BniBillingPaid;
use ESolution\BNIPayment\Events\BniPaymentMismatch;
use ESolution\BNIPayment\Models\BniBilling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The single place that marks a BniBilling paid (callbacks, reconcile, QRIS query).
 * Locks the row, requires success status + the billing type's amount rule (bcmath), and fires
 * BniBillingPaid / BniPaymentMismatch once, after the outermost commit.
 */
final class BniBillingSettler
{
    /**
     * @param  Builder  $billing  query selecting the bill (row is locked)
     * @param  array  $statusAttributes  applied whenever the bill exists and is not yet paid
     * @param  array  $paidAttributes  applied (with status attributes) only when marked paid
     * @return string unmatched|already_paid|pending|partial|mismatch|paid
     */
    public static function apply(
        Builder $billing,
        string $channel,
        string $paidAmount,
        bool $success,
        array $statusAttributes = [],
        array $paidAttributes = [],
        array $payload = [],
        $tenantId = null,
    ): string {
        // Callers without a route tenant (queryPayment, reconcile) settle for the current tenant, so the idempotency key stays per tenant.
        $tenantId ??= app(TenantResolver::class)->current();

        return DB::transaction(function () use ($billing, $channel, $paidAmount, $success, $statusAttributes, $paidAttributes, $payload, $tenantId) {
            /** @var BniBilling|null $bill */
            $bill = $billing->lockForUpdate()->first();

            $outcome = match (true) {
                ! $bill => 'unmatched',
                $bill->paid_at !== null => 'already_paid',
                ! $success => 'pending',
                default => self::amountOutcome($bill, $paidAmount, $payload),
            };

            if ($bill && $outcome !== 'already_paid') {
                $attributes = match ($outcome) {
                    // Installment: store the running total, not just the last instalment (validated by amountOutcome).
                    'paid' => strtolower((string) $bill->billing_type) === 'i'
                        ? ['payment_amount' => self::cumulative($paidAmount, $payload)] + $statusAttributes + $paidAttributes
                        : $statusAttributes + $paidAttributes,
                    'partial' => $statusAttributes + ['payment_amount' => self::cumulative($paidAmount, $payload)],
                    default => $statusAttributes,
                };
                if ($attributes) {
                    $bill->update($attributes);
                }
            }

            if ($outcome === 'paid') {
                // Built now so the snapshot is the settled row (amounts were checked by amountOutcome()).
                $paid = new BniBillingPaid($bill, $tenantId, $channel, $payload);
                DB::afterCommit(fn () => event($paid));
            } elseif ($outcome === 'mismatch') {
                Log::warning('[BNI Payment] amount mismatch, bill not marked paid', [
                    'channel' => $channel,
                    'trx_id' => $bill->trx_id,
                    'billed' => $bill->trx_amount,
                    'paid' => $paidAmount,
                ]);
                DB::afterCommit(fn () => event(new BniPaymentMismatch($bill, $paidAmount, $payload, $tenantId)));
            }

            return $outcome;
        });
    }

    /**
     * BNI eCollection billing_type rules (trx_amount = billed amount), per BNI eCollection
     * Technical Specification v3.0.3, section 3.6 + Appendix A-D:
     *  c (closed) / qris / unknown: paid == trx_amount
     *  empty billing_type: BNI opens it when trx_amount is 0, else closes it
     *  o (open): any positive amount
     *  m, n (minimum, open minimum): paid >= trx_amount
     *  x (open maximum): 0 < paid <= trx_amount
     *  i (installment): cumulative paid >= trx_amount, else 'partial' (amount recorded, not paid)
     *
     * @return string paid|partial|mismatch
     */
    public static function amountOutcome(BniBilling $bill, string $paidAmount, array $payload = []): string
    {
        $billed = (string) $bill->trx_amount;
        $vsBill = BniCallbackVerifier::compareAmounts($paidAmount, $billed);
        $positive = BniCallbackVerifier::compareAmounts($paidAmount, '0') === 1;

        $type = strtolower((string) $bill->billing_type);
        if ($type === '' && BniCallbackVerifier::compareAmounts($billed, '0') === 0) {
            $type = 'o';
        }

        // PaymentReceived carries at most two decimals (Amount::normalize); a finer amount is never a valid payment.
        if (! self::normalizable($paidAmount) || ($type === 'i' && ! self::normalizable(self::cumulative($paidAmount, $payload)))) {
            return 'mismatch';
        }

        $ok = match ($type) {
            'o' => $positive,
            'm', 'n' => $vsBill !== null && $vsBill >= 0,
            'x' => $positive && $vsBill !== null && $vsBill <= 0,
            'i' => null,
            default => $vsBill === 0,
        };

        if ($ok === null) { // installment
            $cumulative = BniCallbackVerifier::compareAmounts(self::cumulative($paidAmount, $payload), $billed);

            return match (true) {
                $cumulative !== null && $cumulative >= 0 => 'paid',
                $positive => 'partial',
                default => 'mismatch',
            };
        }

        return $ok ? 'paid' : 'mismatch';
    }

    private static function normalizable(string $amount): bool
    {
        try {
            Amount::normalize($amount);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    private static function cumulative(string $paidAmount, array $payload): string
    {
        return (string) ($payload['cumulative_payment_amount'] ?? $paidAmount);
    }

    /** Provider date string -> 'Y-m-d H:i:s', falling back to now. */
    public static function date(?string $value): string
    {
        $time = $value ? strtotime($value) : false;

        return date('Y-m-d H:i:s', $time ?: time());
    }
}
