<?php

namespace Mapit\Extractors;

use Illuminate\Contracts\Foundation\Application;
use Mapit\Controllers\ChainWalker;
use Mapit\Controllers\ClassKinds;
use Mapit\Controllers\MethodAnalyzer;
use Mapit\Detect\Stack;
use Mapit\Graph\Confidence;
use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Evidence;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Routes\ClassLocator;
use Mapit\Routes\HostRoutes;
use Mapit\Routes\RouteAction;
use Mapit\Routes\RouteSource;
use Mapit\Routes\RuntimeRouteReader;
use Mapit\Routes\StaticFallback;
use Mapit\Support\ProjectFiles;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\NodeFinder;

/**
 * What each routed action does, followed into the services it calls (ADR 0007).
 *
 * Nodes: `controller_action` and `service` (defined here); `form_request`, `model`,
 * `event`, `job`, `policy`, `page`, `external_api` (references).
 * Edges: `validated_by`, `calls`, `reads`, `writes`, `renders`, `navigates_to`,
 * `authorized_by`, `dispatches`, `requests_external`.
 */
final class ControllerExtractor implements Extractor
{
    public const MAX_DEPTH = ChainWalker::MAX_DEPTH;

    private const NAME = 'ControllerExtractor';

    private Graph $graph;

    private ChainWalker $walker;

    private ClassLocator $locator;

    private ClassKinds $kinds;

    private MethodAnalyzer $analyzer;

    /** Set by `supports()`: the app has `inertia-laravel`, so `Inertia::render()` names pages. */
    private bool $inertia = false;

    public function __construct(private readonly ?RuntimeRouteReader $runtime = null) {}

    public static function forApplication(Application $app): self
    {
        return new self(new RuntimeRouteReader($app->make('router'), $app->basePath(), $app->make(HostRoutes::class), $app->make(StaticFallback::class)));
    }

    public function supports(Stack $stack): bool
    {
        $this->inertia = $stack->hasInertiaServer;

        return true;
    }

    public function extract(ProjectFiles $files, Graph $graph): void
    {
        $this->graph = $graph;
        $routes = [];

        $actions = [];
        foreach (RouteSource::definitions($files, $this->runtime) as $route) {
            if ($route->name !== null) {
                $routes[$route->name] = $route->id();
            }
            $id = $route->action->nodeId();
            if ($id !== null && ! $route->vendor) {
                $actions[$id] = $route->action;
            }
        }
        ksort($actions, SORT_STRING);

        $this->walker = new ChainWalker($files, $graph, self::NAME, $routes, $this->inertia);
        $this->locator = $this->walker->locator;
        $this->kinds = $this->walker->kinds;
        $this->analyzer = $this->walker->analyzer;

        $queue = [];
        foreach ($actions as $id => $action) {
            $queue += $this->action($id, $action);
        }
        $this->walker->follow($queue);
    }

    /** @return array<string, array{0: string, 1: string}> service methods to follow */
    private function action(string $id, RouteAction $action): array
    {
        if ($action->isClosure()) {
            $closure = $this->closureAt($action->file, $action->line);
            if ($closure === null) {
                return [];
            }
            $this->graph->addNode(new Node($id, NodeType::ControllerAction, 'closure', $action->file, $action->line, ['closure' => true], Confidence::Certain, [$this->evidence($action->file, $action->line)]));
            $this->validation($id, $closure, $action->file);

            return $this->walker->emit($id, null, $this->analyzer->closure($closure, $action->file));
        }

        $found = $this->analyzer->find($action->class, $action->method);
        if ($found === null) {
            return [];
        }
        $line = $found['node']->name->getStartLine();
        $short = substr(strrchr('\\'.$action->class, '\\'), 1);
        $this->graph->addNode(new Node(
            $id, NodeType::ControllerAction, "{$short}@{$action->method}", $found['file'], $line,
            ['class' => $action->class, 'method' => $action->method],
            $action->inferred ? Confidence::Inferred : Confidence::Certain,
            [$this->evidence($found['file'], $line)],
        ));
        $this->validation($id, $found['node'], $found['file']);

        return $this->walker->emit($id, $action->method, $this->analyzer->method($action->class, $action->method));
    }

    private function validation(string $from, FunctionLike $function, string $file): void
    {
        foreach ($function->getParams() as $param) {
            $class = $this->analyzer->typeName($param->type);
            if ($class === null || $this->kinds->of($class) !== ClassKinds::FORM_REQUEST || ! $param->var instanceof Expr\Variable) {
                continue;
            }
            $evidence = [$this->evidence($file, $param->getStartLine())];
            $to = "form_request:{$class}";
            $this->graph->addNode(new Node($to, NodeType::FormRequest, substr(strrchr('\\'.$class, '\\'), 1), null, null, [], Confidence::Certain, $evidence));
            $this->graph->addEdge(new Edge($from, $to, EdgeType::ValidatedBy, Confidence::Certain, $evidence, ['parameter' => '$'.$param->var->name, 'via' => 'type-hint']));
        }
    }

    private function closureAt(?string $file, ?int $line): ?FunctionLike
    {
        if ($file === null || $line === null) {
            return null;
        }
        $found = (new NodeFinder)->find(
            $this->locator->stmts($file),
            static fn ($n): bool => ($n instanceof Expr\Closure || $n instanceof Expr\ArrowFunction) && $n->getStartLine() === $line,
        );

        // A group closure and a route closure can open on one line: the innermost is the route's.
        return $found === [] ? null : end($found);
    }

    private function evidence(string $file, int $line): Evidence
    {
        return $this->walker->evidence($file, $line);
    }
}
