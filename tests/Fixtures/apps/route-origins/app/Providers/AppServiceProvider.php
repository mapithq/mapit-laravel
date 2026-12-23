<?php

namespace App\Providers;

use App\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::macro('shopResource', function (string $name): void {
            Route::get($name, [OrderController::class, 'index'])->name("{$name}.index");
            Route::get("{$name}/{id}", [OrderController::class, 'show'])->name("{$name}.show");
        });
    }
}
