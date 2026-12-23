<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class OrderStats
{
    public function bump(): void
    {
        DB::connection('reporting')->table('order_stats')->increment('notes');
    }

    public function totals(): array
    {
        return DB::select('select o.id, count(n.id) from order_notes n join orders o on o.id = n.order_id group by o.id');
    }
}
