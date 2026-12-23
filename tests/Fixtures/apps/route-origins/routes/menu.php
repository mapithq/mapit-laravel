<?php

use App\Models\MenuItem;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

if (Schema::hasTable('menu_items')) {
    foreach (MenuItem::query()->where('url', '<>', '')->get() as $row) {
        Route::{$row->verb}($row->url, $row->controller.'@'.$row->method)->name($row->route_name);
    }
}
