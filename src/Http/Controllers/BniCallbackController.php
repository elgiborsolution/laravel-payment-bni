<?php

namespace ESolution\BNIPayment\Http\Controllers;

use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\HeaderParameter;
use ESolution\BNIPayment\Events\BniVaNotificationReceived;
use ESolution\BNIPayment\Http\Controllers\Concerns\LogsBniControllerActivity;
use ESolution\BNIPayment\Models\BniBilling;
use ESolution\BNIPayment\Models\BniCallbackLog;
use ESolution\BNIPayment\Models\BniPaymentLog;
use ESolution\BNIPayment\Services\BniBillingSettler;
use ESolution\BNIPayment\Services\BniCallbackVerifier;
use ESolution\BNIPayment\Services\BniEnc;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class BniCallbackController extends Controller
{
    use LogsBniControllerActivity;

    private const AMOUNT_RULE = 'regex:/^\d+(\.\d+)?$/';

    /**
     * BNI eCollection (VA) payment notification.
     *
     * Body: {"client_id": "...", "data": "<BniEnc>"}. Unauthenticated; authenticity = successful BniEnc
     * decryption of `data` with the client's shared secret (`bni.va_callback`), which also enforces BNI's
     * embedded-timestamp window. Decrypted payload must contain `trx_id`, `payment_amount`, `payment_ntb`.
     * Idempotent: a repeated notification is a no-op. Responds `{"status": "000"}` on success,
     * `{"status": "999", "message": "..."}` with 401 (decrypt failed) or 400 (invalid payload).
     */
    #[BodyParameter('client_id', 'BNI eCollection client id (key of `bni.va_callback`).', required: true, type: 'string')]
    #[BodyParameter('data', 'BniEnc-encrypted payment payload.', required: true, type: 'string')]
    public function va(Request $request)
    {
        $startedAt = microtime(true);
        $this->bniLogRequest($request, 'va.callback.received', ['channel' => 'va']);

        $clientId = (string) $request->input('client_id', '');
        $secret = (config('bni.va_callback') ?? [])[$clientId] ?? null;
        $data = $request->input('data');

        $decoded = null;
        if ($secret && is_string($data)) {
            try {
                $decoded = BniEnc::decrypt($data, $clientId, $secret);
            } catch (\Throwable) {
                $decoded = null;
            }
        }

        if (! is_array($decoded)) {
            return $this->vaReject($request, 401, 'Invalid client_id, secret key or timestamp', 'decrypt_failed', $startedAt);
        }

        $validator = Validator::make($decoded, [
            'trx_id' => ['required', 'string', 'max:100'],
            'payment_amount' => ['required', self::AMOUNT_RULE],
            'payment_ntb' => ['required', 'max:100'],
        ]);
        if ($validator->fails()) {
            return $this->vaReject($request, 400, 'Invalid payload', 'validation_failed', $startedAt);
        }

        $paidAt = $decoded['datetime_payment_iso8601'] ?? $decoded['datetime_payment'] ?? null;

        $outcome = $this->settle(
            channel: 'va',
            externalId: 'va:' . $decoded['trx_id'] . ':' . $decoded['payment_ntb'],
            payload: $decoded,
            request: $request,
            clientId: $clientId,
            billing: fn () => BniBilling::where('trx_id', $decoded['trx_id']),
            paidAmount: (string) $decoded['payment_amount'],
            success: true, // BNI only notifies VA on a completed payment
            statusAttributes: [],
            paidAttributes: [
                'payment_amount' => (string) $decoded['payment_amount'],
                'payment_ntb' => (string) $decoded['payment_ntb'],
                'paid_at' => BniBillingSettler::date($paidAt),
            ],
        );

        $this->bniLogResponse($request, 'va.callback.completed', ['channel' => 'va', 'outcome' => $outcome], $startedAt);

        return response()->json(['status' => '000']);
    }

    /**
     * BNI QRIS SNAP MPM payment notify.
     *
     * Requires `Authorization: Bearer <token>` with an unexpired token issued by the SNAP B2B access-token
     * route, a fresh `X-TIMESTAMP` and a valid `X-SIGNATURE` (HMAC-SHA512 or SHA256withRSA per
     * `bni.callback.<client>.signature_type`). Idempotent per reference + status. Responds SNAP
     * `responseCode`/`responseMessage` (2005200 on success).
     */
    #[HeaderParameter('X-TIMESTAMP', 'ISO-8601 timestamp within `bni.callback_timestamp_tolerance` seconds.', required: true, type: 'string')]
    #[BodyParameter('originalReferenceNo', 'BNI QRIS reference number.', required: true, type: 'string')]
    #[BodyParameter('originalPartnerReferenceNo', 'Merchant reference number.', required: false, type: 'string')]
    #[BodyParameter('latestTransactionStatus', 'SNAP status `00`-`07`; `00` = paid.', required: true, type: 'string')]
    #[BodyParameter('transactionStatusDesc', 'Status description.', required: false, type: 'string')]
    #[BodyParameter('amount', 'Paid amount: {"value": "10000.00", "currency": "IDR"} (value is a decimal string).', required: true, type: 'array{value: string, currency: string}')]
    #[BodyParameter('additionalInfo', 'Provider extras, e.g. `paidTime`.', required: false, type: 'array')]
    public function qris(Request $request, $tenantId = null)
    {
        $startedAt = microtime(true);
        $this->bniLogRequest($request, 'qris.callback.received', ['channel' => 'qris', 'tenant_id' => $tenantId]);

        $this->initializeTenantIfNeeded($tenantId);

        $authorization = (string) $request->header('Authorization', '');
        if (! str_starts_with($authorization, 'Bearer ')) {
            return $this->qrisReject($request, 400, '4005201', 'Invalid Field Format [Authorization]', 'invalid_authorization_header', $tenantId, $startedAt);
        }
        $token = substr($authorization, 7);

        $tokenData = DB::table('bni_access_tokens')
            ->where('token', hash('sha256', $token))
            ->where('expires_at', '>', now())
            ->first();
        if (! $tokenData) {
            return $this->qrisReject($request, 401, '4015201', 'Unauthorized. [Invalid Token (B2B)]', 'token_invalid_or_expired', $tenantId, $startedAt);
        }

        $config = (config('bni.callback') ?? [])[$tokenData->client_id] ?? null;
        if (empty($config)) {
            return $this->qrisReject($request, 401, '4015200', 'Unauthorized. [Unknown client]', 'client_not_configured', $tenantId, $startedAt);
        }

        $timestamp = (string) $request->header('X-TIMESTAMP', '');
        if (! BniCallbackVerifier::timestampIsFresh($timestamp)) {
            return $this->qrisReject($request, 401, '4015200', 'Unauthorized. [Invalid X-TIMESTAMP]', 'timestamp_invalid_or_stale', $tenantId, $startedAt);
        }

        $path = $request->getPathInfo();
        $pos = strpos($path, '/snap/');
        $rawBody = $request->getContent();
        $body = json_decode($rawBody, true);
        $body = is_array($body) ? $body : [];

        $valid = BniCallbackVerifier::snapSignatureIsValid(
            $config,
            (string) $request->header('X-SIGNATURE', ''),
            [$path, $pos !== false ? substr($path, $pos) : ''],
            $body,
            $timestamp,
            $token,
            $rawBody
        );
        if (! $valid) {
            return $this->qrisReject($request, 401, '4015200', 'Unauthorized. [Invalid X-SIGNATURE]', 'signature_invalid', $tenantId, $startedAt);
        }

        $validator = Validator::make($body, [
            'originalReferenceNo' => ['required', 'string', 'max:100'],
            'originalPartnerReferenceNo' => ['nullable', 'string'],
            'latestTransactionStatus' => ['required', 'string', 'in:00,01,02,03,04,05,06,07'],
            'transactionStatusDesc' => ['nullable', 'string'],
            'amount' => ['required', 'array'],
            'amount.value' => ['required', self::AMOUNT_RULE],
            'amount.currency' => ['required', 'string', 'in:IDR'],
            'additionalInfo' => ['nullable', 'array'],
        ]);
        if ($validator->fails()) {
            return $this->qrisReject($request, 400, '4005201', 'Invalid Field Format', 'validation_failed', $tenantId, $startedAt);
        }

        $status = $body['latestTransactionStatus'];

        $outcome = $this->settle(
            channel: 'qris',
            externalId: 'qris:' . $body['originalReferenceNo'] . ':' . $status,
            payload: $body,
            request: $request,
            clientId: (string) $tokenData->client_id,
            billing: fn () => BniBilling::where('qris_reference_no', $body['originalReferenceNo']),
            paidAmount: (string) $body['amount']['value'],
            success: $status === '00',
            statusAttributes: ['qris_status' => $status],
            paidAttributes: [
                'payment_amount' => (string) $body['amount']['value'],
                'paid_at' => BniBillingSettler::date($body['additionalInfo']['paidTime'] ?? null),
            ],
            tenantId: $tenantId,
        );

        $this->bniLogResponse($request, 'qris.callback.completed', ['channel' => 'qris', 'tenant_id' => $tenantId, 'outcome' => $outcome], $startedAt);

        return response()->json([
            'responseCode' => '2005200',
            'responseMessage' => 'Request has been processed successfully',
        ]);
    }

    /**
     * Apply a verified notification exactly once.
     * The unique external_id insert is the idempotency gate; BniBillingSettler does the
     * locked mark-paid and after-commit events.
     *
     * @return string duplicate|unmatched|already_paid|pending|mismatch|paid
     */
    private function settle(
        string $channel,
        string $externalId,
        array $payload,
        Request $request,
        string $clientId,
        \Closure $billing,
        string $paidAmount,
        bool $success,
        array $statusAttributes,
        array $paidAttributes,
        $tenantId = null,
    ): string {
        try {
            return DB::transaction(function () use ($channel, $externalId, $payload, $request, $clientId, $billing, $paidAmount, $success, $statusAttributes, $paidAttributes, $tenantId) {
                $callbackLog = BniCallbackLog::create(['channel' => $channel, 'external_id' => $externalId, 'payload' => $payload]);

                $paymentLog = BniPaymentLog::create([
                    'client_id' => $clientId,
                    'tenant_id' => $tenantId,
                    'channel' => $channel,
                    'callback_payload' => $payload,
                    'response_payload' => ['received' => true],
                    'status' => $channel === 'qris' ? $payload['latestTransactionStatus'] : '000',
                    'amount' => $paidAmount,
                    'ip' => $request->ip(),
                ]);

                if ($channel === 'va') {
                    DB::afterCommit(fn () => event(new BniVaNotificationReceived($payload, $paymentLog->id)));
                }

                $outcome = BniBillingSettler::apply($billing(), $channel, $paidAmount, $success, $statusAttributes, $paidAttributes, $payload, $tenantId);

                $callbackLog->update(['outcome' => $outcome]);

                return $outcome;
            });
        } catch (UniqueConstraintViolationException) {
            return 'duplicate';
        }
    }

    private function vaReject(Request $request, int $http, string $message, string $reason, float $startedAt)
    {
        $this->bniLogResponse($request, 'va.callback.rejected', ['channel' => 'va', 'reason' => $reason], $startedAt);

        return response()->json(['status' => '999', 'message' => $message], $http);
    }

    private function qrisReject(Request $request, int $http, string $code, string $message, string $reason, $tenantId, float $startedAt)
    {
        $this->bniLogResponse($request, 'qris.callback.rejected', ['channel' => 'qris', 'tenant_id' => $tenantId, 'reason' => $reason], $startedAt);

        return response()->json(['responseCode' => $code, 'responseMessage' => $message], $http);
    }

    protected function initializeTenantIfNeeded($tenantId = null): ?object
    {
        if (! $tenantId || ! function_exists('tenancy')) {
            return null;
        }

        try {
            $tenantModel = config('tenancy.tenant_model');
            if (! $tenantModel || ! class_exists($tenantModel)) {
                return null;
            }

            $tenant = $tenantModel::find($tenantId);
            if (! $tenant) {
                return null;
            }

            tenancy()->initialize($tenant);

            return $tenant;
        } catch (\Throwable $e) {
            // never throw from a provider callback
            report($e);

            return null;
        }
    }
}
