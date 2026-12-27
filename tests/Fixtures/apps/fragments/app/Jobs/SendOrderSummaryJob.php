<?php

namespace App\Jobs;

use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class SendOrderSummaryJob implements ShouldQueue
{
    use Dispatchable;

    public function __construct(public Order $order) {}

    public function handle(): void
    {
        logger(view('orders.partials.email', ['order' => $this->order])->render());
    }
}
