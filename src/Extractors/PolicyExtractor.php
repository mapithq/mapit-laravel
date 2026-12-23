<?php

namespace Mapit\Extractors;

use Mapit\Controllers\ClassKinds;
use Mapit\Detect\Stack;
use Mapit\Graph\Confidence;
use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Evidence;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Policies\PolicyRegistry;
use Mapit\Routes\ClassLocator;
use Mapit\Support\ProjectFiles;
use Mapit\Support\SourceLines;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Policies, their abilities and the models they govern (ADR 0016). A policy is a
 * class registered as one, or any concrete class in a `Policies` namespace.
 *
 * Nodes: `policy`; `model` references. Edges: `governs`.
 */
final class PolicyExtractor implements Extractor
{
    private const NAME = 'PolicyExtractor';

    public function supports(Stack $stack): bool
    {
        return true;
    }

    public function extract(ProjectFiles $files, Graph $graph): void
    {
        $locator = new ClassLocator($files);
        $kinds = new ClassKinds($locator, $files);
        $registrations = (new PolicyRegistry($files))->all();
        $registered = array_map(static fn (array $r): string => strtolower($r['policy']), $registrations);

        foreach ($files->app() as $file) {
            foreach ((new NodeFinder)->findInstanceOf($files->stmts($file), Stmt\Class_::class) as $class) {
                $name = $class->namespacedName?->toString();
                if ($name === null || $class->isAbstract()) {
                    continue;
                }
                $isRegistered = in_array(strtolower($name), $registered, true);
                if (! $isRegistered && ! str_contains("\\{$name}", '\\Policies\\')) {
                    continue;
                }

                $line = $class->name->getStartLine();
                $evidence = $this->evidence($files, $file, $line);
                [$abilities, $before] = $this->abilities($class, $file, $locator);
                $meta = ['abilities' => $abilities] + ($before ? ['before' => true] : []);
                $graph->addNode(new Node(
                    "policy:{$name}", NodeType::Policy, $class->name->toString(),
                    $file, $line, $meta, Confidence::Certain, [$evidence],
                ));

                foreach ($registrations as $registration) {
                    if (strcasecmp($registration['policy'], $name) === 0) {
                        $this->governs($graph, $name, $registration['model'], 'registered', $this->evidence($files, $registration['file'], $registration['line']));
                    }
                }
                if (! $isRegistered) {
                    foreach ($this->conventionalModels($name) as $model) {
                        // The same rule `authorize()` uses, read backwards.
                        if ($kinds->of($model) === ClassKinds::MODEL && strcasecmp($kinds->policyFor($model)['class'] ?? '', $name) === 0) {
                            $this->governs($graph, $name, $model, 'convention', $evidence);
                        }
                    }
                }
            }
        }
    }

    private function governs(Graph $graph, string $policy, string $model, string $via, Evidence $evidence): void
    {
        $short = substr(strrchr('\\'.$model, '\\'), 1);
        $graph->addNode(new Node("model:{$model}", NodeType::Model, $short, null, null, [], Confidence::Certain, [$evidence]));
        $graph->addEdge(new Edge("policy:{$policy}", "model:{$model}", EdgeType::Governs, Confidence::Certain, [$evidence], ['via' => $via]));
    }

    /** @return list<string> */
    private function conventionalModels(string $policy): array
    {
        if (! preg_match('/^(?:(.*)\\\\)?Policies\\\\(\w+)Policy$/', $policy, $m)) {
            return [];
        }
        [, $base, $short] = $m;
        $prefix = $base === '' ? '' : "{$base}\\";

        return array_values(array_unique(["{$prefix}Models\\{$short}", "{$prefix}{$short}", "App\\Models\\{$short}"]));
    }

    /**
     * Public instance methods of the policy and its parents in the app.
     *
     * @return array{0: list<array{name: string, file: string, line: int}>, 1: bool} abilities by name, and whether `before()` can bypass them
     */
    private function abilities(Stmt\Class_ $class, string $file, ClassLocator $locator): array
    {
        $abilities = [];
        $before = false;
        for ($depth = 0; $depth < 5; $depth++) {
            foreach ($class->getMethods() as $method) {
                $name = $method->name->toString();
                $before = $before || $name === 'before';
                if ($method->isPublic() && ! $method->isStatic() && ! $method->isAbstract()
                    && ! str_starts_with($name, '__') && ! in_array($name, ['before', 'after'], true)) {
                    $abilities[$name] ??= ['name' => $name, 'file' => $file, 'line' => $method->name->getStartLine()];
                }
            }
            $parent = $class->extends === null ? null : $locator->declaration($class->extends->toString());
            if ($parent === null || ! $parent['node'] instanceof Stmt\Class_) {
                break;
            }
            ['file' => $file, 'node' => $class] = $parent;
        }
        ksort($abilities, SORT_STRING);

        return [array_values($abilities), $before];
    }

    private function evidence(ProjectFiles $files, string $file, int $line): Evidence
    {
        return new Evidence($file, $line, self::NAME, SourceLines::split($files->read($file))[$line - 1] ?? '');
    }
}
