<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class PaymentProcessingLock
{
    public static function acquire(): void
    {
        $count = DB::table('payment_processing_lock')->where('id', 1)->increment('generation');
        if ($count !== 1) {
            throw new RuntimeException('Payment processing lock is missing.');
        }
    }
}
