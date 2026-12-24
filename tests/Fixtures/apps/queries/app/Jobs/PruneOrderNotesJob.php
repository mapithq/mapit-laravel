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
        DB::statement('insert into order_archive (note_id) select n.id from order_notes as n join orders o on o.id = n.order_id');
        DB::update('update `orders` `o` join order_notes n on n.order_id = o.id set o.pruned_at = ?', [now()]);
        DB::delete('delete n from order_notes as n join orders as o on o.id = n.order_id where o.cancelled = 1');
    }
}
