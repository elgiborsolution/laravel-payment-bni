<?php

namespace ESolution\BNIPayment\Tests;

use ESolution\BNIPayment\Services\BniCallbackVerifier;
use ESolution\BNIPayment\Models\BniBilling;
use ESolution\BNIPayment\Services\BniBillingSettler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as Base;

class AmountMatchTest extends Base
{
    public function test_amount_comparison_is_decimal_safe(): void
    {
        $this->assertTrue(BniCallbackVerifier::amountsMatch('15000', '15000.00'));
        $this->assertTrue(BniCallbackVerifier::amountsMatch(150000, '150000'));
        $this->assertFalse(BniCallbackVerifier::amountsMatch('14999.99', '15000.00'));
        $this->assertFalse(BniCallbackVerifier::amountsMatch('1.5e4', '15000'));
        $this->assertFalse(BniCallbackVerifier::amountsMatch('-15000', '15000'));
        $this->assertFalse(BniCallbackVerifier::amountsMatch('15000', null));
    }

    public static function billingTypes(): array
    {
        return [
            'closed exact' => ['c', '100000', '100000', 'paid'],
            'closed less' => ['c', '100000', '99999', 'mismatch'],
            'closed more' => ['c', '100000', '100001', 'mismatch'],
            'qris exact' => ['qris', '15000.00', '15000', 'paid'],
            'open any' => ['o', '0', '12345', 'paid'],
            'open zero' => ['o', '0', '0', 'mismatch'],
            'minimum below' => ['m', '100000', '99999', 'mismatch'],
            'minimum above' => ['m', '100000', '150000', 'paid'],
            'open minimum equal' => ['n', '100000', '100000', 'paid'],
            'open maximum below' => ['x', '100000', '50000', 'paid'],
            'open maximum above' => ['x', '100000', '100001', 'mismatch'],
            'installment partial' => ['i', '100000', '40000', 'partial'],
            'installment full' => ['i', '100000', '100000', 'paid'],
            'malformed' => ['m', '100000', '1e9', 'mismatch'],
            'untyped zero amount is open' => ['', '0', '5000', 'paid'],
            'untyped amount is closed' => ['', '100000', '99999', 'mismatch'],
        ];
    }

    #[DataProvider('billingTypes')]
    public function test_billing_type_amount_rules(string $type, string $billed, string $paid, string $expected): void
    {
        $bill = new BniBilling(['billing_type' => $type, 'trx_amount' => $billed]);

        $this->assertSame($expected, BniBillingSettler::amountOutcome($bill, $paid));
    }
}
