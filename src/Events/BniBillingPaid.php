<?php

namespace ESolution\BNIPayment\Events;

use DateTimeImmutable;
use ElgiborSolution\Support\Payments\Amount;
use ElgiborSolution\Support\Payments\DerivesIdempotencyKey;
use ElgiborSolution\Support\Payments\PaymentReceived;
use ESolution\BNIPayment\Models\BniBilling;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A bill became paid (callback, reconcile or queryPayment), fired once after commit by BniBillingSettler.
 * Getters return values captured when the event was built (inside the settling transaction); they never
 * read $billing, so queued listeners see the settled values even if the row changes later.
 */
class BniBillingPaid implements PaymentReceived
{
    // No SerializesModels: a queued listener must not re-fetch the bill (row may be gone, or the worker may be on another tenant DB).
    use DerivesIdempotencyKey, Dispatchable, InteractsWithSockets;

    public readonly string $channel;

    public readonly string $reference;

    public readonly string $amount;

    public readonly string $currency;

    public readonly DateTimeImmutable $paidAt;

    public readonly ?string $tenant;

    /** @var array<string, mixed> */
    public readonly array $payload;

    /**
     * @param  BniBilling  $billing  kept for 2.x listeners (serialized as the settled row, not re-fetched); the getters never read it
     * @param  string|null  $channel  va|qris (null: qris when the bill has a QRIS reference, else va)
     * @param  array<string, mixed>  $payload  verified provider data (decrypted VA data or the QRIS body)
     */
    public function __construct(public BniBilling $billing, public $tenantId = null, ?string $channel = null, array $payload = [])
    {
        $this->channel = $channel ?? ($billing->qris_reference_no ? 'qris' : 'va');
        $this->reference = (string) $billing->trx_id;
        // payment_amount is the cumulative total for installment bills (BniBillingSettler)
        $this->amount = Amount::normalize((string) $billing->payment_amount);
        $this->currency = (string) ($payload['amount']['currency'] ?? 'IDR');
        $this->paidAt = $billing->paid_at?->toDateTimeImmutable() ?? new DateTimeImmutable;
        $this->tenant = in_array((string) $tenantId, ['', 'default'], true) ? null : (string) $tenantId;
        $this->payload = $payload;
    }

    public function provider(): string
    {
        return 'bni';
    }

    public function channel(): string
    {
        return $this->channel;
    }

    public function reference(): string
    {
        return $this->reference;
    }

    public function amount(): string
    {
        return $this->amount;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    /** Every BNI bill is stored before it is paid, and the settler checks the amount against it. */
    public function verified(): bool
    {
        return true;
    }

    public function paidAt(): DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function tenant(): ?string
    {
        return $this->tenant;
    }

    public function raw(): array
    {
        return $this->payload;
    }
}
