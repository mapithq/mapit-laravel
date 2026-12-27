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
        $this->analyzer = new MethodAnalyzer($this->locator, $this->kinds, new ServiceConfig($files), $inertia, ViewHelpers::of($files), $files);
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
        $unread = [];
        foreach ($findings as $finding) {
            // Schema section 8: `navigates_to` and `authorized_by` cannot start in a service, nor `renders` in a job or command.
            if (! in_array(NodeType::fromId($from), $finding->type->allowedFrom(), true)) {
                continue;
            }

            if ($finding->unresolved) {
                $unread[] = $finding;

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
            // A controller action is one method already, so its `renders` needs no `from_method`.
            $methodScoped = in_array($finding->type, [EdgeType::Calls, EdgeType::Reads, EdgeType::Writes, EdgeType::Dispatches, EdgeType::RequestsExternal], true)
                || ($finding->type === EdgeType::Renders && NodeType::fromId($from) === NodeType::Service);
            if ($methodScoped && $fromMethod !== null) {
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

        if ($unread !== []) {
            $this->unresolvedQueries($from, $fromMethod, $unread);
        }

        return $follow;
    }

    /**
     * Notes on the actor the queries whose table cannot be read (ADR 0038). The map holds one
     * query per line: a certain one first, then a write. The sites by reason are for
     * `metadata.unresolved`, where the resolver moves them, so no reason on a shared line is lost.
     *
     * @param  list<Finding>  $findings
     */
    private function unresolvedQueries(string $from, ?string $fromMethod, array $findings): void
    {
        $rank = static fn (Finding $f): array => [$f->confidence !== Confidence::Certain, $f->type !== EdgeType::Writes];
        usort($findings, static fn (Finding $a, Finding $b): int => $rank($a) <=> $rank($b));
        $queries = $sites = $evidence = [];
        foreach ($findings as $finding) {
            $site = "{$finding->file}:{$finding->line}";
            $found = $this->evidence($finding->file, $finding->line);
            $queries[$site] ??= array_filter([
                'from_method' => $fromMethod, 'operation' => $finding->meta['operation'], 'reason' => $finding->meta['reason'],
            ], static fn (?string $value): bool => $value !== null);
            $sites[$finding->meta['reason']][$site] = $found->toArray();
            $evidence[] = $found;
        }

        // The actor's extractor added its node before its body was walked.
        $actor = $this->graph->node($from);
        $this->graph->addNode(new Node(
            $from, NodeType::fromId($from), $actor?->label ?? $from, $actor?->file, $actor?->line,
            ['unresolved_queries' => $queries, 'unresolved_query_sites' => $sites],
            $actor?->confidence ?? Confidence::Inferred, $actor?->evidence ?? $evidence,
        ));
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
