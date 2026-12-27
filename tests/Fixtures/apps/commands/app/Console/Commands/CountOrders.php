<?php

namespace App\Console\Commands;

use Illuminate\Support\Facades\DB;

class CountOrders extends OrderCommand
{
    protected $signature = 'orders:count';

    protected function process(): void
    {
        DB::table('orders')->count();
    }
}
