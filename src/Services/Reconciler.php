<?php

namespace ESolution\BNIPayment\Services;

use Carbon\CarbonImmutable;
use ESolution\BNIPayment\Models\BniBilling;
use ESolution\BNIPayment\Clients\BniVaClient;
use ESolution\BNIPayment\Exceptions\BniApiException;
use ESolution\BNIPayment\Events\BniBillingExpired;

class Reconciler
{
    public function __construct(protected BniVaClient $va) {}

    public function reconcile(int $limit = 100, $clientId = '', $prefix = '', $secret = ''): array
    {
        $now = CarbonImmutable::now();
        $targets = BniBilling::whereNull('paid_at')
            ->where(function ($q) use ($now) {
                $q->whereNull('expired_at')->orWhere('expired_at', '>', $now->subDay());
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $results = ['processed' => 0, 'paid' => 0, 'errors' => 0];

        foreach ($targets as $bill) {
            $results['processed']++;
            try {
                $res = $this->va->inquiryVa($bill->trx_id, $clientId, $prefix, $secret);
                $data = $res['data'] ?? $res; // BaseClient returns the decrypted payload itself

                $wasExpired = ! (is_null($bill->getOriginal('expired_at')));

                // Mirror descriptive fields only; amount/payment fields change via BniBillingSettler.
                $bill->virtual_account = $data['virtual_account'] ?? $bill->virtual_account;
                $bill->customer_name = $data['customer_name'] ?? $bill->customer_name;
                $bill->customer_email = $data['customer_email'] ?? $bill->customer_email;
                $bill->customer_phone = $data['customer_phone'] ?? $bill->customer_phone;
                $bill->billing_type = $data['billing_type'] ?? $bill->billing_type;
                $bill->description = $data['description'] ?? $bill->description;
                $bill->va_status = $data['va_status'] ?? $bill->va_status;
                $bill->last_inquiry_at = now();

                $expiredIso = $data['datetime_expired_iso8601'] ?? null;
                if (!empty($expiredIso)) $bill->expired_at = date('Y-m-d H:i:s', strtotime($expiredIso));

                $bill->save();

                $paidAt = $data['datetime_payment_iso8601'] ?? $data['datetime_payment'] ?? null;
                $outcome = BniBillingSettler::apply(
                    BniBilling::whereKey($bill->getKey()),
                    'va',
                    (string) ($data['payment_amount'] ?? ''),
                    ! empty($paidAt), // BNI sets datetime_payment once the VA is paid
                    [],
                    [
                        'payment_amount' => (string) ($data['payment_amount'] ?? ''),
                        'payment_ntb' => $data['payment_ntb'] ?? null,
                        'paid_at' => BniBillingSettler::date($paidAt),
                    ],
                    $data,
                );

                if ($outcome === 'paid') $results['paid']++;

                $bill->refresh();
                if (!$wasExpired && $bill->expired_at && !$bill->paid_at) {
                    event(new BniBillingExpired($bill));
                }
            } catch (BniApiException $e) {
                $results['errors']++;
            }
        }

        return $results;
    }
}
