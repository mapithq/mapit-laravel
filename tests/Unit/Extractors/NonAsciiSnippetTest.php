<?php

use Illuminate\Filesystem\Filesystem;
use Mapit\Extractors\ControllerExtractor;
use Mapit\Extractors\MigrationExtractor;
use Mapit\Extractors\ModelExtractor;
use Mapit\Extractors\RouteExtractor;
use Mapit\Graph\Graph;
use Mapit\Scanner;

/*
 * Arabic comments hold the byte 0x85 (the letter meem is D9 85), which must not count as a line end:
 * every snippet is the text of the line it names. Invented app, written to a temporary directory.
 */

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/mapit-arabic-'.bin2hex(random_bytes(6));
    $files = [
        'routes/web.php' => <<<'PHP'
            <?php

            use App\Http\Controllers\OrderController;
            use Illuminate\Support\Facades\Route;

            // قائمة الطلبات من المتجر
            // استلام الطلب
            Route::post('/orders', [OrderController::class, 'store']);
            PHP,
        'app/Http/Controllers/OrderController.php' => <<<'PHP'
            <?php

            namespace App\Http\Controllers;

            use App\Models\Order;

            class OrderController
            {
                // رقم الطلب من المستخدم
                // ثم نحفظه مع التاريخ
                public function store()
                {
                    Order::create([]);
                }
            }
            PHP,
        'app/Models/Order.php' => <<<'PHP'
            <?php

            namespace App\Models;

            use Illuminate\Database\Eloquent\Model;

            // نموذج الطلب: المبلغ والمستلم
            class Order extends Model
            {
                // عميل الطلب
                public function customer()
                {
                    return $this->belongsTo(Customer::class);
                }
            }
            PHP,
        'app/Models/Customer.php' => <<<'PHP'
            <?php

            namespace App\Models;

            use Illuminate\Database\Eloquent\Model;

            class Customer extends Model {}
            PHP,
        'database/migrations/2024_01_01_000000_create_orders_table.php' => <<<'PHP'
            <?php

            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Database\Schema\Blueprint;
            use Illuminate\Support\Facades\Schema;

            return new class extends Migration
            {
                // جدول الطلبات مع المبلغ
                public function up()
                {
                    Schema::create('orders', function (Blueprint $table) {
                        // رقم المستلم
                        $table->id();
                    });
                }
            };
            PHP,
    ];
    foreach ($files as $path => $source) {
        (new Filesystem)->ensureDirectoryExists(dirname("{$this->root}/{$path}"));
        file_put_contents("{$this->root}/{$path}", $source);
    }
});

afterEach(function () {
    (new Filesystem)->deleteDirectory($this->root);
});

/**
 * Every piece of evidence in these files must quote the line it names. A `convention:` snippet is
 * written by Mapit, not read from the file.
 *
 * @return list<string> the files that had evidence
 */
function expectSnippetsOnTheirLines(Graph $graph, string $root): array
{
    $seen = [];
    foreach ([...$graph->nodes(), ...$graph->edges()] as $item) {
        foreach ($item->evidence as $evidence) {
            if (str_starts_with($evidence->snippet, 'convention:')) {
                continue;
            }
            $line = explode("\n", str_replace("\r", '', (string) file_get_contents("{$root}/{$evidence->file}")))[$evidence->line - 1];
            expect($evidence->snippet)->toBe(trim($line), "{$evidence->file}:{$evidence->line}");
            $seen[$evidence->file] = true;
        }
    }
    ksort($seen);

    return array_keys($seen);
}

it('quotes the right line of a route file, a controller, a model and a migration', function (string $eol) {
    foreach ((new Filesystem)->allFiles($this->root) as $file) {
        file_put_contents($file->getPathname(), str_replace("\n", $eol, str_replace("\r\n", "\n", $file->getContents())));
    }

    $graph = (new Scanner([new RouteExtractor, new ControllerExtractor, new ModelExtractor, new MigrationExtractor]))
        ->scan($this->root)->graph;

    expect(expectSnippetsOnTheirLines($graph, $this->root))->toBe([
        'app/Http/Controllers/OrderController.php',
        'app/Models/Customer.php',
        'app/Models/Order.php',
        'database/migrations/2024_01_01_000000_create_orders_table.php',
        'routes/web.php',
    ]);
})->with(['LF' => "\n", 'CRLF' => "\r\n"]);
