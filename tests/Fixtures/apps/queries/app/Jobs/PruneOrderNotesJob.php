<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class PruneOrderNotesJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        DB::table('order_archive')->insert(['archived_at' => now()]);
        DB::delete('delete from order_notes where created_at < ?', [now()->subYear()]);
    }
}
