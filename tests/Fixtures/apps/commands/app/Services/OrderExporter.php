<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class OrderExporter
{
    public function export(): void
    {
        DB::table('order_exports')->insert(['at' => now()]);
    }
}
