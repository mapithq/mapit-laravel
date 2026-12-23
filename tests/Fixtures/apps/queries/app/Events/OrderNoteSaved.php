<?php

namespace App\Events;

class OrderNoteSaved
{
    public function __construct(public int $orderId) {}
}
