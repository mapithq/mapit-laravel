<?php

namespace App\Console\Commands;

use App\Jobs\RebuildOrderTotals;
use App\Services\OrderExporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneOrderNotes extends Command
{
    protected $signature = 'orders:prune {--days=30}';

    public function handle(OrderExporter $exporter): void
    {
        $exporter->export();
        DB::table('order_notes')->where('created_at', '<', now())->delete();
        RebuildOrderTotals::dispatch();
    }
}
