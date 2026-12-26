<?php

namespace ESolution\BNIPayment\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A new (non-duplicate) verified VA notification, after commit. Not a "paid" signal: an open bill can be
 * notified again after it is paid. Mark invoices paid on BniBillingPaid / PaymentReceived.
 * (Renamed from BniPaymentReceived in 3.0.)
 */
class BniVaNotificationReceived
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public array $payload,
        public int $apiCallId
    ) {}
}
