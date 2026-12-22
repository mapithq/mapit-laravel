<?php

use Illuminate\Support\Facades\Route;

Route::view('/dashboard', 'panel.dashboard')->name('panel.dashboard');
Route::view('/orders', 'panel.orders')->name('panel.orders');
