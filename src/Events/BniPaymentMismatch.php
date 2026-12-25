<?php

namespace ESolution\BNIPayment\Events;

use ESolution\BNIPayment\Models\BniBilling;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** A verified payment notification whose amount differs from the stored bill. The bill is NOT marked paid. */
class BniPaymentMismatch
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public BniBilling $billing,
        public string $paidAmount,
        public array $payload,
        public $tenantId = null
    ) {}
}
