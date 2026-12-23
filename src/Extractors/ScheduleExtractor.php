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
use Mapit\Routes\ClassLocator;
use Mapit\Support\ProjectFiles;
use Mapit\Support\SourceLines;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * What runs on a timer (ADR 0019): `Schedule::` in `routes/`, the console kernel's
 * `schedule()` and `withSchedule()` in `bootstrap/app.php`.
 *
 * Nodes: `scheduler` (one root), `command`; `job` references. Edges: `schedules`.
 */
final class ScheduleExtractor implements Extractor
{
    private const NAME = 'ScheduleExtractor';

    private const SCHEDULE = 'Illuminate\Console\Scheduling\Schedule';

    private const FACADE = 'Illuminate\Support\Facades\Schedule';

    private const FREQUENCY = '/^(every\w+|hourly(At)?|daily(At)?|twice\w+|weekly(On)?|monthly(On)?|quarterly(On)?|yearly(On)?|lastDayOfMonth|cron)$/';

    private ProjectFiles $files;

    private Graph $graph;

    private ClassLocator $locator;

    /** @var array<string, string> artisan name => class */
    private array $commands = [];

    public function supports(Stack $stack): bool
    {
        return true;
    }

    public function extract(ProjectFiles $files, Graph $graph): void
    {
        $this->files = $files;
        $this->graph = $graph;
        $this->locator = new ClassLocator($files);
        $this->commands = $this->commands();

        $paths = array_values(array_filter(
            ['app/Console/Kernel.php', 'bootstrap/app.php'],
            static fn (string $p): bool => is_file($files->path($p)),
        ));

        $tasks = $evidence = [];
        foreach ([...$paths, ...$files->routes()] as $file) {
            foreach ($this->tasks($file) as [$calls, $at]) {
                $line = $calls[$at]->name->getStartLine();
                $proof = $this->evidence($file, $line);
                $frequency = $this->frequency(array_slice($calls, $at + 1));
                $target = $this->target($calls[$at], $frequency, $proof);
                $tasks[] = ['target' => $target, 'frequency' => $frequency, 'file' => $file, 'line' => $line];
                $evidence[] = $proof;
            }
        }
        if ($tasks === []) {
            return;
        }

        $graph->addNode(new Node(
            'scheduler:schedule', NodeType::Scheduler, 'Scheduler', $tasks[0]['file'], $tasks[0]['line'],
            ['tasks' => $tasks], Confidence::Certain, $evidence,
        ));
        // Edges go in after the root exists.
        foreach ($tasks as $position => $task) {
            if (str_starts_with($task['target'], 'command:') || str_starts_with($task['target'], 'job:')) {
                $meta = ['frequency' => $task['frequency']] + (str_starts_with($task['target'], 'job:') ? ['method' => 'handle'] : []);
                $graph->addEdge(new Edge('scheduler:schedule', $task['target'], EdgeType::Schedules, Confidence::Certain, [$evidence[$position]], $meta));
            }
        }
    }

    /**
     * Fluent chains on the schedule that define a task.
     *
     * @return list<array{0: list<Expr\MethodCall|Expr\StaticCall>, 1: int}> the chain, and where the task call is in it
     */
    private function tasks(string $file): array
    {
        $finder = new NodeFinder;
        $stmts = $this->files->stmts($file);

        $variables = [];
        foreach ($finder->findInstanceOf($stmts, Param::class) as $param) {
            if ($param->type instanceof Name && $param->type->toString() === self::SCHEDULE && $param->var instanceof Expr\Variable) {
                $variables[$param->var->name] = true;
            }
        }

        $found = [];
        foreach ($finder->find($stmts, static fn ($n): bool => $n instanceof Expr\MethodCall || $n instanceof Expr\StaticCall) as $node) {
            $calls = [];
            while ($node instanceof Expr\MethodCall) {
                array_unshift($calls, $node);
                $node = $node->var;
            }
            if ($node instanceof Expr\StaticCall) {
                array_unshift($calls, $node);
                if (! $node->class instanceof Name || ! in_array($node->class->toString(), [self::FACADE, 'Schedule'], true)) {
                    continue;
                }
            } elseif (! $node instanceof Expr\Variable || ! is_string($node->name) || ! isset($variables[$node->name])) {
                continue;
            }
            foreach ($calls as $at => $call) {
                if ($call->name instanceof Identifier && in_array($call->name->toString(), ['command', 'job', 'call', 'exec'], true)) {
                    // The outermost chain is visited first, so it is the one kept.
                    $found[spl_object_id($call)] ??= [$calls, $at];
                    break;
                }
            }
        }
        $found = array_values($found);
        usort($found, static fn (array $a, array $b): int => $a[0][$a[1]]->name->getStartFilePos() <=> $b[0][$b[1]]->name->getStartFilePos());

        return $found;
    }

    /** The node id the task runs, or a word for what has no node. */
    private function target(Expr\MethodCall|Expr\StaticCall $call, string $frequency, Evidence $evidence): string
    {
        $kind = $call->name->toString();
        if ($kind === 'call') {
            return 'closure';
        }
        if ($kind === 'exec') {
            return 'exec';
        }
        $argument = $call->getArgs()[0]->value ?? null;

        if ($kind === 'job') {
            $class = $argument instanceof Expr\New_ && $argument->class instanceof Name
                ? $argument->class->toString()
                : ClassKinds::classConstant($argument);
            if ($class === null) {
                return 'job';
            }
            $this->graph->addNode(new Node("job:{$class}", NodeType::Job, substr(strrchr('\\'.$class, '\\'), 1), null, null, [], Confidence::Certain, [$evidence]));

            return "job:{$class}";
        }

        $class = ClassKinds::classConstant($argument);
        if ($class !== null) {
            $name = array_search(strtolower($class), array_map(strtolower(...), $this->commands), true);
        } else {
            $name = $argument instanceof Scalar\String_ ? (preg_split('/\s+/', trim($argument->value))[0] ?: false) : false;
        }
        if ($name === false) {
            return 'command';
        }

        $found = isset($this->commands[$name]) ? $this->locator->declaration($this->commands[$name]) : null;
        $this->graph->addNode(new Node(
            "command:{$name}", NodeType::Command, $name,
            $found['file'] ?? null, $found === null ? null : $found['node']->name->getStartLine(),
            $found === null ? [] : ['class' => $this->commands[$name]], Confidence::Certain, [$evidence],
        ));

        return "command:{$name}";
    }

    /** @param  list<Expr\MethodCall|Expr\StaticCall>  $calls */
    private function frequency(array $calls): string
    {
        foreach ($calls as $call) {
            $name = $call->name instanceof Identifier ? $call->name->toString() : '';
            if (preg_match(self::FREQUENCY, $name) !== 1) {
                continue;
            }
            if ($name !== 'cron') {
                return $name;
            }
            $expression = $call->getArgs()[0]->value ?? null;

            return $expression instanceof Scalar\String_ ? "cron:{$expression->value}" : '?';
        }

        return '?';
    }

    /** @return array<string, string> artisan name => class, from `$signature` or `$name` */
    private function commands(): array
    {
        $commands = [];
        foreach ($this->files->app() as $file) {
            foreach ((new NodeFinder)->findInstanceOf($this->files->stmts($file), Stmt\Class_::class) as $class) {
                if ($class->namespacedName === null || $class->isAbstract() || ! str_contains("\\{$class->namespacedName}", '\\Console\\')) {
                    continue;
                }
                foreach ($class->getProperties() as $property) {
                    foreach ($property->props as $prop) {
                        if (in_array($prop->name->toString(), ['signature', 'name'], true) && $prop->default instanceof Scalar\String_) {
                            $name = preg_split('/\s+/', trim($prop->default->value))[0];
                            $commands[$name] = $class->namespacedName->toString();
                        }
                    }
                }
            }
        }

        return $commands;
    }

    private function evidence(string $file, int $line): Evidence
    {
        return new Evidence($file, $line, self::NAME, SourceLines::split($this->files->read($file))[$line - 1] ?? '');
    }
}
