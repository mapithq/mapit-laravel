<?php

use Acme\Shopkit\Http\StatusController;
use Illuminate\Support\Facades\Route;

Route::get('shopkit/status', [StatusController::class, 'show'])->name('shopkit.status');
