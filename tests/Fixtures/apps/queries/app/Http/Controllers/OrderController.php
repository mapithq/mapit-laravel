<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Repositories\OrderNoteRepository;
use App\Services\OrderStats;
use Illuminate\Contracts\View\View;

class OrderController
{
    public function show(Order $order, OrderNoteRepository $notes, OrderStats $stats): View
    {
        return view('orders.show', [
            'order' => $order,
            'notes' => $notes->forOrder($order->id),
            'open' => $notes->ofOpenOrders(),
            'recent' => $notes->recentQuery(),
            'counted' => $notes->countOrdersWithNotes(),
            'noted' => $notes->ordersWithNotes(),
            'joined' => $notes->notesWithOrders(),
            'totals' => $stats->totals(),
        ]);
    }
}
