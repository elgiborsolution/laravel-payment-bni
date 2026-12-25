<?php

namespace ESolution\BNIPayment\Http\Controllers;

use ESolution\BNIPayment\Events\BniBillingPaid;
use ESolution\BNIPayment\Events\BniPaymentMismatch;
use ESolution\BNIPayment\Events\BniPaymentReceived;
use ESolution\BNIPayment\Http\Controllers\Concerns\LogsBniControllerActivity;
use ESolution\BNIPayment\Models\BniBilling;
use ESolution\BNIPayment\Models\BniCallbackLog;
use ESolution\BNIPayment\Models\BniPaymentLog;
use ESolution\BNIPayment\Services\BniCallbackVerifier;
use ESolution\BNIPayment\Services\BniEnc;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class BniCallbackController extends Controller
{
    use LogsBniControllerActivity;

    private const AMOUNT_RULE = 'regex:/^\d+(\.\d+)?$/';

    /**
     * BNI eCollection (VA) payment notification: {"client_id": "...", "data": "<BniEnc>"}.
     * Authenticity = successful BniEnc decryption with the client's shared secret, which also
     * enforces BNI's embedded-timestamp window.
     */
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
                'paid_at' => $this->parseDate($paidAt),
            ],
        );

        $this->bniLogResponse($request, 'va.callback.completed', ['channel' => 'va', 'outcome' => $outcome], $startedAt);

        return response()->json(['status' => '000']);
    }

    /** BNI QRIS SNAP MPM payment notify. */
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
        $body = json_decode($request->getContent(), true);
        $body = is_array($body) ? $body : [];

        $valid = BniCallbackVerifier::snapSignatureIsValid(
            $config,
            (string) $request->header('X-SIGNATURE', ''),
            [$path, $pos !== false ? substr($path, $pos) : ''],
            $body,
            $timestamp,
            $token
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
            'amount.currency' => ['required', 'string', 'size:3'],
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
                'paid_at' => $this->parseDate($body['additionalInfo']['paidTime'] ?? null),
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
     * The unique external_id insert is the idempotency gate; the billing row is locked so
     * concurrent deliveries cannot both mark it paid. Events fire only after commit.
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
                    DB::afterCommit(fn () => event(new BniPaymentReceived($payload, $paymentLog->id)));
                }

                $bill = $billing()->lockForUpdate()->first();

                $outcome = match (true) {
                    ! $bill => 'unmatched',
                    $bill->paid_at !== null => 'already_paid',
                    ! $success => 'pending',
                    ! BniCallbackVerifier::amountsMatch($paidAmount, $bill->trx_amount) => 'mismatch',
                    default => 'paid',
                };

                if (in_array($outcome, ['pending', 'mismatch', 'paid'], true)) {
                    $bill->update($outcome === 'paid' ? $statusAttributes + $paidAttributes : $statusAttributes);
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

                $callbackLog->update(['outcome' => $outcome]);

                return $outcome;
            });
        } catch (UniqueConstraintViolationException) {
            return 'duplicate';
        }
    }

    private function parseDate(?string $value): string
    {
        $time = $value ? strtotime($value) : false;

        return date('Y-m-d H:i:s', $time ?: time());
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
