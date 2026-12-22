<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'storefront.home')->name('storefront.home');
Route::view('/cart', 'storefront.cart')->name('storefront.cart');
