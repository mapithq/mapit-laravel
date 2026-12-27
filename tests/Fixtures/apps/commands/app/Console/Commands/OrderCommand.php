<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

abstract class OrderCommand extends Command
{
    public function handle(): void
    {
        $this->process();
    }

    abstract protected function process(): void;
}
