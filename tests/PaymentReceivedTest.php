<?php

namespace ESolution\BNIPayment\Tests;

use ElgiborSolution\Support\Payments\PaymentReceived;
use ESolution\BNIPayment\Events\BniBillingPaid;
use ESolution\BNIPayment\Events\BniVaNotificationReceived;
use ESolution\BNIPayment\Models\BniBilling;
use ESolution\BNIPayment\Testing\BniCallback;
use ESolution\BNIPayment\Testing\BniFake;
use Illuminate\Support\Facades\Event;

/** BniBillingPaid implements laravel-support's PaymentReceived with values captured at settle time. */
class PaymentReceivedTest extends TestCase
{
    /** @var list<PaymentReceived> */
    private array $received = [];

    protected function setUp(): void
    {
        parent::setUp();
        BniFake::fake();
        Event::listen(PaymentReceived::class, function (PaymentReceived $payment) {
            $this->received[] = $payment;
        });
    }

    public function test_va_payment_fires_payment_received_once_with_snapshot_getters(): void
    {
        $bill = BniBilling::create(['trx_id' => 'VA-1', 'trx_amount' => '150000', 'billing_type' => 'c']);
        $paid = BniCallback::vaPaid($bill, ['datetime_payment_iso8601' => '2026-12-25T10:00:00+07:00']);

        $paid->send($this)->assertOk();
        $paid->send($this)->assertOk(); // redelivery

        $this->assertCount(1, $this->received);
        $event = $this->received[0];
        $this->assertInstanceOf(BniBillingPaid::class, $event);
        $this->assertSame('bni', $event->provider());
        $this->assertSame('va', $event->channel());
        $this->assertSame('VA-1', $event->reference());
        $this->assertSame('150000.00', $event->amount());
        $this->assertSame('IDR', $event->currency());
        $this->assertTrue($event->verified());
        $this->assertNull($event->tenant());
        $this->assertSame(BniBilling::first()->paid_at->format('Y-m-d H:i:s'), $event->paidAt()->format('Y-m-d H:i:s'));
        $this->assertSame('VA-1', $event->raw()['trx_id']);
        $this->assertSame('bni:va::VA-1', $event->idempotencyKey());

        // Snapshot: later changes to the bill (or a queued listener without the row) never change the getters.
        BniBilling::query()->update(['payment_amount' => '1.00', 'trx_id' => 'OTHER']);
        $copy = unserialize(serialize($event));
        $this->assertSame('150000.00', $copy->amount());
        $this->assertSame('bni:va::VA-1', $copy->idempotencyKey());
    }

    public function test_qris_tenant_payment_has_qris_channel_tenant_and_currency(): void
    {
        $bill = BniBilling::create(['trx_id' => 'INV-1', 'trx_amount' => '15000.00', 'qris_reference_no' => 'REF-1', 'billing_type' => 'qris']);

        BniCallback::qrisPaid($bill, ['additionalInfo' => ['paidTime' => '2026-12-25T10:00:00+07:00']])->forTenant('t1')->send($this)->assertOk();

        $this->assertCount(1, $this->received);
        $event = $this->received[0];
        $this->assertSame('qris', $event->channel());
        $this->assertSame('INV-1', $event->reference());
        $this->assertSame('15000.00', $event->amount());
        $this->assertSame('t1', $event->tenant());
        $this->assertSame('bni:qris:t1:INV-1', $event->idempotencyKey());
        $this->assertSame('REF-1', $event->raw()['originalReferenceNo']);
    }

    public function test_installment_bill_reports_the_cumulative_total_and_fires_only_when_complete(): void
    {
        $bill = BniBilling::create(['trx_id' => 'VA-I', 'trx_amount' => '100000', 'billing_type' => 'i']);

        BniCallback::vaPaid($bill, ['payment_amount' => '40000', 'cumulative_payment_amount' => '40000'])->send($this)->assertOk();
        $this->assertCount(0, $this->received);

        BniCallback::vaPaid($bill, ['payment_amount' => '60000', 'cumulative_payment_amount' => '100000'])->send($this)->assertOk();
        $this->assertCount(1, $this->received);
        $this->assertSame('100000.00', $this->received[0]->amount());
    }

    public function test_placeholder_tenants_become_null_and_legacy_constructor_still_works(): void
    {
        $bill = BniBilling::create(['trx_id' => 'Q-1', 'trx_amount' => '10', 'qris_reference_no' => 'R', 'payment_amount' => '10', 'paid_at' => now()]);

        foreach (['', 'default', null] as $tenant) {
            $this->assertNull((new BniBillingPaid($bill, $tenant))->tenant());
        }
        $event = new BniBillingPaid($bill); // 2.x signature: channel derived from the bill
        $this->assertSame('qris', $event->channel());
        $this->assertSame('10.00', $event->amount());
        $this->assertSame($bill, $event->billing);
    }

    public function test_va_notification_event_was_renamed(): void
    {
        Event::fake([BniVaNotificationReceived::class]);
        $bill = BniBilling::create(['trx_id' => 'VA-1', 'trx_amount' => '150000', 'billing_type' => 'c']);

        BniCallback::vaPaid($bill)->send($this)->assertOk();

        Event::assertDispatchedTimes(BniVaNotificationReceived::class, 1);
        $this->assertFalse(class_exists('ESolution\\BNIPayment\\Events\\BniPaymentReceived'));
    }

    public function test_amount_with_more_than_two_decimals_is_a_mismatch_not_a_crash(): void
    {
        Event::fake([BniBillingPaid::class, \ESolution\BNIPayment\Events\BniPaymentMismatch::class]);
        $bill = BniBilling::create(['trx_id' => 'VA-O', 'trx_amount' => '0', 'billing_type' => 'o']);

        BniCallback::vaPaid($bill, ['payment_amount' => '100.555', 'cumulative_payment_amount' => '100.555'])->send($this)->assertOk();

        $this->assertNull($bill->fresh()->paid_at);
        Event::assertNotDispatched(BniBillingPaid::class);
        Event::assertDispatched(\ESolution\BNIPayment\Events\BniPaymentMismatch::class);
    }

    public function test_queued_listener_gets_the_snapshot_even_after_the_bill_row_is_gone(): void
    {
        $bill = BniBilling::create(['trx_id' => 'VA-1', 'trx_amount' => '150000', 'billing_type' => 'c']);
        BniCallback::vaPaid($bill)->send($this)->assertOk();

        $queued = serialize($this->received[0]); // what a ShouldQueue listener stores
        BniBilling::query()->delete();
        $copy = unserialize($queued); // SerializesModels would throw ModelNotFoundException here

        $this->assertSame('bni:va::VA-1', $copy->idempotencyKey());
        $this->assertSame('VA-1', $copy->billing->trx_id);
    }
}
