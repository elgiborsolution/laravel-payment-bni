<?php

namespace ESolution\BNIPayment\Tests;

use ESolution\BNIPayment\Models\BniBilling;
use ESolution\BNIPayment\Testing\BniCallback;
use ESolution\BNIPayment\Testing\BniFake;

/**
 * Golden bodies of every callback route, recorded from 2.4.0 (RECORD_LEGACY=1 on the old code).
 * Callbacks answer in BNI's formats: byte-identical with the envelope off AND on.
 */
class LegacyResponsesTest extends TestCase
{
    private const FIXTURE = __DIR__.'/Fixtures/legacy/responses.json';

    protected function setUp(): void
    {
        parent::setUp();
        BniFake::fake();
        BniBilling::create(['trx_id' => 'VA-1', 'trx_amount' => '150000', 'billing_type' => 'c']);
        BniBilling::create(['trx_id' => 'INV-1', 'trx_amount' => '15000.00', 'qris_reference_no' => 'REF-1', 'billing_type' => 'qris']);
    }

    /** @return array<string, array{status: int, body: string}> */
    private function scenario(): array
    {
        $va = BniBilling::where('trx_id', 'VA-1')->first();
        $qris = BniBilling::where('trx_id', 'INV-1')->first();
        $paid = BniCallback::vaPaid($va, ['payment_ntb' => 'NTB-1']);
        $qrisPaid = BniCallback::qrisPaid($qris)->forTenant('t1');

        $cases = [
            'va_paid' => fn () => $paid->send($this),
            'va_redelivery' => fn () => $paid->send($this),
            'va_legacy_route' => fn () => BniCallback::vaPaid($va, ['payment_ntb' => 'NTB-2'])->legacy()->send($this),
            'va_decrypt_failed' => fn () => $this->postJson('/bni/va/callback', ['client_id' => 'unknown', 'data' => 'x']),
            'va_invalid_payload' => fn () => BniCallback::vaPaid($va, ['payment_amount' => '1e5'])->send($this),
            'qris_token' => fn () => BniCallback::accessToken('t1')->send($this),
            'qris_token_bad_signature' => fn () => $this->postJson('/api/bni/t1/snap/v1.0/access-token/b2b', [], [
                'X-CLIENT-KEY' => array_key_first(config('bni.callback')),
                'X-TIMESTAMP' => now()->format('Y-m-d\TH:i:sP'),
                'X-SIGNATURE' => base64_encode('forged'),
            ]),
            'qris_paid' => fn () => $qrisPaid->send($this),
            'qris_redelivery' => fn () => $qrisPaid->send($this),
            'qris_invalid_token' => fn () => $this->postJson('/api/bni/t1/snap/v1.0/qr/qr-mpm-notify', [], ['Authorization' => 'Bearer nope']),
            'qris_invalid_payload' => fn () => BniCallback::qrisPaid($qris, ['amount' => ['currency' => 'USD']])->send($this),
        ];

        $out = [];
        foreach ($cases as $name => $call) {
            $response = $call();
            // the issued token is random; everything else is deterministic
            $body = preg_replace('/"accessToken":"[^"]+"/', '"accessToken":"<token>"', (string) $response->getContent());
            $out[$name] = ['status' => $response->getStatusCode(), 'body' => $body];
        }

        return $out;
    }

    public function test_callbacks_are_byte_identical_to_2_4_with_envelope_off(): void
    {
        if (getenv('RECORD_LEGACY')) {
            if (getenv('CI')) {
                $this->fail('RECORD_LEGACY must never run in CI.');
            }
            file_put_contents(self::FIXTURE, json_encode($this->scenario(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
            $this->markTestIncomplete('Recorded legacy responses; rerun without RECORD_LEGACY.');
        }

        config(['elgibor.responses.envelope' => false]);
        $this->assertSame(json_decode(file_get_contents(self::FIXTURE), true), $this->scenario());
    }

    public function test_callbacks_keep_provider_format_with_envelope_on(): void
    {
        config(['elgibor.responses.envelope' => true]);
        $this->assertSame(json_decode(file_get_contents(self::FIXTURE), true), $this->scenario());
    }
}
