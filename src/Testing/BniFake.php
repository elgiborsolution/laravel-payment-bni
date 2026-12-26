<?php

namespace ESolution\BNIPayment\Testing;

use ESolution\BNIPayment\Enums\BniCode;
use ESolution\BNIPayment\Services\BniEnc;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;

/**
 * Test double for the BNI eCollection (VA) and QRIS SNAP hosts, for app and package tests.
 *
 * Fakes HTTP only (`Http::fake` callback), so the real clients run: BniEnc encryption, SNAP token + signatures,
 * `bni_billings` upserts, settlement and events. Only requests to the configured BNI hosts are answered; other
 * hosts fall through to your own `Http::fake` stubs (call `BniFake::fake()` first). Never active unless called.
 */
class BniFake
{
    public const VA_CLIENT_ID = '001';
    public const SNAP_CLIENT_ID = 'BNI-TEST-CLIENT';

    private const OPERATIONS = ['create', 'update', 'inquiry', 'token', 'generate', 'query'];
    private const SNAP_SERVICE = ['token' => '73', 'generate' => '47', 'query' => '51'];

    private static ?string $privatePem = null;

    /** @var array<string, true> access tokens this fake issued */
    private array $tokens = [];

    /** @var array<string, array> VA bills keyed by trx_id */
    private array $vaBills = [];

    /** @var array<string, array> QRIS bills keyed by partnerReferenceNo */
    private array $qrisBills = [];

    /** @var array<string, list<int|string|\Throwable>> */
    private array $failures = [];

    /**
     * Point `config('bni.*')` at generated test credentials and register the HTTP stubs.
     *
     * @param  array<string, mixed>  $overrides  config values relative to `bni.` (dot keys), applied last,
     *                                          e.g. ['callback.BNI-TEST-CLIENT.signature_type' => 2]
     */
    public static function fake(array $overrides = []): static
    {
        if (! app()->runningUnitTests() && ! app()->environment('testing')) {
            throw new \LogicException('BniFake can only be used in tests.');
        }
        [$privatePath, $publicPath] = self::keyFiles();
        $vaSecret = Str::random(32);
        $snapSecret = Str::random(32);

        $config = [
            'client_id' => self::VA_CLIENT_ID,
            'secret' => $vaSecret,
            'va_callback' => [self::VA_CLIENT_ID => $vaSecret],
            'snap.client_id' => self::SNAP_CLIENT_ID,
            'snap.client_key' => self::SNAP_CLIENT_ID,
            'snap.client_secret' => $snapSecret,
            'snap.partner_id' => 'BNI-TEST-PARTNER',
            'snap.signature_type' => 1,
            'snap.private_key_path' => $privatePath,
            'snap.public_key_path' => $publicPath,
            'qris.merchant_id' => '000071000000001',
            'qris.terminal_id' => 'A01',
            // inbound SNAP client (what BNI uses to call the app); same keypair as outbound, for tests only
            'callback' => [self::SNAP_CLIENT_ID => [
                'client_secret' => $snapSecret,
                'public_key_path' => $publicPath,
                'signature_type' => 1,
            ]],
        ];
        foreach ([$config, $overrides] as $values) {
            foreach ($values as $key => $value) {
                config(['bni.' . $key => $value]);
            }
        }

        $fake = new static();
        Http::fake(fn (Request $request) => $fake->handle($request));

        return $fake;
    }

    /**
     * Queue a failure for the next call of an operation.
     *
     * @param  string  $operation  create|update|inquiry (VA), token|generate|query (QRIS)
     * @param  int|string|\Throwable  $with  int = HTTP status; string = BNI business code (VA `status`, e.g. '101',
     *                                      or SNAP `responseCode`, e.g. '4045101'); Throwable = thrown (e.g. ConnectionException)
     */
    public function failNext(string $operation, int|string|\Throwable $with = 500): static
    {
        if (! in_array($operation, self::OPERATIONS, true)) {
            throw new \InvalidArgumentException("Unknown BNI operation [{$operation}], expected one of: " . implode(', ', self::OPERATIONS));
        }
        $this->failures[$operation][] = $with;

        return $this;
    }

    /** Next VA inquiry for $trxId reports it paid (default: full `trx_amount`). */
    public function markVaPaid(string $trxId, ?string $amount = null, ?string $paymentNtb = null): static
    {
        $bill = $this->vaBills[$trxId] ?? ['trx_id' => $trxId, 'trx_amount' => $amount ?? '0'];
        $amount ??= (string) $bill['trx_amount'];
        $this->vaBills[$trxId] = array_merge($bill, [
            'payment_amount' => $amount,
            'cumulative_payment_amount' => $amount,
            'payment_ntb' => $paymentNtb ?? (string) random_int(100000, 999999),
            'datetime_payment' => now()->format('Y-m-d H:i:s'),
            'datetime_payment_iso8601' => now()->toIso8601String(),
        ]);

        return $this;
    }

    /** Next QRIS query for $partnerReferenceNo reports status 00 (default: generated amount). */
    public function markQrisPaid(string $partnerReferenceNo, ?string $amount = null): static
    {
        $bill = $this->qrisBills[$partnerReferenceNo] ?? ['referenceNo' => $this->digits(12), 'amount' => $amount ?? '0.00'];
        $this->qrisBills[$partnerReferenceNo] = array_merge($bill, [
            'status' => '00',
            'paidAmount' => $amount ?? $bill['amount'],
        ]);

        return $this;
    }

    /** @param  null|callable(array $payload): bool  $callback  receives the decrypted VA payload */
    public function assertVaCreated(?callable $callback = null): void
    {
        $this->assertOperation('create', $callback, 'VA create');
    }

    /** @param  null|callable(array $payload): bool  $callback  receives the decrypted VA payload */
    public function assertVaUpdated(?callable $callback = null): void
    {
        $this->assertOperation('update', $callback, 'VA update');
    }

    /** @param  null|callable(array $payload): bool  $callback  receives the decrypted VA payload */
    public function assertVaInquired(?callable $callback = null): void
    {
        $this->assertOperation('inquiry', $callback, 'VA inquiry');
    }

    /** @param  null|callable(array $body): bool  $callback  receives the generate-QR JSON body */
    public function assertQrGenerated(?callable $callback = null): void
    {
        $this->assertOperation('generate', $callback, 'QRIS generate');
    }

    /** @param  null|callable(array $body): bool  $callback  receives the query-payment JSON body */
    public function assertQrQueried(?callable $callback = null): void
    {
        $this->assertOperation('query', $callback, 'QRIS query');
    }

    /** No request reached a BNI host (requests to other hosts are ignored). */
    public function assertNothingSent(): void
    {
        Http::assertNotSent(fn (Request $request) => $this->operation($request) !== null);
    }

    // ---------- internals ----------

    private function assertOperation(string $operation, ?callable $callback, string $label): void
    {
        Assert::assertTrue(
            Http::recorded(fn (Request $r) => $this->operation($r) === $operation
                && ($callback === null || $callback($this->payload($r))))->isNotEmpty(),
            "Expected a matching BNI {$label} request, none was sent."
        );
    }

    /** create|update|inquiry|token|generate|query, or null for non-BNI requests. */
    private function operation(Request $request): ?string
    {
        $url = $request->url();
        foreach ([config('bni.snap.base_url'), config('bni.snap.base_url_staging')] as $base) {
            if ($base && str_starts_with($url, rtrim($base, '/') . '/')) {
                return match (true) {
                    str_ends_with($url, config('bni.qris.path_access_token', '/access-token/b2b')) => 'token',
                    str_ends_with($url, '/qr/qr-mpm-generate') => 'generate',
                    str_ends_with($url, '/qr/qr-mpm-query') => 'query',
                    default => null,
                };
            }
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (in_array($host, [config('bni.hostname'), config('bni.hostname_staging')], true)) {
            return match ($this->payload($request)['type'] ?? null) {
                'updatebilling' => 'update',
                'inquirybilling' => 'inquiry',
                default => 'create',
            };
        }

        return null;
    }

    private function vaSecret(string $clientId): string
    {
        return (string) ((config('bni.va_callback') ?? [])[$clientId] ?? config('bni.secret'));
    }

    /** Decrypted VA payload ([] when it does not decrypt) or SNAP JSON body. */
    private function payload(Request $request): array
    {
        $body = json_decode($request->body(), true) ?: [];
        if (! isset($body['data'], $body['client_id'])) {
            return $body;
        }
        $clientId = (string) $body['client_id'];

        try {
            $data = BniEnc::decrypt((string) $body['data'], $clientId, $this->vaSecret($clientId));
        } catch (\Throwable) {
            $data = null; // wrong key yields garbage that BniEnc cannot parse
        }

        return is_array($data) ? $data : [];
    }

    /** Verifies outbound SNAP auth like BNI: RSA token signature, Bearer token issued here, HMAC/RSA X-SIGNATURE. */
    private function snapAuthError(string $operation, Request $request)
    {
        $header = fn (string $name) => (string) ($request->header($name)[0] ?? '');
        $key = openssl_pkey_get_public(file_get_contents(config('bni.snap.public_key_path')));
        $rsaOk = fn (string $data) => ($raw = base64_decode($header('X-SIGNATURE'), true)) !== false
            && openssl_verify($data, $raw, $key, OPENSSL_ALGO_SHA256) === 1;
        $timestamp = $header('X-TIMESTAMP');
        $service = self::SNAP_SERVICE[$operation];

        if ($operation === 'token') {
            return $rsaOk($header('X-CLIENT-KEY') . '|' . $timestamp)
                ? null
                : Http::response(['responseCode' => "401{$service}00", 'responseMessage' => 'Unauthorized. [Signature]'], 401);
        }

        $stringToSign = 'POST:' . parse_url($request->url(), PHP_URL_PATH);
        $bodyHash = strtolower(hash('sha256', $request->body()));
        $bearer = $header('Authorization');
        if ($bearer === '') { // signature_type 2: RSA, no token
            return $rsaOk("{$stringToSign}:{$bodyHash}:{$timestamp}")
                ? null
                : Http::response(['responseCode' => "401{$service}00", 'responseMessage' => 'Unauthorized. [Signature]'], 401);
        }
        $token = str_starts_with($bearer, 'Bearer ') ? substr($bearer, 7) : '';
        if (! isset($this->tokens[$token])) {
            return Http::response(['responseCode' => "401{$service}01", 'responseMessage' => 'Invalid Token (B2B)'], 401);
        }
        $expected = base64_encode(hash_hmac('sha512', "{$stringToSign}:{$token}:{$bodyHash}:{$timestamp}", (string) config('bni.snap.client_secret'), true));

        return hash_equals($expected, $header('X-SIGNATURE'))
            ? null
            : Http::response(['responseCode' => "401{$service}00", 'responseMessage' => 'Unauthorized. [Signature]'], 401);
    }

    private function handle(Request $request)
    {
        $operation = $this->operation($request);
        if ($operation === null) {
            return null; // not ours: let the app's own stubs answer
        }

        if (! empty($this->failures[$operation])) {
            return $this->failure($operation, array_shift($this->failures[$operation]));
        }
        if (isset(self::SNAP_SERVICE[$operation]) && $error = $this->snapAuthError($operation, $request)) {
            return $error;
        }

        return match ($operation) {
            'token' => Http::response([
                'responseCode' => '2007300',
                'responseMessage' => 'Successful',
                'accessToken' => $this->issueToken(),
                'tokenType' => 'BearerToken',
                'expiresIn' => '900',
            ]),
            'generate' => $this->generate(json_decode($request->body(), true) ?: []),
            'query' => $this->query(json_decode($request->body(), true) ?: []),
            default => $this->va($operation, (string) $request['client_id'], $this->payload($request)),
        };
    }

    private function failure(string $operation, int|string|\Throwable $with)
    {
        if ($with instanceof \Throwable) {
            throw $with;
        }
        $snap = in_array($operation, ['token', 'generate', 'query'], true);
        $service = self::SNAP_SERVICE[$operation] ?? '';

        if (is_int($with)) {
            return Http::response($snap ? ['responseCode' => $with . $service . '00', 'responseMessage' => 'General Error'] : [], $with);
        }

        return $snap
            ? Http::response(['responseCode' => $with, 'responseMessage' => 'Fake error'], (int) substr($with, 0, 3))
            : Http::response(['status' => $with, 'message' => BniCode::describe($with)]);
    }

    private function va(string $operation, string $clientId, array $p)
    {
        if ($p === []) { // undecryptable: wrong client id / secret
            return Http::response(['status' => BniCode::IP_OR_CLIENTID_INVALID->value, 'message' => BniCode::describe('002')]);
        }
        $trxId = (string) ($p['trx_id'] ?? '');
        $known = isset($this->vaBills[$trxId]);
        if ($operation === 'create' && $known) {
            return Http::response(['status' => BniCode::DUPLICATE_BILLING_ID->value, 'message' => BniCode::describe('105')]);
        }
        if ($operation === 'update' && ! $known) {
            return Http::response(['status' => BniCode::BILLING_NOT_FOUND->value, 'message' => BniCode::describe('101')]);
        }

        if ($operation === 'inquiry') {
            if (! isset($this->vaBills[$trxId])) {
                return Http::response(['status' => BniCode::BILLING_NOT_FOUND->value, 'message' => BniCode::describe('101')]);
            }
            $data = array_merge([
                'client_id' => $clientId,
                'trx_amount' => '0',
                'virtual_account' => null,
                'customer_name' => null,
                'customer_email' => null,
                'customer_phone' => null,
                'billing_type' => 'c',
                'description' => null,
                'va_status' => '1',
                'payment_amount' => '0',
                'cumulative_payment_amount' => '0',
                'payment_ntb' => null,
                'datetime_payment' => null,
                'datetime_payment_iso8601' => null,
                'datetime_created' => now()->format('Y-m-d H:i:s'),
                'datetime_expired' => null,
            ], $this->vaBills[$trxId]);
        } else {
            $bill = array_merge($this->vaBills[$trxId] ?? [
                'virtual_account' => $p['virtual_account'] ?? '8' . str_pad($clientId, 3, '0', STR_PAD_LEFT) . $this->digits(12),
            ], array_intersect_key($p, array_flip([
                'trx_id', 'trx_amount', 'billing_type', 'customer_name', 'customer_email', 'customer_phone', 'description', 'datetime_expired',
            ])));
            $this->vaBills[$trxId] = $bill;
            $data = ['virtual_account' => $bill['virtual_account'], 'trx_id' => $trxId];
        }

        return Http::response(['status' => BniCode::SUCCESS->value, 'data' => BniEnc::encrypt($data, $clientId, $this->vaSecret($clientId))]);
    }

    private function generate(array $body)
    {
        $ref = (string) ($body['partnerReferenceNo'] ?? '');
        $bill = $this->qrisBills[$ref] = [
            'referenceNo' => $this->digits(12),
            'amount' => (string) ($body['amount']['value'] ?? '0.00'),
            'billNumber' => $this->digits(10),
            'status' => '03',
        ];

        return Http::response([
            'responseCode' => '2004700',
            'responseMessage' => 'Successful',
            'referenceNo' => $bill['referenceNo'],
            'partnerReferenceNo' => $ref,
            'qrContent' => '00020101021226' . $this->digits(40) . '5303360540' . $bill['amount'] . '6304ABCD',
            'merchantName' => 'TEST MERCHANT',
            'terminalId' => $body['terminalId'] ?? config('bni.qris.terminal_id'),
            'additionalInfo' => ['billNumber' => $bill['billNumber']],
        ]);
    }

    private function query(array $body)
    {
        $ref = (string) ($body['originalPartnerReferenceNo'] ?? '');
        if (! isset($this->qrisBills[$ref])) {
            return Http::response(['responseCode' => '4045101', 'responseMessage' => 'Transaction Not Found'], 404);
        }
        $bill = $this->qrisBills[$ref];
        $paid = $bill['status'] === '00';

        return Http::response([
            'responseCode' => '2005100',
            'responseMessage' => 'Successful',
            'originalReferenceNo' => $bill['referenceNo'],
            'originalPartnerReferenceNo' => $ref,
            'serviceCode' => '51',
            'latestTransactionStatus' => $bill['status'],
            'transactionStatusDesc' => $paid ? 'Success' : 'Pending',
            'paidTime' => $paid ? now()->toIso8601String() : null,
            'amount' => ['value' => $paid ? $bill['paidAmount'] : $bill['amount'], 'currency' => 'IDR'],
            'additionalInfo' => ['billNumber' => $bill['billNumber'] ?? null],
        ]);
    }

    private function issueToken(): string
    {
        $token = Str::random(40);
        $this->tokens[$token] = true;

        return $token;
    }

    private function digits(int $length): string
    {
        return implode('', array_map(fn () => random_int(0, 9), range(1, $length)));
    }

    /** @return array{0: string, 1: string} private + public PEM paths (one RSA key per process) */
    private static function keyFiles(): array
    {
        if (self::$privatePem === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $pem);
            self::$privatePem = $pem;
        }
        $dir = sys_get_temp_dir() . '/bni-fake-' . getmypid();
        is_dir($dir) || mkdir($dir, 0700, true);
        file_put_contents($private = $dir . '/private.pem', self::$privatePem);
        $details = openssl_pkey_get_details(openssl_pkey_get_private(self::$privatePem));
        file_put_contents($public = $dir . '/public.pem', $details['key']);

        return [$private, $public];
    }
}
