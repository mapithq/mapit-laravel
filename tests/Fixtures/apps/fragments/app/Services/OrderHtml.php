<?php

namespace App\Services;

use App\Models\Order;

class OrderHtml
{
    public function row(Order $order): string
    {
        return view('orders.partials.service-row', ['order' => $order])->render();
    }

    public function export(): string
    {
        return view('orders.partials.export')->render();
    }
}
