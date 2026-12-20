<?php

use Illuminate\Support\Facades\Route;

Route::inertia('/orders', 'Orders/Index')->name('orders.index');
Route::get('/reports/orders.csv', fn () => response('id,total'))->name('reports.orders');
