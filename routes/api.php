<?php

use ElgiborSolution\Support\Http\PackageRoutes;
use ESolution\BNIPayment\Http\Controllers\AuthTokenB2BController;
use ESolution\BNIPayment\Http\Controllers\BniCallbackController;
use ESolution\BNIPayment\Http\Controllers\MockController;
use ESolution\BNIPayment\Http\Controllers\PaymentNotificationController;
use Illuminate\Support\Facades\Route;

// Provider callbacks: public by design, every handler verifies the BNI signature/encryption
// before any DB write or event. webhooks() groups answer in BNI's formats (never the envelope).
PackageRoutes::webhooks('bni', function () {
    Route::post('/bni/va/callback', [BniCallbackController::class, 'va'])->name('bni.va.callback');
    Route::post('/bni/qris/callback', [BniCallbackController::class, 'qris'])->name('bni.qris.callback');
    Route::post('/bni/va/payment-notification', [PaymentNotificationController::class, 'receive'])->name('bni.va.payment_notification');
});

// SNAP tenant routes: the literal `api/` prefix is registered at BNI, so routes.prefix does not apply.
PackageRoutes::webhooks('bni', function () {
    Route::post('/bni/{tenantId}/snap/v1.0/access-token/b2b', [AuthTokenB2BController::class, 'handle']);
    Route::post('/bni/{tenantId}/snap/v1.0/qr/qr-mpm-notify', [BniCallbackController::class, 'qris']);
}, ['prefix' => 'api']);

// Local development only (returns canned responses).
if (config('bni.routes.enabled', true) && config('bni.routes.mock')) {
    Route::post('/bni/va/mock-create', [MockController::class, 'createVa']);
    Route::put('/bni/va/mock-update', [MockController::class, 'updateVa']);
    Route::post('/bni/va/mock-inquiry', [MockController::class, 'inquiryVa']);
}
