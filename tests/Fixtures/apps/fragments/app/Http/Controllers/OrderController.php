<?php

namespace App\Http\Controllers;

use App\Http\Requests\ApproveOrderRequest;
use App\Jobs\SendOrderSummaryJob;
use App\Models\Order;
use App\Services\OrderHtml;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;

class OrderController
{
    public function index()
    {
        return view('orders.index', ['order' => Order::first()]);
    }

    public function show(Order $order)
    {
        return view('orders.show', ['order' => $order]);
    }

    public function data()
    {
        return response()->json(['data' => Order::all()]);
    }

    public function rows()
    {
        return response()->json(['html' => view('orders.partials.rows', ['orders' => Order::all()])->render()]);
    }

    public function row()
    {
        return view('orders.partials.row', ['order' => Order::first()])->render();
    }

    public function make()
    {
        return View::make('orders.partials.made')->render();
    }

    public function modal(Order $order)
    {
        return response()->view('orders.partials.modal', ['order' => $order]);
    }

    public function first()
    {
        return view()->first(['orders.partials.missing', 'orders.partials.summary'])->render();
    }

    public function section()
    {
        return view('orders.index', ['order' => Order::first()])->fragment('table');
    }

    public function cast()
    {
        return response((string) view('orders.partials.cast'));
    }

    public function html()
    {
        return view('orders.partials.html')->with('title', 'Orders')->toHtml();
    }

    public function both(Request $request)
    {
        if ($request->ajax()) {
            return view('orders.show', ['order' => Order::first()])->render();
        }

        return view('orders.show', ['order' => Order::first()]);
    }

    public function viaHelper()
    {
        return $this->partial('orders.partials.note');
    }

    public function viaService(OrderHtml $html)
    {
        return response()->json(['html' => $html->row(Order::first())]);
    }

    public function viaWrapper()
    {
        return shopView('cart')->render();
    }

    public function viaCondition()
    {
        return shopViewIf('cart');
    }

    public function dynamic(string $type)
    {
        return view("orders.partials.{$type}")->render();
    }

    public function approve(ApproveOrderRequest $request, Order $order)
    {
        $order->update(['status' => 'approved']);
        SendOrderSummaryJob::dispatch($order);

        return back();
    }

    public function cancel(Order $order)
    {
        $order->update(['status' => 'cancelled']);

        return back();
    }

    protected function partial(string $name)
    {
        return view($name)->render();
    }

    public function conditional(Request $request)
    {
        return view('orders.index', ['order' => Order::first()])->fragmentIf($request->ajax(), 'table');
    }

    public function conditionals(Request $request)
    {
        return view('orders.index', ['order' => Order::first()])->fragmentsIf($request->ajax(), ['table']);
    }
}
