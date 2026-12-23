<?php

namespace App\Http\Controllers;

use App\Events\OrderNoteSaved;
use App\Jobs\PruneOrderNotesJob;
use App\Models\Order;
use App\Repositories\OrderNoteRepository;
use App\Services\OrderNoteExports;
use App\Services\OrderStats;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderNoteController
{
    public function __construct(private OrderNoteRepository $notes) {}

    public function update(Request $request, Order $order, OrderStats $stats): RedirectResponse
    {
        DB::table('order_notes')->updateOrInsert(['order_id' => $order->id], ['body' => $request->input('body')]);
        $this->notes->add($order->id, 'saved');
        $stats->bump();
        event(new OrderNoteSaved($order->id));

        return redirect()->route('orders.show', $order);
    }

    public function destroy(Request $request, Order $order, OrderNoteExports $exports): RedirectResponse
    {
        $this->notes->purge($order->id);
        $exports->run($request->input('table'), $request->input('sql'));
        PruneOrderNotesJob::dispatch();

        return redirect()->route('orders.show', $order);
    }
}
