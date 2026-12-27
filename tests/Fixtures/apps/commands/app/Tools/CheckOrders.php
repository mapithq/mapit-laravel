<?php

namespace App\Tools;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Illuminate\Support\Facades\DB;

class CheckOrders extends Command
{
    protected function configure(): void {}

    protected static $defaultName = 'ignored';

    protected $name = 'orders:check';

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        DB::table('orders')->exists();

        return 0;
    }
}
