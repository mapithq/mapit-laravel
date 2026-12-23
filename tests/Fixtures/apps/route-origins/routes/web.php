<?php

use App\Http\Controllers\ReportController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'home')->name('home');

foreach (config('shop.reports') as $key => $title) {
    Route::get("reports/{$key}", [ReportController::class, 'show'])->name("reports.{$key}");
}

foreach (glob(base_path('routes/modules/*.php')) as $file) {
    require $file;
}

Route::shopResource('orders');
