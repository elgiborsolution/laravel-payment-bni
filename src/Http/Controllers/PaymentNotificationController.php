<?php

namespace ESolution\BNIPayment\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Kept for backward compatibility; same verified + idempotent handling as the VA callback. */
class PaymentNotificationController extends Controller
{
    public function receive(Request $request)
    {
        return app(BniCallbackController::class)->va($request);
    }
}
