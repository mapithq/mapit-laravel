<?php

use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderNoteController;
use Illuminate\Support\Facades\Route;

Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
Route::post('/orders/{order}/notes', [OrderNoteController::class, 'update'])->name('orders.notes.update');
Route::delete('/orders/{order}/notes', [OrderNoteController::class, 'destroy'])->name('orders.notes.destroy');
