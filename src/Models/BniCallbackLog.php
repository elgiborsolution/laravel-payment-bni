<?php

namespace ESolution\BNIPayment\Models;

use Illuminate\Database\Eloquent\Model;

/** One row per processed provider notification; unique external_id makes redelivery a no-op. */
class BniCallbackLog extends Model
{
    protected $table = 'bni_callback_logs';

    protected $fillable = ['channel', 'external_id', 'outcome', 'payload'];

    protected $casts = ['payload' => 'array'];
}
