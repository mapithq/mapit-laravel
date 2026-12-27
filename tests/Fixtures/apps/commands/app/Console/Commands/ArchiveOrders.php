<?php

namespace App\Console\Commands;

use App\Models\Order;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('orders:archive {--force}')]
class ArchiveOrders extends Command
{
    public function handle(): void
    {
        Order::where('status', 'done')->update(['archived' => true]);
        DB::select('select * from order_notes');
        DB::table($this->argument('table'))->get();
    }
}
