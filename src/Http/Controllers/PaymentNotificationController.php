<?php

namespace ESolution\BNIPayment\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Kept for backward compatibility; same verified + idempotent handling as the VA callback. */
class PaymentNotificationController extends Controller
{
    /**
     * BNI eCollection (VA) payment notification (legacy path).
     *
     * Same body, BniEnc verification, idempotency and responses as `POST /bni/va/callback`.
     */
    #[\Dedoc\Scramble\Attributes\BodyParameter('client_id', 'BNI eCollection client id (key of `bni.va_callback`).', required: true, type: 'string')]
    #[\Dedoc\Scramble\Attributes\BodyParameter('data', 'BniEnc-encrypted payment payload.', required: true, type: 'string')]
    #[\Dedoc\Scramble\Attributes\Response(200, 'Processed (also for duplicates); 401/400 return `{"status": "999", "message": "..."}`.', type: 'array{status: string}')]
    public function receive(Request $request)
    {
        return app(BniCallbackController::class)->va($request);
    }
}
