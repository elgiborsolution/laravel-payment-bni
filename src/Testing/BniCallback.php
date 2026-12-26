<?php

namespace ESolution\BNIPayment\Testing;

use ESolution\BNIPayment\Models\BniBilling;
use ESolution\BNIPayment\Services\BniEnc;
use ESolution\BNIPayment\Services\BniQrisAuth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Builds correctly encrypted/signed inbound BNI requests for the package routes, using the credentials in
 * `config('bni.*')` (set by BniFake::fake()): VA = BniEnc with the first `bni.va_callback` client; QRIS = Bearer
 * token + X-SIGNATURE for the first `bni.callback` client. Encryption/signing happens in toRequest(), so sending
 * the same builder twice is a real redelivery (same idempotency key). Only for tests.
 */
class BniCallback
{
    private ?string $token = null;

    private bool $legacy = false;

    private function __construct(
        private string $kind,
        private array $payload,
        private ?string $tenantId = null,
    ) {
    }

    /** VA payment notification for $billing (default: full `trx_amount`, new payment_ntb). */
    public static function vaPaid(BniBilling $billing, array $overrides = []): static
    {
        $amount = (string) $billing->trx_amount;

        return new static('va', array_merge([
            'trx_id' => $billing->trx_id,
            'virtual_account' => $billing->virtual_account,
            'customer_name' => $billing->customer_name,
            'trx_amount' => $amount,
            'payment_amount' => $amount,
            'cumulative_payment_amount' => $amount,
            'payment_ntb' => (string) random_int(100000, 999999),
            'datetime_payment' => now()->format('Y-m-d H:i:s'),
            'datetime_payment_iso8601' => now()->toIso8601String(),
        ], $overrides));
    }

    /** QRIS MPM notify with status 00 for $billing (needs `qris_reference_no`, e.g. from generateQr()). */
    public static function qrisPaid(BniBilling $billing, array $overrides = []): static
    {
        return static::qris($billing, '00', $overrides);
    }

    /** QRIS MPM notify with a non-paid status (e.g. 06 failed, 03 pending). */
    public static function qrisFailed(BniBilling $billing, string $status = '06', array $overrides = []): static
    {
        return static::qris($billing, $status, $overrides);
    }

    /** SNAP B2B access-token request as BNI sends it (RSA X-SIGNATURE). */
    public static function accessToken(string $tenantId = 'test'): static
    {
        return new static('token', ['grantType' => 'client_credentials'], $tenantId);
    }

    /** Send QRIS/token requests to the tenant-aware `/api/bni/{tenantId}/snap/...` route instead of `/bni/qris/callback`. */
    public function forTenant(string $tenantId): static
    {
        $this->tenantId = $tenantId;

        return $this;
    }

    /** VA only: target the legacy `/bni/va/payment-notification` route (same handler) instead of `/bni/va/callback`. */
    public function legacy(): static
    {
        $this->legacy = true;

        return $this;
    }

    /** @return array{0: string, 1: string, 2: string, 3: array<string, string>} [method, uri, raw JSON body, headers] */
    public function toRequest(): array
    {
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

        if ($this->kind === 'va') {
            $clientId = (string) array_key_first(config('bni.va_callback') ?? []);
            $body = ['client_id' => $clientId, 'data' => BniEnc::encrypt($this->payload, $clientId, config('bni.va_callback')[$clientId] ?? '')];

            return ['POST', route($this->legacy ? 'bni.va.payment_notification' : 'bni.va.callback', [], false), json_encode($body), $headers];
        }

        $clientId = (string) array_key_first(config('bni.callback') ?? []);
        $client = config('bni.callback')[$clientId] ?? [];
        $auth = new BniQrisAuth(['private_key_path' => config('bni.snap.private_key_path')] + $client);
        $timestamp = now()->format('Y-m-d\TH:i:sP');
        $body = json_encode($this->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($this->kind === 'token') {
            return ['POST', "/api/bni/{$this->tenantId}/snap/v1.0/access-token/b2b", $body, $headers + [
                'X-CLIENT-KEY' => $clientId,
                'X-TIMESTAMP' => $timestamp,
                'X-SIGNATURE' => $auth->signWithPrivateKey($clientId . '|' . $timestamp),
            ]];
        }

        $uri = $this->tenantId ? "/api/bni/{$this->tenantId}/snap/v1.0/qr/qr-mpm-notify" : route('bni.qris.callback', [], false);
        $token = $this->token ??= $this->issueToken($clientId);

        return ['POST', $uri, $body, $headers + [
            'Authorization' => 'Bearer ' . $token,
            'X-TIMESTAMP' => $timestamp,
            'X-SIGNATURE' => $auth->buildRequestSignature('POST', $uri, $body, $timestamp, $token),
            'X-PARTNER-ID' => (string) config('bni.snap.partner_id'),
            'X-EXTERNAL-ID' => (string) random_int(100000000, PHP_INT_MAX),
            'CHANNEL-ID' => '95221',
        ]];
    }

    /**
     * Post the request through the test case's HTTP kernel. QRIS first obtains its Bearer token from the real
     * SNAP B2B token route (`/api/bni/{tenantId}/...`, tenant 'test' unless forTenant()).
     */
    public function send($testCase): TestResponse
    {
        if ($this->kind === 'qris' && $this->token === null) {
            $this->token = (string) static::accessToken($this->tenantId ?? 'test')->send($testCase)->assertOk()->json('accessToken');
        }
        [$method, $uri, $body, $headers] = $this->toRequest();
        $server = [];
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_' . $key] = $value;
        }

        return $testCase->call($method, $uri, [], [], [], $server, $body);
    }

    private static function qris(BniBilling $billing, string $status, array $overrides): static
    {
        return new static('qris', array_replace_recursive([
            'originalReferenceNo' => $billing->qris_reference_no,
            'originalPartnerReferenceNo' => $billing->trx_id,
            'latestTransactionStatus' => $status,
            'transactionStatusDesc' => $status === '00' ? 'Success' : 'Failed',
            'amount' => ['value' => (string) $billing->trx_amount, 'currency' => 'IDR'],
            'additionalInfo' => ['paidTime' => now()->toIso8601String()],
        ], $overrides));
    }

    /** toRequest() without send(): stores a token like AuthTokenB2BController does (SHA-256 hash), on the default connection. */
    private function issueToken(string $clientId): string
    {
        if (! app()->runningUnitTests() && ! app()->environment('testing')) {
            throw new \LogicException('BniCallback can only be used in tests.');
        }
        $token = Str::random(64);
        DB::table('bni_access_tokens')->insert([
            'client_id' => $clientId,
            'token' => hash('sha256', $token),
            'expires_at' => now()->addMinutes((int) config('bni.oauth_timeout_minutes', 15)),
        ]);

        return $token;
    }
}
