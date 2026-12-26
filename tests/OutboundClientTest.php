<?php

namespace ESolution\BNIPayment\Tests;

use ESolution\BNIPayment\Clients\BniQrisClient;
use ESolution\BNIPayment\Clients\BniVaClient;
use ESolution\BNIPayment\Exceptions\BniApiException;
use ESolution\BNIPayment\Models\BniBilling;
use ESolution\BNIPayment\Services\BniEnc;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class OutboundClientTest extends TestCase
{
    private const VA_CLIENT = '320';
    private const VA_SECRET = 'va-shared-secret';
    private const QRIS_SECRET = 'qris-secret';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('bni.hostname', 'va.example.test');
        $app['config']->set('bni.timeout', 7);
        $app['config']->set('bni.snap.base_url', 'https://snap.example.test');
    }

    private function qrisClient(): BniQrisClient
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        file_put_contents($path = base_path('bni-test-outbound-private.pem'), $pem);

        return new BniQrisClient([
            'client_id' => 'QRIS-CLIENT',
            'client_secret' => self::QRIS_SECRET,
            'signature_type' => 1,
            'version' => 'v1.0',
            'path_access_token' => '/access-token/b2b',
            'base_url' => 'https://snap.example.test',
            'private_key_path' => $path,
            'merchant_id' => 'M1',
            'timeout' => 9,
        ]);
    }

    private function vaPayload(): array
    {
        return [
            'type' => 'createbilling',
            'client_id' => self::VA_CLIENT,
            'trx_id' => 'INV-1',
            'trx_amount' => '150000',
            'billing_type' => 'c',
            'customer_name' => 'Tester',
        ];
    }

    public function test_va_create_sends_encrypted_payload_with_timeout(): void
    {
        $timeout = null;
        Http::fake(function (Request $request, array $options) use (&$timeout) {
            $timeout = $options['timeout'] ?? null;

            return Http::response(['status' => '000', 'data' => BniEnc::encrypt(['virtual_account' => '8320000000000001', 'trx_id' => 'INV-1'], self::VA_CLIENT, self::VA_SECRET)]);
        });

        $res = app(BniVaClient::class)->createVa($this->vaPayload(), self::VA_CLIENT, '', self::VA_SECRET);

        $this->assertSame('8320000000000001', $res['virtual_account']);
        $this->assertEquals(7, $timeout);
        Http::assertSent(function (Request $request) {
            return $request['client_id'] === self::VA_CLIENT
                && ! array_key_exists('trx_amount', $request->data())
                && BniEnc::decrypt($request['data'], self::VA_CLIENT, self::VA_SECRET)['trx_id'] === 'INV-1';
        });
        $this->assertSame('150000', BniBilling::where('trx_id', 'INV-1')->value('trx_amount'));
        // ciphertext must not be stored next to the plaintext request
        $this->assertArrayNotHasKey('data', \ESolution\BNIPayment\Models\BniPaymentLog::first()->response_payload);
    }

    public function test_va_create_is_not_retried_on_failure(): void
    {
        Http::fake(['*' => Http::response(['status' => '102'], 500)]);

        try {
            app(BniVaClient::class)->createVa($this->vaPayload(), self::VA_CLIENT, '', self::VA_SECRET);
            $this->fail('expected BniApiException');
        } catch (BniApiException) {
        }

        Http::assertSentCount(1);
        $this->assertDatabaseCount('bni_billings', 0);
    }

    public function test_qris_generate_is_signed_and_not_retried(): void
    {
        $timeouts = [];
        Http::fake(function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'] ?? null;

            return str_contains($request->url(), '/access-token/b2b')
                ? Http::response(['accessToken' => 'TOKEN-1', 'expiresIn' => 900])
                : Http::response(['responseMessage' => 'boom'], 500);
        });

        $payload = [
            'partnerReferenceNo' => 'INV-Q1',
            'amount' => ['value' => '15000.00', 'currency' => 'IDR'],
            'additionalInfo' => ['additionalData' => 'Tagihan 12/2026'],
        ];

        try {
            $this->qrisClient()->generateQr($payload);
            $this->fail('expected BniApiException');
        } catch (BniApiException) {
        }

        $this->assertSame([9, 9], $timeouts);
        Http::assertSentCount(2); // token + one generate call, no retry
        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), 'qr-mpm-generate')) {
                return false;
            }
            $ts = $request->header('X-TIMESTAMP')[0];
            $toSign = 'POST:/v1.0/qr/qr-mpm-generate:TOKEN-1:' . hash('sha256', $request->body()) . ':' . $ts;

            return $request->header('Authorization')[0] === 'Bearer TOKEN-1'
                && hash_equals(base64_encode(hash_hmac('sha512', $toSign, self::QRIS_SECRET, true)), $request->header('X-SIGNATURE')[0]);
        });
    }

    public function test_qris_log_amount_is_kept_as_exact_string(): void
    {
        $logged = [];
        \ESolution\BNIPayment\Models\BniPaymentLog::creating(function ($log) use (&$logged) {
            $logged[] = $log->getAttributes()['amount'];
        });
        Http::fake(fn (Request $request) => str_contains($request->url(), '/access-token/b2b')
            ? Http::response(['accessToken' => 'TOKEN-1', 'expiresIn' => 900])
            : Http::response(['responseCode' => '2004700', 'partnerReferenceNo' => 'INV-Q2']));

        foreach (['1234567890123.45', '1e3', 'abc'] as $i => $value) {
            $this->qrisClient()->generateQr(['partnerReferenceNo' => 'INV-Q2-'.$i, 'amount' => ['value' => $value, 'currency' => 'IDR']]);
        }

        $this->assertSame(['1234567890123.45', '0', '0'], $logged);
    }

    public function test_connection_errors_are_bni_api_exceptions(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timed out'));

        try {
            (new BniVaClient())->createVa($this->vaPayload(), self::VA_CLIENT, '', self::VA_SECRET);
            $this->fail('expected BniApiException');
        } catch (BniApiException $e) {
            $this->assertSame(BniApiException::CONNECTION_ERROR, $e->bniCode);
            $this->assertSame('va', $e->context['channel']);
        }

        $this->expectException(BniApiException::class);
        $this->qrisClient()->generateQr(['partnerReferenceNo' => 'INV-1', 'amount' => ['value' => '1.00', 'currency' => 'IDR']]);
    }

    public function test_query_payment_of_an_unknown_bill_throws_typed_exception(): void
    {
        Http::fake();
        $this->expectException(\ESolution\BNIPayment\Exceptions\BniBillingNotFoundException::class);
        $this->qrisClient()->queryPayment('NOPE');
    }

    public function test_config_errors_are_validation_exceptions(): void
    {
        $this->assertInstanceOf(\ESolution\BNIPayment\Exceptions\BniValidationException::class, new \ESolution\BNIPayment\Exceptions\BniConfigException('x'));
    }
}
