<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class SyncOrders extends Command
{
    protected $name = 'orders:sync';

    public function handle(): void
    {
        Http::post('https://api.example.com/orders');
    }
}
