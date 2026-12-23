<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Every query here names its table in a way a static reader cannot follow, or is out of scope. */
class OrderNoteExports
{
    protected string $table = 'order_notes';

    public function run(string $table, string $sql): void
    {
        DB::table($table)->get();
        DB::table(config('notes.table'))->get();
        DB::table($this->table)->delete();
        DB::table((new Order)->getTable())->count();
        DB::select($sql);
        DB::select("select * from {$table}");
        DB::select('with recent as (select * from order_notes) select * from recent');
        DB::statement('alter table order_notes add column pinned boolean');
        Schema::hasTable('order_exports');
    }
}
