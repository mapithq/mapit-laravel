<?php

namespace App\Listeners;

use App\Events\OrderNoteSaved;
use Illuminate\Support\Facades\DB;

class RecordOrderNote
{
    public function handle(OrderNoteSaved $event): void
    {
        DB::transaction(fn () => DB::table('order_notes')->insert(['order_id' => $event->orderId, 'body' => 'recorded']));
    }
}
