<?php

use Illuminate\Support\Facades\Route;

Route::inertia('/orders', 'Orders/Index')->name('orders.index');
Route::get('/reports/orders.csv', fn () => response('id,total'))->name('reports.orders');

Route::inertia('/admin/users', 'Admin/Users')->name('admin.users');
Route::inertia('/admin/products', 'Admin/Products')->name('admin.products');
Route::inertia('/admin/stock', 'Admin/Stock')->name('admin.stock');
Route::inertia('/users', 'Users')->name('users');
Route::get('/admin/settings', fn () => 'admin settings')->name('admin.settings');
Route::post('/admin/settings', fn () => 'saved')->name('admin.settings.save');
Route::get('/admin/reports/{report}', fn () => 'report')->name('admin.reports.show');
Route::get('/settings', fn () => 'settings')->name('settings');

Route::get('/login', fn () => 'sign in')->name('login');
Route::domain('admin.shop.example.test')->group(function () {
    Route::inertia('/panel', 'Admin/Panel')->name('admin.panel');
    Route::get('/login', fn () => 'admin sign in')->name('admin.login');
});
