<?php

use Acme\Shopkit\Http\StatusController;
use App\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

Route::get('shopkit/status', [StatusController::class, 'show'])->name('shopkit.status');
Route::get('shopkit/orders', [OrderController::class, 'index'])->name('shopkit.orders');
