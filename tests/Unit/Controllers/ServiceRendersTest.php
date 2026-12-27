<?php

use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;
use Mapit\Impact\ImpactAnalyzer;
use Mapit\Impact\ImpactRules;
use Mapit\Scanner;
use Mapit\ScanResult;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/*
 * A service method that renders a view is a `renders` edge from the service, with `from_method`
 * (ADR 0037, "`renders` from a service"). Each case is a throwaway app.
 */

/** @param  array<string, string>  $files  path => source; `<?php` and the namespace are added to classes under app/ */
function scanThrowaway(array $files, array $require = []): ScanResult
{
    $root = sys_get_temp_dir().'/mapit-service-renders-'.bin2hex(random_bytes(6));
    $files += [
        'composer.json' => json_encode(['require' => (object) $require, 'autoload' => ['psr-4' => ['App\\' => 'app/']]]),
        'routes/web.php' => "<?php\n\nuse App\\Http\\Controllers\\ShopController;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/a', [ShopController::class, 'a']);\nRoute::get('/b', [ShopController::class, 'b']);\n",
    ];
    foreach ($files as $path => $source) {
        if (str_starts_with($path, 'app/')) {
            $namespace = str_replace('/', '\\', 'App'.substr(dirname($path), 3));
            $source = "<?php\n\nnamespace {$namespace};\n\n{$source}\n";
        }
        if (! is_dir(dirname("{$root}/{$path}"))) {
            mkdir(dirname("{$root}/{$path}"), 0777, true);
        }
        file_put_contents("{$root}/{$path}", $source);
    }

    try {
        return Scanner::staticOnly()->scan($root);
    } finally {
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($walk as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($root);
    }
}

/** A controller whose actions `a` and `b` run the given statements on an injected `$pages`. */
function shopController(string $a, string $b = '', string $type = 'Pages'): string
{
    return "use App\\Services\\{$type};\n\nclass ShopController\n{\n    public function a({$type} \$pages) { {$a} }\n    public function b({$type} \$pages) { {$b} }\n}";
}

/** @return list<string> `from page from_method` of every `renders` edge that is not a `Route::view`, sorted */
function rendersFrom(Graph $graph): array
{
    $found = [];
    foreach ($graph->edges() as $edge) {
        if ($edge->type === EdgeType::Renders) {
            $found[] = trim(str_replace('App\\', '', $edge->from).' '.substr($edge->to, strlen('page:')).' '.($edge->meta['from_method'] ?? ''));
        }
    }
    sort($found);

    return $found;
}

/** @return array<string, array<string, mixed>> page => meta of its `renders` edge from `$from_method` */
function serviceRenderMeta(Graph $graph, string $method): array
{
    $found = [];
    foreach ($graph->edges() as $edge) {
        if ($edge->type === EdgeType::Renders && ($edge->meta['from_method'] ?? null) === $method) {
            $meta = $edge->meta;
            ksort($meta);
            $found[substr($edge->to, strlen('page:'))] = ['confidence' => $edge->confidence->value, ...$meta];
        }
    }
    ksort($found);

    return $found;
}

const SHOP_VIEWS = [
    'resources/views/cart.blade.php' => '<p></p>',
    'resources/views/row.blade.php' => '<p></p>',
];

it('gives a service render the meta of a controller render, agreed per method', function () {
    $graph = scanThrowaway([
        'app/Http/Controllers/ShopController.php' => shopController('$pages->html(); $pages->full();', '$pages->other();'),
        'app/Services/Pages.php' => <<<'PHP'
        class Pages
        {
            public function html() { return view('cart')->render().view('row')->fragment('rows'); }
            public function full() { view('cart')->render(); return view('cart'); }
            public function other() { return view()->first(['missing', 'cart']); }
        }
        PHP,
        ...SHOP_VIEWS,
    ])->graph;

    expect(serviceRenderMeta($graph, 'html'))->toBe([
        'cart' => ['confidence' => 'certain', 'fragment' => true, 'from_method' => 'html'],
        'row' => ['confidence' => 'certain', 'blade_fragment' => 'rows', 'fragment' => true, 'from_method' => 'html'],
    ])
        ->and(serviceRenderMeta($graph, 'full'))->toBe(['cart' => ['confidence' => 'certain', 'from_method' => 'full']])
        ->and(serviceRenderMeta($graph, 'other'))->toBe(['cart' => ['confidence' => 'inferred', 'from_method' => 'other', 'via' => 'view()->first']])
        // Three methods render `cart`: three edges, not one.
        ->and(rendersFrom($graph))->toHaveCount(4);
});

it('starts at the service node and method that reads and writes start at', function () {
    $graph = scanThrowaway([
        'app/Http/Controllers/ShopController.php' => shopController('$pages->show(); $pages->shared(); $pages->inherited(); Pages::make();'),
        'app/Services/Pages.php' => <<<'PHP'
        use App\Models\Order;

        class Pages extends Base
        {
            use Shares;

            public function show() { Order::count(); $this->again(); return view('cart'); }
            private function again() { $this->show(); return view('row'); }
            public static function make() { return view('made'); }
        }
        PHP,
        'app/Services/Shares.php' => "trait Shares\n{\n    public function shared() { return view('shared'); }\n}",
        'app/Services/Base.php' => "class Base\n{\n    public function inherited() { return view('base'); }\n}",
        'app/Models/Order.php' => 'class Order extends \\Illuminate\\Database\\Eloquent\\Model {}',
    ])->graph;

    $reads = array_values(array_filter($graph->edges(), static fn (Edge $e): bool => $e->type === EdgeType::Reads));

    expect($reads[0]->from)->toBe('service:App\Services\Pages')
        ->and($reads[0]->meta['from_method'])->toBe('show')
        ->and(rendersFrom($graph))->toBe([
            'service:Services\Pages base inherited',
            'service:Services\Pages cart show',
            'service:Services\Pages made make',
            // The private helper is walked as part of `show`, as its queries are.
            'service:Services\Pages row show',
            'service:Services\Pages shared shared',
        ]);
});

it('starts at the implementation of an interface, and stops at the depth limit', function () {
    $graph = scanThrowaway([
        'app/Http/Controllers/ShopController.php' => shopController('$pages->show();'),
        'app/Services/Pages.php' => "interface Pages\n{\n    public function show();\n}",
        'app/Services/HtmlPages.php' => "class HtmlPages implements Pages\n{\n    public function __construct(private Second \$next) {}\n    public function show() { \$this->next->show(); return view('one'); }\n}",
        'app/Services/Second.php' => "class Second\n{\n    public function __construct(private Third \$next) {}\n    public function show() { \$this->next->show(); return view('two'); }\n}",
        'app/Services/Third.php' => "class Third\n{\n    public function __construct(private Fourth \$next) {}\n    public function show() { \$this->next->show(); return view('three'); }\n}",
        'app/Services/Fourth.php' => "class Fourth\n{\n    public function show() { return view('four'); }\n}",
    ])->graph;

    expect(rendersFrom($graph))->toBe([
        'service:Services\HtmlPages one show',
        'service:Services\Second two show',
        'service:Services\Third three show',
    ]);
});

it('reads a service that only background work calls, and no render of the background work itself', function () {
    $graph = scanThrowaway([
        'routes/web.php' => "<?php\n",
        'app/Console/Commands/Export.php' => "use App\\Services\\Pages;\nuse Illuminate\\Console\\Command;\n\nclass Export extends Command\n{\n    protected \$signature = 'shop:export';\n    public function handle(Pages \$pages) { \$pages->fromCommand(); view('own-command')->render(); }\n}",
        'app/Jobs/Send.php' => "use App\\Services\\Pages;\nuse Illuminate\\Contracts\\Queue\\ShouldQueue;\n\nclass Send implements ShouldQueue\n{\n    public function handle(Pages \$pages) { \$pages->fromJob(); view('own-job')->render(); }\n}",
        'app/Events/Sold.php' => 'class Sold {}',
        'app/Listeners/Note.php' => "use App\\Events\\Sold;\nuse App\\Services\\Pages;\n\nclass Note\n{\n    public function handle(Sold \$event) { app(Pages::class)->fromListener(); view('own-listener')->render(); }\n}",
        'app/Services/Pages.php' => <<<'PHP'
        class Pages
        {
            public function fromCommand() { return view('command')->render(); }
            public function fromJob() { return view('job')->render(); }
            public function fromListener() { return view('listener')->render(); }
        }
        PHP,
    ])->graph;

    expect(rendersFrom($graph))->toBe([
        'service:Services\Pages command fromCommand',
        'service:Services\Pages job fromJob',
        'service:Services\Pages listener fromListener',
    ]);
});

it('reads a service that a Livewire component calls', function () {
    $graph = scanThrowaway([
        'routes/web.php' => "<?php\n\nuse App\\Livewire\\Cart;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/cart', Cart::class);\n",
        'app/Livewire/Cart.php' => "use App\\Services\\Pages;\nuse Livewire\\Component;\n\nclass Cart extends Component\n{\n    public function save(Pages \$pages) { \$pages->show(); }\n    public function render() { return view('livewire.cart'); }\n}",
        'app/Services/Pages.php' => "class Pages\n{\n    public function show() { return view('row')->render(); }\n}",
        'resources/views/livewire/cart.blade.php' => '<div><button wire:click="save">Save</button></div>',
        ...SHOP_VIEWS,
    ], ['livewire/livewire' => '^3.0'])->graph;

    expect(rendersFrom($graph))->toContain('service:Services\Pages row show');
});

it('reads a service that a Filament action calls', function () {
    $graph = scanThrowaway([
        'routes/web.php' => "<?php\n",
        'app/Providers/Filament/AdminPanelProvider.php' => "use Filament\\Panel;\nuse Filament\\PanelProvider;\n\nclass AdminPanelProvider extends PanelProvider\n{\n    public function panel(Panel \$panel): Panel\n    {\n        return \$panel->id('admin')->path('admin')->discoverPages(in: app_path('Filament/Pages'), for: 'App\\\\Filament\\\\Pages');\n    }\n}",
        'app/Filament/Pages/Reports.php' => "use App\\Services\\Pages;\nuse Filament\\Actions\\Action;\nuse Filament\\Pages\\Page;\n\nclass Reports extends Page\n{\n    protected function getHeaderActions(): array\n    {\n        return [Action::make('export')->action(fn () => app(Pages::class)->show())];\n    }\n}",
        'app/Services/Pages.php' => "class Pages\n{\n    public function show() { return view('row')->render(); }\n}",
        ...SHOP_VIEWS,
    ], ['filament/filament' => '^4.0'])->graph;

    expect(rendersFrom($graph))->toContain('service:Services\Pages row show');
});

it('reads an Inertia page rendered in a service that a controller calls', function () {
    $graph = scanThrowaway([
        'app/Http/Controllers/ShopController.php' => shopController('return $pages->show();'),
        'app/Services/Pages.php' => "use Inertia\\Inertia;\n\nclass Pages\n{\n    public function show() { return Inertia::render('Cart', ['total' => 1]); }\n}",
        'resources/js/Pages/Cart.vue' => '<template><p></p></template>',
    ], ['inertiajs/inertia-laravel' => '^2.0'])->graph;

    expect(rendersFrom($graph))->toBe(['service:Services\Pages inertia::Cart show']);
});

it('reports a view a service names that the app does not have as for an action', function () {
    $problems = static fn (string $action, string $service): array => array_values(array_map(
        static fn (array $p): array => [$p['code'], $p['severity'], $p['message']],
        scanThrowaway([
            'app/Http/Controllers/ShopController.php' => shopController($action),
            'app/Services/Pages.php' => "class Pages\n{\n    public function show() { {$service} }\n}",
        ])->metadata['problems'],
    ));

    $inAction = $problems("return view('gone');", '');
    $inService = $problems('$pages->show();', "return view('gone');");

    expect($inService)->toBe($inAction)
        ->and(array_column($inService, 1))->toContain('medium');
});

/** `a` shows the cart, `b` shows a row; the two methods each read their own table. */
function twoMethodApp(): Graph
{
    return scanThrowaway([
        'app/Http/Controllers/ShopController.php' => shopController('return $pages->cart();', 'return $pages->row();'),
        'app/Services/Pages.php' => <<<'PHP'
        use App\Models\Order;
        use App\Models\Line;

        class Pages
        {
            public function cart() { Order::count(); return view('cart')->render(); }
            public function row() { Line::count(); return view('row')->render(); }
        }
        PHP,
        'app/Models/Order.php' => 'class Order extends \\Illuminate\\Database\\Eloquent\\Model {}',
        'app/Models/Line.php' => 'class Line extends \\Illuminate\\Database\\Eloquent\\Model {}',
        ...SHOP_VIEWS,
    ])->graph;
}

/** Schema section 9, forwards: the pages a trace from a node reaches. */
function tracedPages(Graph $graph, string $start): array
{
    $pages = $seen = [];
    $queue = [[$start, explode('@', $start)[1]]];
    while ($queue !== []) {
        [$id, $method] = array_pop($queue);
        foreach ($graph->edges() as $edge) {
            $from = $edge->meta['from_method'] ?? null;
            if ($edge->from !== $id || ($from !== null && $from !== $method) || isset($seen[$edge->id()])) {
                continue;
            }
            $seen[$edge->id()] = true;
            if ($edge->type === EdgeType::Renders) {
                $pages[] = $edge->to;
            }
            $queue[] = [$edge->to, $edge->meta['method'] ?? null];
        }
    }
    sort($pages);

    return $pages;
}

it('traces to the view only through the call to the method that renders it', function () {
    $graph = twoMethodApp();

    expect(tracedPages($graph, 'controller_action:App\Http\Controllers\ShopController@a'))->toBe(['page:cart'])
        ->and(tracedPages($graph, 'controller_action:App\Http\Controllers\ShopController@b'))->toBe(['page:row']);
});

it('lists the page of the affected service method only, in mapit:impact', function (string $table, array $pages) {
    $report = (new ImpactAnalyzer)->analyze(twoMethodApp(), [['id' => $table, 'method' => null]])->toArray();

    expect(array_column($report['pages'], 'id'))->toBe($pages);
})->with([
    ['table:orders', ['page:cart']],
    ['table:lines', ['page:row']],
]);

it('lists every page a service renders when the service itself is the target', function () {
    $report = (new ImpactAnalyzer)->analyze(twoMethodApp(), [['id' => 'service:App\Services\Pages', 'method' => null]])->toArray();

    expect(array_column($report['pages'], 'id'))->toBe(['page:cart', 'page:row'])
        ->and($report['pages'][0]['reason'])->toBe('displays Pages');
});

it('lists the pages of every affected method of one service', function () {
    $report = (new ImpactAnalyzer)->analyze(twoMethodApp(), [
        ['id' => 'table:orders', 'method' => null], ['id' => 'table:lines', 'method' => null],
    ])->toArray();

    expect(array_column($report['pages'], 'id'))->toBe(['page:cart', 'page:row']);
});

it('lists the same pages in the viewer\'s "What depends on this?"', function (string $table, string $page, string $other) {
    $graph = twoMethodApp();
    $data = [
        'nodes' => array_map(static fn (Node $n): array => $n->toArray(), $graph->nodes()),
        'edges' => array_map(static fn (Edge $e): array => $e->toArray(), $graph->edges()),
        'metadata' => ['unresolved' => [], 'problems' => []],
    ];
    $viewer = __DIR__.'/../../../resources/viewer/';

    $process = new Process([(new ExecutableFinder)->find('node')]);
    $process->setInput(file_get_contents(__DIR__.'/../../Support/viewer-dom.js')
        .'const page = viewerPage('.json_encode($data, JSON_THROW_ON_ERROR).', '.json_encode('#node='.rawurlencode($table), JSON_THROW_ON_ERROR).', '.json_encode(ImpactRules::toArray(), JSON_THROW_ON_ERROR).");\n"
        .file_get_contents($viewer.'layout.js').file_get_contents($viewer.'viewer.js')
        ."\npage('impact').listeners.click();\nprocess.stdout.write(page('steps').textContent);");
    $process->mustRun();

    expect($process->getOutput())->toContain("Page {$page} displays Pages")->not->toContain("Page {$other}");
})->with([
    ['table:orders', 'cart', 'row'],
    ['table:lines', 'row', 'cart'],
]);
