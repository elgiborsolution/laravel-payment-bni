<?php

namespace ESolution\BNIPayment\Services;

use ESolution\BNIPayment\Events\BniBillingPaid;
use ESolution\BNIPayment\Events\BniPaymentMismatch;
use ESolution\BNIPayment\Models\BniBilling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The single place that marks a BniBilling paid (callbacks, reconcile, QRIS query).
 * Locks the row, requires success status + exact amount (bcmath), and fires
 * BniBillingPaid / BniPaymentMismatch once, after the outermost commit.
 */
final class BniBillingSettler
{
    /**
     * @param  Builder  $billing  query selecting the bill (row is locked)
     * @param  array  $statusAttributes  applied whenever the bill exists and is not yet paid
     * @param  array  $paidAttributes  applied (with status attributes) only when marked paid
     * @return string unmatched|already_paid|pending|mismatch|paid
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
        return DB::transaction(function () use ($billing, $channel, $paidAmount, $success, $statusAttributes, $paidAttributes, $payload, $tenantId) {
            /** @var BniBilling|null $bill */
            $bill = $billing->lockForUpdate()->first();

            $outcome = match (true) {
                ! $bill => 'unmatched',
                $bill->paid_at !== null => 'already_paid',
                ! $success => 'pending',
                ! BniCallbackVerifier::amountsMatch($paidAmount, $bill->trx_amount) => 'mismatch',
                default => 'paid',
            };

            if ($bill && $outcome !== 'already_paid') {
                $attributes = $outcome === 'paid' ? $statusAttributes + $paidAttributes : $statusAttributes;
                if ($attributes) {
                    $bill->update($attributes);
                }
            }

            if ($outcome === 'paid') {
                DB::afterCommit(fn () => event(new BniBillingPaid($bill, $tenantId)));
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

    /** Provider date string -> 'Y-m-d H:i:s', falling back to now. */
    public static function date(?string $value): string
    {
        $time = $value ? strtotime($value) : false;

        return date('Y-m-d H:i:s', $time ?: time());
    }
}
