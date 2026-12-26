<?php

namespace ESolution\BNIPayment\Tests;

use ESolution\BNIPayment\Events\BniBillingPaid;
use ESolution\BNIPayment\Events\BniVaNotificationReceived;
use ESolution\BNIPayment\Models\BniBilling;
use ESolution\BNIPayment\Services\BniEnc;
use Illuminate\Support\Facades\Event;

class CallbackSecurityTest extends TestCase
{
    private const QRIS_CLIENT = 'QRIS-CLIENT';
    private const QRIS_SECRET = 'qris-client-secret';
    private const VA_CLIENT = '320';
    private const VA_SECRET = 'va-shared-secret';
    private const NOTIFY_PATH = '/api/bni/t1/snap/v1.0/qr/qr-mpm-notify';
    private const MISMATCH_EVENT = 'ESolution\\BNIPayment\\Events\\BniPaymentMismatch';

    private static $privateKey;
    private string $pubKeyRelPath = 'bni-test-callback-public.pem';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);

        self::$privateKey ??= openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        file_put_contents(base_path($this->pubKeyRelPath), openssl_pkey_get_details(self::$privateKey)['key']);

        $app['config']->set('bni.callback', [
            self::QRIS_CLIENT => [
                'client_secret' => self::QRIS_SECRET,
                'public_key_path' => $this->pubKeyRelPath,
                'signature_type' => 1,
            ],
        ]);
        $app['config']->set('bni.va_callback', [self::VA_CLIENT => self::VA_SECRET]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        BniBilling::create([
            'trx_id' => 'INV-1',
            'trx_amount' => '15000.00',
            'qris_reference_no' => 'REF-1',
            'billing_type' => 'qris',
        ]);
        BniBilling::create([
            'trx_id' => 'VA-1',
            'trx_amount' => '150000',
            'billing_type' => 'c',
        ]);
    }

    // ---------- helpers ----------

    private function ts(int $offsetSeconds = 0): string
    {
        return now()->addSeconds($offsetSeconds)->format('Y-m-d\TH:i:sP');
    }

    private function qrisToken(): string
    {
        $ts = $this->ts();
        openssl_sign(self::QRIS_CLIENT . '|' . $ts, $sig, self::$privateKey, OPENSSL_ALGO_SHA256);

        $res = $this->postJson('/api/bni/t1/snap/v1.0/access-token/b2b', ['grantType' => 'client_credentials'], [
            'X-CLIENT-KEY' => self::QRIS_CLIENT,
            'X-TIMESTAMP' => $ts,
            'X-SIGNATURE' => base64_encode($sig),
        ]);
        $res->assertOk();

        return $res->json('accessToken');
    }

    private function qrisBody(string $status = '00', string $amount = '15000.00'): array
    {
        return [
            'originalReferenceNo' => 'REF-1',
            'originalPartnerReferenceNo' => 'INV-1',
            'latestTransactionStatus' => $status,
            'transactionStatusDesc' => 'Success',
            'amount' => ['value' => $amount, 'currency' => 'IDR'],
            'additionalInfo' => ['paidTime' => '2026-12-25T10:00:00+07:00'],
        ];
    }

    private function sign(array $body, string $token, string $ts): string
    {
        $hash = strtolower(hash('sha256', json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));

        return base64_encode(hash_hmac('sha512', "POST:" . self::NOTIFY_PATH . ":$token:$hash:$ts", self::QRIS_SECRET, true));
    }

    private function notify(array $body, string $token, ?string $ts = null, ?string $signature = null)
    {
        $ts ??= $this->ts();

        return $this->postJson(self::NOTIFY_PATH, $body, [
            'Authorization' => 'Bearer ' . $token,
            'X-TIMESTAMP' => $ts,
            'X-SIGNATURE' => $signature ?? $this->sign($body, $token, $ts),
            'X-EXTERNAL-ID' => (string) random_int(1, PHP_INT_MAX),
        ]);
    }

    private function vaPayload(array $override = []): array
    {
        return array_merge([
            'trx_id' => 'VA-1',
            'virtual_account' => '8320000000000001',
            'customer_name' => 'Tester',
            'trx_amount' => '150000',
            'payment_amount' => '150000',
            'cumulative_payment_amount' => '150000',
            'payment_ntb' => 'NTB-1',
            'datetime_payment' => '2026-12-25 10:00:00',
        ], $override);
    }

    // ---------- QRIS ----------

    public function test_qris_forged_signature_is_rejected_before_any_side_effect(): void
    {
        Event::fake();
        $token = $this->qrisToken();

        $res = $this->notify($this->qrisBody(), $token, null, base64_encode(random_bytes(64)));

        $res->assertStatus(401);
        $this->assertNull(BniBilling::where('trx_id', 'INV-1')->first()->paid_at);
        $this->assertDatabaseCount('bni_payment_logs', 0);
        Event::assertNotDispatched(BniBillingPaid::class);
    }

    public function test_qris_stale_timestamp_is_rejected(): void
    {
        Event::fake();
        $token = $this->qrisToken();

        // correctly signed, but 10 minutes old
        $res = $this->notify($this->qrisBody(), $token, $this->ts(-600));

        $this->assertContains($res->status(), [400, 401]);
        $this->assertNull(BniBilling::where('trx_id', 'INV-1')->first()->paid_at);
        Event::assertNotDispatched(BniBillingPaid::class);
    }

    public function test_qris_valid_callback_marks_paid_once(): void
    {
        Event::fake();
        $token = $this->qrisToken();

        $this->notify($this->qrisBody(), $token)->assertOk()->assertJson(['responseCode' => '2005200']);

        $billing = BniBilling::where('trx_id', 'INV-1')->first();
        $this->assertNotNull($billing->paid_at);
        $this->assertSame('00', $billing->qris_status);
        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
    }

    public function test_qris_replay_does_not_double_fire(): void
    {
        Event::fake();
        $token = $this->qrisToken();
        $body = $this->qrisBody();

        $this->notify($body, $token)->assertOk();
        $this->notify($body, $token)->assertOk()->assertJson(['responseCode' => '2005200']);
        $this->notify($body, $token)->assertOk();

        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
    }

    public function test_qris_amount_mismatch_is_not_marked_paid(): void
    {
        Event::fake();
        $token = $this->qrisToken();

        $this->notify($this->qrisBody('00', '1.00'), $token)->assertOk();

        $this->assertNull(BniBilling::where('trx_id', 'INV-1')->first()->paid_at);
        Event::assertNotDispatched(BniBillingPaid::class);
        Event::assertDispatched(self::MISMATCH_EVENT);
    }

    public function test_qris_non_success_status_is_not_marked_paid(): void
    {
        Event::fake();
        $token = $this->qrisToken();

        $this->notify($this->qrisBody('03'), $token)->assertOk();

        $billing = BniBilling::where('trx_id', 'INV-1')->first();
        $this->assertNull($billing->paid_at);
        $this->assertSame('03', $billing->qris_status);
        Event::assertNotDispatched(BniBillingPaid::class);
    }

    public function test_qris_access_token_with_stale_timestamp_is_rejected(): void
    {
        $ts = $this->ts(-600);
        openssl_sign(self::QRIS_CLIENT . '|' . $ts, $sig, self::$privateKey, OPENSSL_ALGO_SHA256);

        $this->postJson('/api/bni/t1/snap/v1.0/access-token/b2b', [], [
            'X-CLIENT-KEY' => self::QRIS_CLIENT,
            'X-TIMESTAMP' => $ts,
            'X-SIGNATURE' => base64_encode($sig),
        ])->assertStatus(401);
    }

    public function test_qris_asymmetric_signature_type_2(): void
    {
        Event::fake();
        config(['bni.callback.' . self::QRIS_CLIENT . '.signature_type' => 2]);
        $token = $this->qrisToken();
        $body = $this->qrisBody();
        $ts = $this->ts();
        $hash = strtolower(hash('sha256', json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
        openssl_sign('POST:' . self::NOTIFY_PATH . ":$hash:$ts", $sig, self::$privateKey, OPENSSL_ALGO_SHA256);

        // HMAC signature is not accepted when the client is configured for RSA
        $this->notify($body, $token, $ts)->assertStatus(401);
        $this->notify($body, $token, $ts, base64_encode($sig))->assertOk();

        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
    }

    public function test_qris_signature_over_raw_escaped_body_is_accepted(): void
    {
        Event::fake();
        $token = $this->qrisToken();
        $body = $this->qrisBody();
        $body['transactionStatusDesc'] = 'Café 12/2026';
        $raw = json_encode($body); // default flags: escapes "/" as "\/" and "é" as "\u00e9"
        $this->assertStringContainsString('\\/', $raw);
        $ts = $this->ts();
        $sig = base64_encode(hash_hmac('sha512', 'POST:' . self::NOTIFY_PATH . ":$token:" . hash('sha256', $raw) . ":$ts", self::QRIS_SECRET, true));

        $this->call('POST', self::NOTIFY_PATH, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'HTTP_X_TIMESTAMP' => $ts,
            'HTTP_X_SIGNATURE' => $sig,
        ], $raw)->assertOk();

        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
    }

    public function test_qris_non_idr_currency_is_rejected(): void
    {
        Event::fake();
        $token = $this->qrisToken();
        $body = $this->qrisBody();
        $body['amount']['currency'] = 'USD';

        $this->notify($body, $token)->assertStatus(400);
        Event::assertNotDispatched(BniBillingPaid::class);
    }

    // ---------- VA ----------

    public function test_va_notification_without_valid_encryption_is_rejected(): void
    {
        Event::fake();

        foreach (['/bni/va/callback', '/bni/va/payment-notification'] as $url) {
            $this->postJson($url, ['client_id' => self::VA_CLIENT, 'data' => BniEnc::encrypt($this->vaPayload(), self::VA_CLIENT, 'wrong-secret')])
                ->assertStatus(401)->assertJson(['status' => '999']);
            $this->postJson($url, ['client_id' => self::VA_CLIENT, 'trx_id' => 'VA-1', 'payment_amount' => '150000'])
                ->assertStatus(401);
        }

        $this->assertDatabaseCount('bni_payment_logs', 0);
        $this->assertNull(BniBilling::where('trx_id', 'VA-1')->first()->paid_at);
        Event::assertNotDispatched(BniVaNotificationReceived::class);
        Event::assertNotDispatched(BniBillingPaid::class);
    }

    public function test_va_valid_notification_marks_paid_once_and_replay_is_noop(): void
    {
        Event::fake();
        $body = ['client_id' => self::VA_CLIENT, 'data' => BniEnc::encrypt($this->vaPayload(), self::VA_CLIENT, self::VA_SECRET)];

        $this->postJson('/bni/va/payment-notification', $body)->assertOk()->assertJson(['status' => '000']);
        $this->postJson('/bni/va/payment-notification', $body)->assertOk()->assertJson(['status' => '000']);
        $this->postJson('/bni/va/callback', $body)->assertOk()->assertJson(['status' => '000']);

        $billing = BniBilling::where('trx_id', 'VA-1')->first();
        $this->assertNotNull($billing->paid_at);
        $this->assertSame('NTB-1', $billing->payment_ntb);
        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
        Event::assertDispatchedTimes(BniVaNotificationReceived::class, 1);
        Event::assertDispatched(BniVaNotificationReceived::class, fn ($e) => $e->payload['trx_id'] === 'VA-1');
    }

    public function test_va_amount_mismatch_is_not_marked_paid(): void
    {
        Event::fake();
        $body = ['client_id' => self::VA_CLIENT, 'data' => BniEnc::encrypt($this->vaPayload(['payment_amount' => '1000']), self::VA_CLIENT, self::VA_SECRET)];

        $this->postJson('/bni/va/callback', $body)->assertOk();

        $this->assertNull(BniBilling::where('trx_id', 'VA-1')->first()->paid_at);
        Event::assertNotDispatched(BniBillingPaid::class);
        Event::assertDispatched(self::MISMATCH_EVENT);
    }

    public function test_va_ciphertext_is_never_logged_or_persisted(): void
    {
        config(['bni.logging.enabled' => true]);
        $logged = [];
        \Illuminate\Support\Facades\Log::listen(function ($e) use (&$logged) {
            $logged[] = json_encode($e->context);
        });
        $cipher = BniEnc::encrypt($this->vaPayload(), self::VA_CLIENT, self::VA_SECRET);

        $this->postJson('/bni/va/callback', ['client_id' => self::VA_CLIENT, 'data' => $cipher])->assertOk();

        $this->assertNotEmpty($logged);
        $needle = json_encode($cipher);
        foreach ($logged as $context) {
            $this->assertStringNotContainsString(trim($needle, '"'), $context);
        }
        foreach (['bni_payment_logs', 'bni_callback_logs'] as $table) {
            $this->assertStringNotContainsString(trim($needle, '"'), json_encode(\DB::table($table)->get()));
        }
    }

    public function test_va_installment_partial_then_complete(): void
    {
        Event::fake();
        BniBilling::where('trx_id', 'VA-1')->update(['billing_type' => 'i']);
        $send = fn (array $o) => $this->postJson('/bni/va/callback', ['client_id' => self::VA_CLIENT, 'data' => BniEnc::encrypt($this->vaPayload($o), self::VA_CLIENT, self::VA_SECRET)])->assertOk();

        $send(['payment_amount' => '50000', 'cumulative_payment_amount' => '50000', 'payment_ntb' => 'NTB-A']);
        $bill = BniBilling::where('trx_id', 'VA-1')->first();
        $this->assertNull($bill->paid_at);
        $this->assertSame('50000', $bill->payment_amount);

        $send(['payment_amount' => '100000', 'cumulative_payment_amount' => '150000', 'payment_ntb' => 'NTB-B']);
        $this->assertNotNull(BniBilling::where('trx_id', 'VA-1')->first()->paid_at);
        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
        Event::assertNotDispatched(self::MISMATCH_EVENT);
    }

    public function test_va_installment_paid_stores_cumulative_amount(): void
    {
        Event::fake();
        BniBilling::where('trx_id', 'VA-1')->update(['billing_type' => 'i']);
        $send = fn (array $o) => $this->postJson('/bni/va/callback', ['client_id' => self::VA_CLIENT, 'data' => BniEnc::encrypt($this->vaPayload($o), self::VA_CLIENT, self::VA_SECRET)])->assertOk();

        $send(['payment_amount' => '40000', 'cumulative_payment_amount' => '40000', 'payment_ntb' => 'NTB-A']);
        $send(['payment_amount' => '60000', 'cumulative_payment_amount' => '100000', 'payment_ntb' => 'NTB-B']);
        $this->assertSame('100000', BniBilling::where('trx_id', 'VA-1')->first()->payment_amount);

        $send(['payment_amount' => '50000', 'cumulative_payment_amount' => '150000', 'payment_ntb' => 'NTB-C']);
        $bill = BniBilling::where('trx_id', 'VA-1')->first();
        $this->assertNotNull($bill->paid_at);
        $this->assertSame('150000', $bill->payment_amount);
        $this->assertSame('NTB-C', $bill->payment_ntb);
        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
    }

    // ---------- routes ----------

    public function test_mock_routes_are_disabled_by_default(): void
    {
        $this->postJson('/bni/va/mock-create', [])->assertNotFound();
    }
}
