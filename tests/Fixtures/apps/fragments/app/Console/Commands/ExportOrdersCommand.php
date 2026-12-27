<?php

namespace App\Console\Commands;

use App\Services\OrderHtml;
use Illuminate\Console\Command;

class ExportOrdersCommand extends Command
{
    protected $signature = 'orders:export';

    public function handle(OrderHtml $html): void
    {
        $this->line($html->export());
        $this->line(view('orders.partials.console')->render());
    }
}
