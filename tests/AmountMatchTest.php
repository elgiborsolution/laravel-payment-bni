<?php

namespace ESolution\BNIPayment\Tests;

use ESolution\BNIPayment\Services\BniCallbackVerifier;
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
}
