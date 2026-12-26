<?php

namespace ESolution\BNIPayment\Tests;

use ESolution\BNIPayment\Clients\BniQrisClient;
use ESolution\BNIPayment\Clients\BniVaClient;
use ESolution\BNIPayment\Events\BniBillingPaid;
use ESolution\BNIPayment\Events\BniPaymentMismatch;
use ESolution\BNIPayment\Exceptions\BniApiException;
use ESolution\BNIPayment\Models\BniBilling;
use ESolution\BNIPayment\Services\Reconciler;
use ESolution\BNIPayment\Testing\BniCallback;
use ESolution\BNIPayment\Testing\BniFake;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/** Proves BniFake + BniCallback drive the real clients, controllers and settler. */
class TestingFakeTest extends TestCase
{
    private BniFake $bni;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bni = BniFake::fake();
    }

    private function createVa(string $trxId = 'INV-1', string $amount = '150000'): BniBilling
    {
        app(BniVaClient::class)->createVa(
            ['type' => 'createbilling', 'client_id' => config('bni.client_id'), 'trx_id' => $trxId, 'trx_amount' => $amount, 'billing_type' => 'c', 'customer_name' => 'Tester'],
            config('bni.client_id'), '', config('bni.secret'),
        );

        return BniBilling::where('trx_id', $trxId)->firstOrFail();
    }

    private function generateQr(string $ref = 'INV-Q1', string $amount = '15000.00'): BniBilling
    {
        (new BniQrisClient())->generateQr(['partnerReferenceNo' => $ref, 'amount' => ['value' => $amount, 'currency' => 'IDR']]);

        return BniBilling::where('trx_id', $ref)->firstOrFail();
    }

    public function test_create_va_stores_the_virtual_account_bni_assigned(): void
    {
        BniFake::fake();

        // The decrypted response is flat ({virtual_account, trx_id}); the payload carried no virtual_account.
        $this->assertMatchesRegularExpression('/^8\d+$/', (string) $this->createVa()->virtual_account);
    }

    public function test_va_paid_callback_fires_paid_once_and_duplicate_is_noop(): void
    {
        Event::fake([BniBillingPaid::class]);
        $billing = $this->createVa();
        $this->bni->assertVaCreated(fn (array $p) => $p['trx_id'] === 'INV-1' && $p['trx_amount'] === '150000');

        $callback = BniCallback::vaPaid($billing);
        $callback->send($this)->assertOk()->assertJson(['status' => '000']);
        $callback->send($this)->assertOk()->assertJson(['status' => '000']);

        $this->assertNotNull($billing->fresh()->paid_at);
        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
    }

    public function test_va_amount_mismatch_is_not_paid(): void
    {
        Event::fake([BniBillingPaid::class, BniPaymentMismatch::class]);
        $billing = $this->createVa();

        BniCallback::vaPaid($billing, ['payment_amount' => '1000'])->send($this)->assertOk();

        $this->assertNull($billing->fresh()->paid_at);
        Event::assertNotDispatched(BniBillingPaid::class);
        Event::assertDispatched(BniPaymentMismatch::class);
    }

    public function test_va_callback_with_wrong_secret_is_rejected(): void
    {
        Event::fake([BniBillingPaid::class]);
        [, $uri, $body] = BniCallback::vaPaid($this->createVa())->toRequest();
        config(['bni.va_callback' => [config('bni.client_id') => 'other-secret']]);

        $this->postJson($uri, json_decode($body, true))->assertStatus(401)->assertJson(['status' => '999']);
        Event::assertNotDispatched(BniBillingPaid::class);
    }

    public function test_qris_paid_callback_fires_paid_once_and_duplicate_is_noop(): void
    {
        Event::fake([BniBillingPaid::class]);
        $billing = $this->generateQr();
        $this->assertNotNull($billing->qris_reference_no);
        $this->bni->assertQrGenerated(fn (array $b) => $b['partnerReferenceNo'] === 'INV-Q1' && $b['merchantId'] === config('bni.qris.merchant_id'));

        $callback = BniCallback::qrisPaid($billing);
        $callback->send($this)->assertOk()->assertJson(['responseCode' => '2005200']);
        $callback->send($this)->assertOk()->assertJson(['responseCode' => '2005200']);
        BniCallback::qrisPaid($billing)->forTenant('t1')->send($this)->assertOk();

        $this->assertNotNull($billing->fresh()->paid_at);
        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
    }

    public function test_qris_amount_mismatch_and_failed_status_are_not_paid(): void
    {
        Event::fake([BniBillingPaid::class, BniPaymentMismatch::class]);
        $billing = $this->generateQr();

        BniCallback::qrisPaid($billing, ['amount' => ['value' => '1.00']])->send($this)->assertOk();
        BniCallback::qrisFailed($billing)->send($this)->assertOk();

        $this->assertNull($billing->fresh()->paid_at);
        $this->assertSame('06', $billing->fresh()->qris_status);
        Event::assertNotDispatched(BniBillingPaid::class);
        Event::assertDispatched(BniPaymentMismatch::class);
    }

    public function test_qris_signature_type_2_and_access_token_route(): void
    {
        BniFake::fake(['callback.' . BniFake::SNAP_CLIENT_ID . '.signature_type' => 2]);
        Event::fake([BniBillingPaid::class]);

        BniCallback::accessToken('t1')->send($this)->assertOk()->assertJsonStructure(['accessToken']);
        BniCallback::qrisPaid($this->generateQr())->send($this)->assertOk();

        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
    }

    public function test_outbound_failures_throw_and_are_not_retried(): void
    {
        $this->bni->failNext('create', 500)->failNext('create', '105')->failNext('generate', new ConnectionException('down'));

        foreach (['HTTP_500', '105'] as $code) {
            try {
                $this->createVa();
                $this->fail('expected BniApiException');
            } catch (BniApiException $e) {
                $this->assertSame($code, $e->bniCode);
            }
        }
        try {
            $this->generateQr();
            $this->fail('expected BniApiException');
        } catch (BniApiException $e) {
            // connection errors are BniApiException too (typed, previous = the ConnectionException)
            $this->assertSame(BniApiException::CONNECTION_ERROR, $e->bniCode);
            $this->assertInstanceOf(ConnectionException::class, $e->getPrevious());
        } finally {
            Http::assertSentCount(3); // 2 VA creates + token (a thrown request is not recorded), no retries
            $this->assertDatabaseCount('bni_billings', 0);
        }
    }

    public function test_reconcile_and_query_settle_via_fake_state(): void
    {
        Event::fake([BniBillingPaid::class]);
        $va = $this->createVa();
        $qr = $this->generateQr();

        $this->assertSame(0, app(Reconciler::class)->reconcile(100, config('bni.client_id'), '', config('bni.secret'))['paid']);
        $this->bni->markVaPaid('INV-1')->markQrisPaid('INV-Q1');
        $this->assertSame(1, app(Reconciler::class)->reconcile(100, config('bni.client_id'), '', config('bni.secret'))['paid']);
        (new BniQrisClient())->queryPayment('INV-Q1');

        $this->bni->assertVaInquired(fn (array $p) => $p['trx_id'] === 'INV-1');
        $this->bni->assertQrQueried(fn (array $b) => $b['originalReferenceNo'] === $qr->qris_reference_no);
        $this->assertNotNull($va->fresh()->paid_at);
        $this->assertNotNull($qr->fresh()->paid_at);
        Event::assertDispatchedTimes(BniBillingPaid::class, 2);
    }

    public function test_helpers_refuse_to_run_outside_tests(): void
    {
        $billing = $this->generateQr();
        $this->app['env'] = 'production';

        foreach ([fn () => BniFake::fake(), fn () => BniCallback::qrisPaid($billing)->toRequest()] as $call) {
            try {
                $call();
                $this->fail('expected LogicException');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('can only be used in tests', $e->getMessage());
            }
        }
        $this->app['env'] = 'testing'; // teardown migrations would prompt in production
    }

    public function test_fail_next_rejects_unknown_operation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->bni->failNext('createva');
    }

    public function test_va_business_errors_mirror_bni(): void
    {
        $this->createVa();
        $client = app(BniVaClient::class);
        $cid = config('bni.client_id');
        $calls = [
            '105' => fn () => $this->createVa(),
            '101' => fn () => $client->updateVa(['client_id' => $cid, 'trx_id' => 'NOPE', 'trx_amount' => '1'], $cid, '', config('bni.secret')),
            '002' => fn () => $client->createVa(['client_id' => $cid, 'trx_id' => 'INV-2', 'trx_amount' => '1'], $cid, '', 'wrong-secret'),
        ];
        foreach ($calls as $code => $call) {
            try {
                $call();
                $this->fail("expected BNI {$code}");
            } catch (BniApiException $e) {
                $this->assertSame((string) $code, $e->bniCode);
            }
        }
        $this->assertDatabaseCount('bni_billings', 1);
    }

    public function test_outbound_qris_with_wrong_client_secret_gets_401(): void
    {
        $client = new BniQrisClient(array_merge(config('bni.snap'), config('bni.qris'), ['client_secret' => 'wrong']));

        try {
            $client->generateQr(['partnerReferenceNo' => 'INV-Q9', 'amount' => ['value' => '1.00', 'currency' => 'IDR']]);
            $this->fail('expected BniApiException');
        } catch (BniApiException $e) {
            $this->assertSame('HTTP_401', $e->bniCode);
        }
        $this->assertDatabaseCount('bni_billings', 0);
    }

    public function test_va_legacy_payment_notification_route(): void
    {
        Event::fake([BniBillingPaid::class]);

        BniCallback::vaPaid($this->createVa())->legacy()->send($this)->assertOk()->assertJson(['status' => '000']);

        Event::assertDispatchedTimes(BniBillingPaid::class, 1);
    }

    public function test_assert_nothing_sent(): void
    {
        $this->bni->assertNothingSent();
    }
}
