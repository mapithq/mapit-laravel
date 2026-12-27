<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class TenantOrders extends Command
{
    private const PREFIX = 'orders:';

    protected $signature = self::PREFIX.'tenant';

    public function handle(): void
    {
        DB::table('order_drafts')->delete();
    }
}
