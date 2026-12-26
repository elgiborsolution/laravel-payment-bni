<?php

namespace ESolution\BNIPayment\Tests;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\BNIPayment\Clients\BniQrisClient;
use ESolution\BNIPayment\Events\BniBillingPaid;
use ESolution\BNIPayment\Events\BniPaymentMismatch;
use ESolution\BNIPayment\Models\BniBilling;
use ESolution\BNIPayment\Services\BniEnc;
use ESolution\BNIPayment\Services\Reconciler;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class InquirySettlementTest extends TestCase
{
    private const VA_CLIENT = '320';
    private const VA_SECRET = 'va-shared-secret';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('bni.hostname', 'va.example.test');
        $app['config']->set('bni.snap.base_url', 'https://snap.example.test');
    }

    private function fakeVaInquiry(string $paymentAmount): void
    {
        Http::fake(['*' => Http::response(['status' => '000', 'data' => BniEnc::encrypt([
            'trx_id' => 'VA-1',
            'trx_amount' => $paymentAmount, // must not overwrite the stored bill amount
            'payment_amount' => $paymentAmount,
            'payment_ntb' => 'NTB-9',
            'datetime_payment' => '2026-12-25 10:00:00',
            'va_status' => '2',
        ], self::VA_CLIENT, self::VA_SECRET)])]);
    }

    public function test_reconcile_does_not_mark_paid_on_amount_mismatch(): void
    {
        Event::fake();
        BniBilling::create(['trx_id' => 'VA-1', 'trx_amount' => '150000', 'billing_type' => 'c']);
        $this->fakeVaInquiry('1000');

        $res = app(Reconciler::class)->reconcile(100, self::VA_CLIENT, '', self::VA_SECRET);

        $bill = BniBilling::first();
        $this->assertNull($bill->paid_at);
        $this->assertSame('150000', $bill->trx_amount);
        $this->assertSame(0, $res['paid']);
        Event::assertNotDispatched(BniBillingPaid::class);
        Event::assertDispatched(BniPaymentMismatch::class);
    }

    public function test_reconcile_marks_paid_once(): void
    {
        Event::fake();
        BniBilling::create(['trx_id' => 'VA-1', 'trx_amount' => '150000', 'billing_type' => 'c']);
        $this->fakeVaInquiry('150000');

        $this->assertSame(1, app(Reconciler::class)->reconcile(100, self::VA_CLIENT, '', self::VA_SECRET)['paid']);
        app(Reconciler::class)->reconcile(100, self::VA_CLIENT, '', self::VA_SECRET);

        $bill = BniBilling::first();
        $this->assertNotNull($bill->paid_at);
        $this->assertSame('NTB-9', $bill->payment_ntb);
        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
    }

    public function test_reconcile_command_uses_configured_va_credentials(): void
    {
        Event::fake();
        config(['bni.client_id' => self::VA_CLIENT, 'bni.secret' => self::VA_SECRET, 'bni.prefix' => '988']);
        BniBilling::create(['trx_id' => 'VA-1', 'trx_amount' => '150000', 'billing_type' => 'c']);
        $this->fakeVaInquiry('150000');

        $this->artisan('bni:reconcile')->expectsOutputToContain('Paid: 1')->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r['client_id'] === self::VA_CLIENT && $r['prefix'] === '988'
            && BniEnc::decrypt($r['data'], self::VA_CLIENT, self::VA_SECRET)['trx_id'] === 'VA-1');
        $this->assertNotNull(BniBilling::first()->paid_at);
        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
    }

    private function queryPayment(string $status, string $amount): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        file_put_contents($path = base_path('bni-test-inquiry-private.pem'), $pem);

        Http::fake(fn (Request $request) => str_contains($request->url(), '/access-token/b2b')
            ? Http::response(['accessToken' => 'TOKEN-1', 'expiresIn' => 900])
            : Http::response([
                'responseCode' => '2005100',
                'originalReferenceNo' => 'REF-1',
                'originalPartnerReferenceNo' => 'INV-1',
                'latestTransactionStatus' => $status,
                'paidTime' => '2026-12-25T10:00:00+07:00',
                'amount' => ['value' => $amount, 'currency' => 'IDR'],
            ]));

        (new BniQrisClient([
            'client_id' => 'QRIS-CLIENT', 'client_secret' => 's', 'signature_type' => 1,
            'base_url' => 'https://snap.example.test', 'private_key_path' => $path, 'merchant_id' => 'M1',
        ]))->queryPayment(['originalPartnerReferenceNo' => 'INV-1', 'originalReferenceNo' => 'REF-1']);
    }

    public function test_qris_query_does_not_mark_paid_on_amount_mismatch(): void
    {
        Event::fake();
        BniBilling::create(['trx_id' => 'INV-1', 'trx_amount' => '15000.00', 'qris_reference_no' => 'REF-1', 'billing_type' => 'qris']);

        $this->queryPayment('00', '1.00');

        $this->assertNull(BniBilling::first()->paid_at);
        Event::assertNotDispatched(BniBillingPaid::class);
        Event::assertDispatched(BniPaymentMismatch::class);
    }

    public function test_qris_query_does_not_mark_paid_on_failed_status(): void
    {
        Event::fake();
        BniBilling::create(['trx_id' => 'INV-1', 'trx_amount' => '15000.00', 'qris_reference_no' => 'REF-1', 'billing_type' => 'qris']);

        $this->queryPayment('06', '15000.00');
        $bill = BniBilling::first();
        $this->assertNull($bill->paid_at);
        $this->assertSame('06', $bill->qris_status);
        Event::assertNotDispatched(BniBillingPaid::class);
    }

    public function test_qris_query_marks_paid_once(): void
    {
        Event::fake();
        BniBilling::create(['trx_id' => 'INV-1', 'trx_amount' => '15000.00', 'qris_reference_no' => 'REF-1', 'billing_type' => 'qris']);

        $this->queryPayment('00', '15000.00');
        $this->queryPayment('00', '15000.00');

        $this->assertNotNull(BniBilling::first()->paid_at);
        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
    }

    public function test_query_keys_the_payment_by_the_current_tenant(): void
    {
        Event::fake([BniBillingPaid::class]);
        BniBilling::create(['trx_id' => 'INV-1', 'trx_amount' => '15000.00', 'qris_reference_no' => 'REF-1', 'billing_type' => 'qris']);

        app(TenantResolver::class)->runAs('t1', fn () => $this->queryPayment('00', '15000.00'));

        Event::assertDispatched(BniBillingPaid::class, fn (BniBillingPaid $e) => $e->idempotencyKey() === 'bni:qris:t1:INV-1');
    }

    public function test_reconcile_keys_the_payment_by_the_current_tenant(): void
    {
        Event::fake([BniBillingPaid::class]);
        BniBilling::create(['trx_id' => 'VA-1', 'trx_amount' => '150000', 'billing_type' => 'c']);
        $this->fakeVaInquiry('150000');

        app(TenantResolver::class)->runAs('t2', fn () => app(Reconciler::class)->reconcile(100, self::VA_CLIENT, '', self::VA_SECRET));

        Event::assertDispatched(BniBillingPaid::class, fn (BniBillingPaid $e) => $e->idempotencyKey() === 'bni:va:t2:VA-1');
    }
}
