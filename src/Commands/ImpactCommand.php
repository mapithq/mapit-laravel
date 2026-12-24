<?php

namespace Mapit\Commands;

use Illuminate\Console\Command;
use Mapit\Graph\Graph;
use Mapit\Impact\AmbiguousTarget;
use Mapit\Impact\ImpactAnalyzer;
use Mapit\Impact\TargetResolver;
use Mapit\Scanner;
use Symfony\Component\Console\Formatter\OutputFormatter;

/** Scans the app and lists everything that depends on one thing (ADR 0033). Writes nothing. */
class ImpactCommand extends Command
{
    /** @var string */
    protected $signature = 'mapit:impact
        {target : A class, Class@method, model, table, route name, file path or node id}
        {--json : Print the result as JSON}
        {--certain : Follow only links that are explicit in the code}';

    /** @var string */
    protected $description = 'List the pages, buttons and routes that depend on a class, table, route or file';

    public function handle(Scanner $scanner): int
    {
        $name = config('app.name');
        $root = $this->laravel->basePath();
        $graph = $scanner->scan($root, is_string($name) ? $name : null)->graph;
        $target = (string) $this->argument('target');

        try {
            $starts = (new TargetResolver)->resolve($target, $graph, $root);
        } catch (AmbiguousTarget $e) {
            $this->components->error("'{$target}' could be any of these. Use the full class name:");
            foreach ($e->candidates as $candidate) {
                $this->line('  '.$candidate);
            }

            return self::INVALID;
        }

        if ($starts === []) {
            $this->components->error("Nothing in the graph matches '{$target}'. Try a class name, table, route name or file path, or run mapit:scan --open and copy a node's technical id.");

            return self::INVALID;
        }

        $report = (new ImpactAnalyzer)->analyze($graph, $starts, (bool) $this->option('certain'))->toArray();

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), null, 'quiet');

            return self::SUCCESS;
        }

        $this->print($graph, $target, $report);

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $report */
    private function print(Graph $graph, string $target, array $report): void
    {
        $counts = $report['counts'];
        $this->newLine();
        $this->line(sprintf(
            '  <options=bold>Impact of %s</>: %d %s, %d %s, %d %s',
            $this->text($target),
            $counts['pages'], $counts['pages'] === 1 ? 'page' : 'pages',
            $counts['elements'], $counts['elements'] === 1 ? 'UI element' : 'UI elements',
            $counts['routes'], $counts['routes'] === 1 ? 'route' : 'routes',
        ));
        $this->newLine();

        foreach ($report['pages'] as $page) {
            $reason = $page['reason'] === null ? '' : ' ('.$this->text($page['reason']).')';
            $this->line('  <options=bold>Page '.$this->text($page['label']).'</>'.$reason.$this->where($page));
            foreach ($page['elements'] as $element) {
                $this->line('    '.$this->text($element['label']).$this->where($element));
                $this->chain($graph, $element['chain'], 6);
            }
            $this->newLine();
        }

        foreach (['routes' => 'Routes no page links to', 'background' => 'Background'] as $group => $title) {
            if ($report[$group] === []) {
                continue;
            }
            $this->line("  <options=bold>{$title}</>");
            foreach ($report[$group] as $entry) {
                $this->line('    '.$this->text($entry['label']).$this->where($entry));
                $this->chain($graph, $entry['chain'], 6);
            }
            $this->newLine();
        }

        if ($report['pages'] === [] && $report['routes'] === [] && $report['background'] === []) {
            $this->components->info('No page, route or scheduled task was found that depends on it. Code Mapit cannot read statically is not counted.');
        }
    }

    /** @param  list<array<string, mixed>>  $chain */
    private function chain(Graph $graph, array $chain, int $indent): void
    {
        if ($chain === []) {
            return;
        }
        $steps = array_map(function (array $step) use ($graph): string {
            $label = $graph->node($step['node'])->label ?? $step['node'];
            $query = array_filter([$step['operation'] ?? null, in_array($step['role'] ?? null, ['join', 'subquery'], true) ? $step['role'] : null]);
            $text = match (true) {
                in_array($step['edge_type'], ['reads', 'writes'], true) => "{$step['edge_type']} {$label}".($query === [] ? '' : ' ('.implode(', ', $query).')'),
                $step['edge_type'] === 'calls' && $step['method'] !== null => "{$label}::{$step['method']}()",
                default => $label,
            };

            return $this->text($text).($step['confidence'] === 'inferred' ? ' (inferred)' : '');
        }, $chain);

        $this->line(str_repeat(' ', $indent).'<fg=gray>→ '.implode(' → ', $steps).'</>');
    }

    /** @param  array<string, mixed>  $entry */
    private function where(array $entry): string
    {
        return $entry['file'] === null ? '' : '  <fg=gray>'.$this->text($entry['file'].':'.$entry['line']).'</>';
    }

    private function text(string $value): string
    {
        return OutputFormatter::escape($value);
    }
}
