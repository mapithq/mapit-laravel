<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::command('orders:prune')->daily();

Artisan::command('orders:flush', function () {
    DB::table('order_drafts')->truncate();
})->purpose('Empty the drafts');

Artisan::command(config('orders.command'), function () {
    DB::table('order_drafts')->delete();
});
