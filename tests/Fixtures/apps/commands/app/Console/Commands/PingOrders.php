<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class PingOrders extends Command
{
    protected $signature = 'orders:ping';

    public function handle(): void
    {
        $this->info('pong');
    }
}
