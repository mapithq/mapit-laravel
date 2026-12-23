<?php

namespace Mapit\Controllers;

use Mapit\Externals\ServiceConfig;
use Mapit\Graph\Confidence;
use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Evidence;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Routes\ClassLocator;
use Mapit\Support\ProjectFiles;
use Mapit\Support\SourceLines;

/**
 * Turns what `MethodAnalyzer` finds in an entry point (action, listener, job) into
 * nodes and edges, and follows the services it calls (ADR 0007, ADR 0019).
 */
final class ChainWalker
{
    /** How many services deep a chain is analysed: entry point -> 1 -> 2 -> 3. */
    public const MAX_DEPTH = 3;

    public readonly ClassLocator $locator;

    public readonly ClassKinds $kinds;

    public readonly MethodAnalyzer $analyzer;

    private readonly Implementations $implementations;

    /** @var array<string, list<string>> */
    private array $lines = [];

    /** @param  array<string, string>  $routes  route name => route id */
    public function __construct(
        private readonly ProjectFiles $files,
        private readonly Graph $graph,
        private readonly string $extractor,
        private readonly array $routes = [],
        bool $inertia = false,
    ) {
        $this->locator = new ClassLocator($files);
        $this->kinds = new ClassKinds($this->locator, $files);
        $this->analyzer = new MethodAnalyzer($this->locator, $this->kinds, new ServiceConfig($files), $inertia, ViewHelpers::of($files));
        $this->implementations = new Implementations($files, $this->locator, $this->kinds);
    }

    public function graphNode(Node $node): void
    {
        $this->graph->addNode($node);
    }

    /**
     * Level by level, so every service method is analysed at its shallowest depth.
     *
     * @param  array<string, array{0: string, 1: string}>  $queue  service methods, as returned by `emit()`
     */
    public function follow(array $queue): void
    {
        $visited = [];
        for ($depth = 1; $depth <= self::MAX_DEPTH && $queue !== []; $depth++) {
            $next = [];
            ksort($queue, SORT_STRING);
            foreach ($queue as $key => [$class, $method]) {
                if (isset($visited[$key])) {
                    continue;
                }
                $visited[$key] = true;
                $next += $this->emit("service:{$class}", $method, $this->analyzer->method($class, $method));
            }
            $queue = $next;
        }
    }

    /**
     * @param  list<Finding>  $findings
     * @return array<string, array{0: string, 1: string}>
     */
    public function emit(string $from, ?string $fromMethod, array $findings): array
    {
        $follow = [];
        foreach ($findings as $finding) {
            // `renders`, `navigates_to` and `authorized_by` cannot start in a service (schema section 8).
            if (! in_array(NodeType::fromId($from), $finding->type->allowedFrom(), true)) {
                continue;
            }

            $evidence = [$this->evidence($finding->file, $finding->line)];
            $target = $finding->target;
            $confidence = $finding->confidence;
            $nodeMeta = $finding->nodeMeta;
            $meta = $finding->meta;

            if ($finding->type === EdgeType::NavigatesTo) {
                if (isset($this->routes[$finding->label])) {
                    $target = $this->routes[$finding->label];
                } else {
                    $confidence = Confidence::Inferred;
                    $nodeMeta = ['unresolved' => true, 'name' => $finding->label];
                }
                $meta = ['route_name' => $finding->label, ...$meta];
            }
            if (in_array($finding->type, [EdgeType::Calls, EdgeType::Reads, EdgeType::Writes, EdgeType::Dispatches, EdgeType::RequestsExternal], true) && $fromMethod !== null) {
                $meta['from_method'] = $fromMethod;
            }

            $this->node($target, $finding->label, $confidence, $nodeMeta, $evidence);
            $this->graph->addEdge(new Edge($from, $target, $finding->type, $confidence, $evidence, $meta));

            if ($finding->follow !== null) {
                foreach ($this->reached(...$finding->follow) as $next) {
                    $follow[strtolower(implode('@', $next))] = $next;
                }
            }
        }

        return $follow;
    }

    /**
     * The methods a call runs. A call on an interface first gets an edge from the interface
     * to each implementation that has the method; the hop does not cost depth.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function reached(string $class, string $method): array
    {
        if ($this->kinds->of($class) !== ClassKinds::CONTRACT) {
            return [[$class, $method]];
        }

        $reached = [];
        foreach ($this->implementations->of($class) as $implementation) {
            $to = $implementation['class'];
            if ($this->analyzer->find($to, $method) === null) {
                continue;
            }
            $evidence = [$this->evidence($implementation['file'], $implementation['line'])];
            $this->node("service:{$to}", substr(strrchr('\\'.$to, '\\'), 1), $implementation['confidence'], [], $evidence);
            $this->graph->addEdge(new Edge("service:{$class}", "service:{$to}", EdgeType::Calls, $implementation['confidence'], $evidence, [
                'method' => $method, 'from_method' => $method, 'via' => $implementation['via'], 'implementation' => true,
            ]));
            $reached[] = [$to, $method];
        }

        return $reached;
    }

    /** @param  list<Evidence>  $evidence */
    private function node(string $id, string $label, Confidence $confidence, array $meta, array $evidence): void
    {
        $type = NodeType::fromId($id);
        // A resolved route is RouteExtractor's node; only an unresolved one needs a placeholder.
        if ($type === NodeType::Route && ! isset($meta['unresolved'])) {
            $meta = ['name' => $label];
        }

        $file = $line = null;
        if ($type === NodeType::Service) {
            $found = $this->locator->declaration(substr($id, strlen('service:')));
            if ($found !== null) {
                $file = $found['file'];
                $line = $found['node']->name->getStartLine();
                array_unshift($evidence, $this->evidence($file, $line));
            }
        }

        $this->graph->addNode(new Node($id, $type, $label, $file, $line, $meta, $confidence, $evidence));
    }

    public function evidence(string $file, int $line): Evidence
    {
        $this->lines[$file] ??= SourceLines::split($this->files->read($file));

        return new Evidence($file, $line, $this->extractor, $this->lines[$file][$line - 1] ?? '');
    }
}
