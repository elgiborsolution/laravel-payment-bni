<?php

namespace ESolution\BNIPayment\Exceptions;

/** No stored BniBilling for the given reference (e.g. BniQrisClient::queryPayment('<trx_id>')). */
class BniBillingNotFoundException extends BniException
{
}
