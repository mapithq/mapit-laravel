<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'orders:report|orders:rpt')]
class ReportOrders extends Command
{
    public function __invoke(): void
    {
        DB::table('order_notes')->count();
    }
}
