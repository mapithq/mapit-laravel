<?php

namespace App\Tools;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportOrders extends Command
{
    protected $signature = 'orders:import';

    public function handle(): void
    {
        DB::table('order_imports')->insert(['source' => 'file']);
    }
}
