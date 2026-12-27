<?php

use App\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
Route::get('/orders/data', [OrderController::class, 'data'])->name('orders.data');
Route::get('/orders/rows', [OrderController::class, 'rows'])->name('orders.rows');
Route::get('/orders/row', [OrderController::class, 'row'])->name('orders.row');
Route::get('/orders/make', [OrderController::class, 'make'])->name('orders.make');
Route::get('/orders/first', [OrderController::class, 'first'])->name('orders.first');
Route::get('/orders/section', [OrderController::class, 'section'])->name('orders.section');
Route::get('/orders/cast', [OrderController::class, 'cast'])->name('orders.cast');
Route::get('/orders/html', [OrderController::class, 'html'])->name('orders.html');
Route::get('/orders/both', [OrderController::class, 'both'])->name('orders.both');
Route::get('/orders/via-helper', [OrderController::class, 'viaHelper'])->name('orders.via-helper');
Route::get('/orders/via-service', [OrderController::class, 'viaService'])->name('orders.via-service');
Route::get('/orders/via-wrapper', [OrderController::class, 'viaWrapper'])->name('orders.via-wrapper');
Route::get('/orders/via-condition', [OrderController::class, 'viaCondition'])->name('orders.via-condition');
Route::get('/orders/dynamic/{type}', [OrderController::class, 'dynamic'])->name('orders.dynamic');
Route::get('/orders/conditional', [OrderController::class, 'conditional'])->name('orders.conditional');
Route::get('/orders/conditionals', [OrderController::class, 'conditionals'])->name('orders.conditionals');
Route::view('/orders/list', 'orders.list')->name('orders.list');
Route::view('/orders/inline', 'orders.inline')->name('orders.inline');
Route::view('/orders/listeners', 'orders.listeners')->name('orders.listeners');
Route::view('/orders/form', 'orders.form')->name('orders.form');
Route::view('/orders/urls', 'orders.urls')->name('orders.urls');
Route::view('/orders/tables', 'orders.tables')->name('orders.tables');
Route::view('/orders/decoys', 'orders.decoys')->name('orders.decoys');
Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
Route::get('/orders/{order}/modal', [OrderController::class, 'modal'])->name('orders.modal');
Route::post('/orders/{order}/approve', [OrderController::class, 'approve'])->name('orders.approve');
Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
