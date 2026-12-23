<?php

namespace Database\Seeders;

use App\Http\Controllers\Admin\OrderController;
use App\Models\MenuItem;
use Illuminate\Database\Seeder;

/** A trap: Mapit never reads a seeder, so no route may come from this row. */
class MenuItemSeeder extends Seeder
{
    public function run(): void
    {
        MenuItem::create(['verb' => 'get', 'url' => 'admin/orders/export', 'controller' => OrderController::class, 'method' => 'export', 'route_name' => 'admin.orders.export']);
    }
}
