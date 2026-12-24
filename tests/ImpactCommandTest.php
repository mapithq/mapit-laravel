<?php

use Illuminate\Support\Facades\Artisan;
use Mapit\Scanner;

beforeEach(function () {
    // The fixture is not the booted application, so its router must not be read.
    $this->app->bind(Scanner::class, fn () => Scanner::staticOnly());
    $this->app->setBasePath(__DIR__.'/Fixtures/apps/shop');
});

it('prints the affected pages and routes with their chains', function () {
    expect(Artisan::call('mapit:impact', ['target' => 'orders.store']))->toBe(0);

    expect(Artisan::output())->toContain('Impact of', 'POST /shop/orders', 'Page ', 'resources/views/');
});

it('prints JSON with --json', function () {
    expect(Artisan::call('mapit:impact', ['target' => 'App\Models\Product', '--json' => true]))->toBe(0);

    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($report)->toHaveKeys(['target', 'counts', 'pages', 'routes', 'background'])
        ->and($report['target'])->toBe(['model:App\Models\Product'])
        ->and($report['counts']['routes'])->toBeGreaterThan(0);
});

it('fails on a target it cannot find', function () {
    expect(Artisan::call('mapit:impact', ['target' => 'NoSuchThing']))->toBe(2);

    expect(Artisan::output())->toContain('Nothing in the graph matches');
});

function queriesImpact(string $target): array
{
    app()->setBasePath(__DIR__.'/Fixtures/apps/queries');
    expect(Artisan::call('mapit:impact', ['target' => $target, '--json' => true]))->toBe(0);

    return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The step of each chain that reaches the table, by the node that runs the query: the node the
 * step before it reaches, or the entry itself when the chain is that one step.
 *
 * @return array<string, string> actor node id => `edge_type operation role`
 */
function tableSteps(array $report): array
{
    $steps = [];
    $walk = static function (array $value) use (&$walk, &$steps): void {
        $actor = $value['id'] ?? null;
        foreach ($value['chain'] ?? [] as $step) {
            if (str_starts_with($step['node'], 'table:')) {
                $steps[$actor] = "{$step['edge_type']} ".($step['operation'] ?? '-').' '.($step['role'] ?? '-');
            }
            $actor = $step['node'];
        }
        foreach ($value as $key => $child) {
            if ($key !== 'chain' && is_array($child)) {
                $walk($child);
            }
        }
    };
    $walk($report);
    ksort($steps);

    return $steps;
}

it('reaches the buttons that write a table no model maps to, and the job between them', function () {
    $report = queriesImpact('order_notes');

    expect($report['target'])->toBe(['table:order_notes'])
        ->and(array_column($report['pages'], 'label'))->toContain('orders.show')
        ->and(array_column($report['pages'][0]['elements'], 'label'))->toBe(['Delete notes', 'Save note'])
        ->and(json_encode($report['pages']))->toContain('route:POST:\/orders\/{order}\/notes', 'job:App\\\\Jobs\\\\PruneOrderNotesJob');
});

it('gives each table of one method its own operation', function (string $table, string $step) {
    expect(tableSteps(queriesImpact($table)))->toHaveKey('job:App\Jobs\PruneOrderNotesJob', $step);
})->with([
    // The job inserts into one, deletes from one and updates one; a write is shown before a read.
    ['order_notes', 'writes delete target'],
    ['orders', 'writes update target'],
]);

it('prints the operation of a table step, and the role of a joined or subquery table', function () {
    $this->app->setBasePath(__DIR__.'/Fixtures/apps/queries');

    expect(Artisan::call('mapit:impact', ['target' => 'orders']))->toBe(0);
    expect(Artisan::output())->toContain('writes orders (update)', 'reads orders (select)');

    expect(Artisan::call('mapit:impact', ['target' => 'order_notes']))->toBe(0);
    expect(Artisan::output())->toContain('writes order_notes (upsert)', 'writes order_notes (delete)', 'reads order_notes (select, subquery)');
});

it('leaves operation and role out of a step through a model', function () {
    $this->app->setBasePath(__DIR__.'/Fixtures/apps/shop');

    expect(Artisan::call('mapit:impact', ['target' => 'App\Models\Product', '--json' => true]))->toBe(0);

    expect(Artisan::output())->not->toContain('"operation"')->not->toContain('"role"');
});
