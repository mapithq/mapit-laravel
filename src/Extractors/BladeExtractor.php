<?php

namespace Mapit\Extractors;

use Illuminate\Support\Str;
use Mapit\Blade\AppUrl;
use Mapit\Blade\BladeSource;
use Mapit\Blade\ClassComponents;
use Mapit\Blade\RoleDirectives;
use Mapit\Blade\RouteHelpers;
use Mapit\Blade\Target;
use Mapit\Blade\TargetParser;
use Mapit\Blade\ViewElement;
use Mapit\Blade\ViewScanner;
use Mapit\Controllers\ClassKinds;
use Mapit\Detect\Stack;
use Mapit\Detect\StackDetector;
use Mapit\Graph\Confidence;
use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Evidence;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Livewire\ComponentRegistry;
use Mapit\Livewire\ComponentViews;
use Mapit\Resolve\RouteMatcher;
use Mapit\Routes\ClassLocator;
use Mapit\Support\ProjectFiles;
use Mapit\Support\StaticFiles;

/**
 * The UI layer, read from Blade source without compiling it (ADR 0012).
 *
 * Nodes: `page` (one per view), `ui_element`; `route:?:` placeholders, `policy`
 * and `middleware` references. Edges: `contains`, `includes`, `navigates_to`,
 * `submits_to`, `authorized_by`, `protected_by`.
 */
final class BladeExtractor implements Extractor
{
    private const NAME = 'BladeExtractor';

    private ProjectFiles $files;

    private Graph $graph;

    private ClassLocator $locator;

    private ClassKinds $kinds;

    private ClassComponents $components;

    private TargetParser $targets;

    private StaticFiles $static;

    /** Null when the app does not use Livewire. */
    private ?ComponentRegistry $livewire = null;

    private ?ComponentViews $componentViews = null;

    /** @var array<string, true> inline component templates already scanned */
    private array $inline = [];

    /** @var array<string, string> dotted view name => file */
    private array $views = [];

    public function supports(Stack $stack): bool
    {
        return true;
    }

    public function extract(ProjectFiles $files, Graph $graph): void
    {
        $this->files = $files;
        $this->graph = $graph;
        $this->locator = new ClassLocator($files);
        $this->kinds = new ClassKinds($this->locator, $files);

        $this->components = new ClassComponents($this->locator);
        $stack = (new StackDetector)->detect($files->root());
        $this->livewire = $stack->hasLivewire ? new ComponentRegistry($files, $this->locator, $stack->livewireMajor) : null;
        $this->componentViews = $this->livewire === null ? null : new ComponentViews($files, $this->locator, $this->livewire);
        $this->inline = [];
        $this->targets = new TargetParser(AppUrl::of($files), RouteHelpers::of($files), $this->static = StaticFiles::of($files), RouteMatcher::domainsOf($graph->nodes()));

        $this->views = $files->viewNames();

        foreach ($this->views as $view => $file) {
            $source = new BladeSource($this->files->read($file));
            if (ProjectFiles::isPlainView($file)) {
                $this->plainPage((string) $view, $file, $source);

                continue;
            }
            $this->page((string) $view, $file, $source);
        }

        $this->fullPages();
    }

    /** A route's full-page component includes the view it renders, as an embed does. */
    private function fullPages(): void
    {
        if ($this->livewire === null) {
            return;
        }
        foreach ($this->graph->nodes() as $node) {
            $class = $node->meta['class'] ?? null;
            if ($node->type !== NodeType::Page || ! str_starts_with($node->id, 'page:livewire::') || ! is_string($class)
                || $this->livewire->isFilament($class) || $this->locator->declaration($class) === null) {
                continue;
            }
            $include = ['directive' => 'livewire', 'guards' => [], 'access' => [], 'inferred' => false, 'via' => ComponentRegistry::VIA_CLASS];
            foreach ($this->componentViews($class, $this->livewire->nameOf($class), $include, []) as $link) {
                $this->link($node->id, $link['view'], $link['evidence'], $link['include'], $class);
            }
        }
    }

    /**
     * What `@livewire` or `<livewire:…>` leads to. A name that no class has, or that is only known at run time, is
     * noted on the page for the resolver to report.
     *
     * @param  array<string, mixed>  $include
     * @param  list<array<string, mixed>>  $unresolved
     * @return list<array{view: string, evidence: non-empty-list<Evidence>, include: array<string, mixed>, component: ?string}>
     */
    private function embed(string $file, BladeSource $source, array $include, array &$unresolved): array
    {
        if ($this->livewire === null) {
            return [];
        }
        $written = $include['class'] === null ? $include['view'] : null;
        $at = $this->evidence($source, $file, $include['line']);
        $found = match (true) {
            $include['dynamic'] => null,
            $written !== null => $this->livewire->resolve($written),
            $this->locator->declaration($include['class']) !== null => ['class' => $include['class'], 'via' => ComponentRegistry::VIA_CLASS, 'inferred' => false],
            default => null,
        };
        if ($found === null) {
            $unresolved[] = ['name' => $include['view'], 'reason' => $include['dynamic'] ? 'dynamic' : 'no-class', 'evidence' => $at->toArray()];

            return [];
        }
        if ($this->livewire->isFilament($found['class'])) {
            return [];
        }

        return $this->componentViews(
            $found['class'],
            $written ?? $this->livewire->nameOf($found['class']),
            [...$include, 'inferred' => $found['inferred'], 'name' => $written, 'via' => $found['via']],
            [$at],
        );
    }

    /**
     * One link per view the component renders; with several, which one runs is unknown.
     *
     * @param  array<string, mixed>  $include
     * @param  list<Evidence>  $use  where the component is embedded; none for a full page
     * @return list<array{view: string, evidence: non-empty-list<Evidence>, include: array<string, mixed>, component: string}>
     */
    private function componentViews(string $class, string $name, array $include, array $use): array
    {
        $views = $this->livewire->views($class, $name, $this->views);
        $include['inferred'] = $include['inferred'] || count($views) > 1;

        $links = [];
        foreach ($views as $view) {
            $evidence = $use;
            if ($view['file'] !== null) {
                $evidence[] = $this->evidence(new BladeSource($this->files->read($view['file'])), $view['file'], $view['line']);
            } elseif ($use === []) {
                $declared = $this->locator->declaration($class);
                $evidence[] = $this->evidence(new BladeSource($this->files->read($declared['file'])), $declared['file'], $declared['node']->getStartLine());
            }
            $links[] = ['view' => $view['view'], 'evidence' => $evidence, 'include' => $include, 'component' => $class];
        }

        return $links;
    }

    /**
     * A `.php` view is not Blade, so it is not scanned: the page exists (an include of it resolves)
     * but has no elements or includes. Reading it as PHP is a known gap (docs/known-issues.md, U7).
     */
    private function plainPage(string $view, string $file, BladeSource $source): void
    {
        $this->graph->addNode(new Node(
            "page:{$view}", NodeType::Page, $view, $file, 1, ['plain_php' => true],
            Confidence::Certain, [$this->evidence($source, $file, 1)],
        ));
    }

    /** @param  int  $start  the line the template begins on: 1 unless it is inline in a class */
    private function page(string $view, string $file, BladeSource $source, int $start = 1): void
    {
        $scan = new ViewScanner($source, $this->targets);
        $page = "page:{$view}";

        $this->graph->addNode(new Node(
            $page, NodeType::Page, $view, $file, $start,
            array_filter([
                'layout' => $scan->layout,
                'sections' => array_values(array_unique($scan->sections)),
                'livewire' => array_values(array_unique($scan->livewire)),
            ]),
            Confidence::Certain, [$this->evidence($scan->source, $file, $start)],
        ));

        // One edge stands for every include of a view, so it is only guarded when they all agree.
        $access = [];
        foreach ($scan->includes as $include) {
            $access[$this->includeKey($include)][serialize(RoleDirectives::rules($include['guards']))] = RoleDirectives::rules($include['guards']);
        }
        $links = $unresolved = [];
        foreach ($scan->includes as $include) {
            $rules = $access[$this->includeKey($include)];
            $include['access'] = count($rules) === 1 ? reset($rules) : [];
            $found = $include['directive'] === 'livewire'
                ? $this->embed($file, $scan->source, $include, $unresolved)
                : $this->includes($file, $scan->source, $include);
            $links = [...$links, ...$found];
        }
        // A link to another route domain is numbered after the rest, so it never takes over the id of a
        // plain link to the same path. A `form=` button takes its `~N` after all of those (the sort is stable).
        $elements = $scan->elements;
        usort($elements, static fn (ViewElement $a, ViewElement $b): int => [$a->joined, $a->target?->routed ?? false] <=> [$b->joined, $b->target?->routed ?? false]);

        $seen = [];
        foreach ($elements as $element) {
            $target = match (true) {
                $element->kind === 'livewire' => $element->meta['livewire']['action'],
                $element->method === 'JS' => $element->hint ?? '?',
                $element->target?->kind === Target::DYNAMIC => '?',
                default => $element->target->value,
            };
            $key = "ui_element:{$view}:{$element->kind}:{$element->method}:{$target}";
            $seen[$key] = ($seen[$key] ?? 0) + 1;

            $this->element($seen[$key] > 1 ? "{$key}~{$seen[$key]}" : $key, $view, $file, $scan->source, $element, $target, $unresolved);
        }
        if ($unresolved !== []) {
            $this->graph->addNode(new Node($page, NodeType::Page, $view, $file, $start, ['livewire_unresolved' => $unresolved], Confidence::Certain, [$this->evidence($scan->source, $file, $start)]));
        }

        // Grouped by the view reached, however each use named it.
        $uses = [];
        foreach ($links as $link) {
            $uses[$link['view']][] = $link['include'];
        }
        foreach ($links as $link) {
            $this->link($page, $link['view'], $link['evidence'], [...$link['include'], ...$this->shared($uses[$link['view']])], $link['component']);
        }
    }

    /** @param  array{view: string, directive: string, class: ?string}  $include */
    private function includeKey(array $include): string
    {
        return match (true) {
            $include['directive'] === 'livewire' => "livewire:{$include['view']}",
            $include['class'] !== null => 'components.'.$this->tagOf($include['class']),
            $include['directive'] === 'x' => "components.{$include['view']}",
            default => $include['view'],
        };
    }

    /** The name `<x-…>` would give the class; the class itself when it has none. */
    private function tagOf(string $class): string
    {
        if (! str_starts_with($class, 'App\\View\\Components\\')) {
            return $class;
        }

        return implode('.', array_map(Str::kebab(...), explode('\\', substr($class, strlen('App\\View\\Components\\')))));
    }

    /**
     * What one use of a view or component leads to.
     *
     * @param  array<string, mixed>  $include
     * @return list<array{view: string, evidence: non-empty-list<Evidence>, include: array<string, mixed>, component: ?string}>
     */
    private function includes(string $file, BladeSource $source, array $include): array
    {
        $view = $include['view'];
        if ($include['class'] !== null) {
            return $this->classComponent($file, $source, [...$include, 'view' => $this->tagOf($include['class'])], $include['class']);
        }
        if ($include['directive'] === 'x' && ! str_contains($view, '::')) {
            $class = $this->components->classOf($view);
            if ($class !== null) {
                return $this->classComponent($file, $source, $include, $class);
            }
            $view = isset($this->views["components.{$view}"]) ? "components.{$view}" : "components.{$view}.index";
            if (! isset($this->views[$view])) {
                return [];
            }
        }
        if ($include['optional'] && ! isset($this->views[$view])) {
            return [];
        }

        return [['view' => $view, 'evidence' => [$this->evidence($source, $file, $include['line'])], 'include' => $include, 'component' => null]];
    }

    /**
     * Includes what `render()` returns; with several results, which one runs is unknown.
     *
     * @param  array<string, mixed>  $include
     * @return list<array{view: string, evidence: non-empty-list<Evidence>, include: array<string, mixed>, component: ?string}>
     */
    private function classComponent(string $file, BladeSource $source, array $include, string $class): array
    {
        $renders = $this->components->renders($class);
        $include['inferred'] = count($renders) > 1;

        $links = [];
        foreach ($renders as $render) {
            $view = $render['view'] ?? "component::{$include['view']}";
            $template = $render['template'] === null ? null
                : new BladeSource(str_repeat("\n", $render['line'] - 1).$render['template']);

            if ($template !== null && ! isset($this->inline[$view])) {
                $this->inline[$view] = true;
                $this->page($view, $render['file'], $template, $render['line']);
            }

            $links[] = ['view' => $view, 'evidence' => [
                $this->evidence($source, $file, $include['line']),
                $this->evidence($template ?? new BladeSource($this->files->read($render['file'])), $render['file'], $render['line']),
            ], 'include' => $include, 'component' => $class];
        }

        return $links;
    }

    /**
     * What one edge may say when it stands for every use of a view: each value only when they all agree. `passes` and
     * `in_loop` also need every use to be a component.
     *
     * @param  non-empty-list<array<string, mixed>>  $uses
     * @return array{passes: list<string>, in_loop: bool, name: ?string, via: ?string, access: array<mixed>}
     */
    private function shared(array $uses): array
    {
        $agreed = static function (string $key) use ($uses): mixed {
            $values = array_map(static fn (array $use): mixed => $use[$key] ?? null, $uses);

            return count(array_unique(array_map(serialize(...), $values))) === 1 ? $values[0] : null;
        };
        $component = ! in_array(null, array_map(static fn (array $use): ?array => $use['passes'], $uses), true);

        return [
            'passes' => $component ? $agreed('passes') ?? [] : [],
            'in_loop' => $component && ! in_array(false, array_column($uses, 'in_loop'), true),
            'name' => $agreed('name'),
            'via' => $agreed('via'),
            'access' => $agreed('access') ?? [],
        ];
    }

    /**
     * @param  non-empty-list<Evidence>  $evidence
     * @param  array<string, mixed>  $include
     */
    private function link(string $page, string $view, array $evidence, array $include, ?string $component = null): void
    {
        $confidence = $include['inferred'] ? Confidence::Inferred : Confidence::Certain;

        // A view defined here gets its location from its own pass; a missing one is the resolver's to report.
        $this->graph->addNode(new Node("page:{$view}", NodeType::Page, $view, null, null, [], $confidence, $evidence));
        $this->graph->addEdge(new Edge(
            $page, "page:{$view}", EdgeType::Includes, $confidence, $evidence,
            array_filter([
                'directive' => $include['directive'],
                'conditional' => in_array($include['directive'], ['includeWhen', 'includeUnless'], true),
                'guards' => $include['guards'],
                'access' => $include['access'] ?? [],
                'component' => $component,
                'passes' => $include['passes'] ?? [],
                'in_loop' => $include['in_loop'] ?? false,
                'name' => $include['name'] ?? null,
                'via' => $include['via'] ?? null,
            ]),
        ));
    }

    /** @param  list<array<string, mixed>>  $unresolved */
    private function element(string $id, string $view, string $file, BladeSource $source, ViewElement $element, string $target, array &$unresolved): void
    {
        $evidence = array_map(fn (int $line): Evidence => $this->evidence($source, $file, $line), $element->lines);
        $roleLines = array_column(array_filter($element->guards, static fn (array $g): bool => isset($g['condition'])), 'line');
        $proof = [...$evidence, ...array_map(fn (int $line): Evidence => $this->evidence($source, $file, $line), $roleLines)];
        $meta = array_filter([
            ...$element->meta,
            ...($element->label->meta ?? []),
            'page' => $view,
            'target_kind' => $element->target?->kind,
            'path' => $element->target?->kind === Target::ASSET ? $element->target->value : null,
            'file' => $element->target?->kind === Target::ASSET ? $this->static->file($element->target->value) : null,
            'target_via' => $element->target?->kind === Target::DYNAMIC ? $element->target->via : null,
            'target_reason' => $element->target?->reason,
            // A wrapper whose strip step leaves a space: the name as built, which no route has (ADR 0037).
            'target_name' => $element->target?->reason === 'strip_leaves_space' ? $element->target->value : null,
            'target_call' => $element->target?->reason === 'strip_leaves_space' ? $element->target->call : null,
            'target_wrapper_at' => $element->target?->reason === 'strip_leaves_space' ? $element->target->wrapperAt : null,
            'target_guarded' => $element->target?->reason === 'strip_leaves_space' && $element->target->guarded ? true : null,
            'params' => $element->target?->params,
            'guards' => $element->guards,
            'access' => RoleDirectives::rules($element->guards),
        ], static fn ($v): bool => $v !== null && $v !== []);
        $call = $this->componentViews !== null && $element->kind === 'livewire' ? $element->meta['livewire'] : null;
        if ($call !== null && ComponentViews::isMagic($call['action'])) {
            $meta['livewire']['magic'] = true;
        }

        $this->graph->addNode(new Node(
            $id, NodeType::UiElement, $element->label?->text ?? "{$element->kind} {$target}",
            $file, $element->lines[0], $meta, Confidence::Certain, $proof,
        ));
        $this->graph->addEdge(new Edge("page:{$view}", $id, EdgeType::Contains, Confidence::Certain, [$evidence[0]]));
        if ($call !== null && ! ($call['computed'] ?? false) && ! ComponentViews::isMagic($call['action'])) {
            $this->triggers($id, $view, $call['action'], $evidence[0], $unresolved);
        }

        $target = $element->target;
        // A dynamic target has an edge only for what its ternary branches name.
        $conditional = $target?->kind === Target::DYNAMIC;
        $choices = $conditional ? $target->choices : array_values(array_filter([$target]));
        // Ternary branches can ask for one path on different hosts, or as a root link and a relative one.
        // One edge stands for both, and it cannot name one of them: it then names neither.
        $asked = [];
        foreach ($choices as $choice) {
            $asked["{$choice->kind} {$choice->value}"][$choice->host ?? ($choice->relative ? 'relative' : '')] = true;
        }
        foreach ($choices as $choice) {
            // The `<form>` line comes before its button in the file.
            $ordered = $evidence;
            usort($ordered, Evidence::compare(...));
            $confidence = $conditional || $choice->inferred ? Confidence::Inferred : Confidence::Certain;
            $this->graph->addEdge(new Edge(
                $id, $this->route($choice, $element->method, $ordered, $confidence),
                $element->kind === 'link' ? EdgeType::NavigatesTo : EdgeType::SubmitsTo,
                $confidence, $ordered,
                match (true) {
                    $choice->via !== null => array_filter(['via' => $choice->via, 'ternary' => $conditional ?: null, 'guarded' => $choice->guarded ?: null]),
                    $conditional => ['via' => 'ternary'],
                    default => [],
                } + ($choice->kind === Target::ASSET ? ['asset' => true] : [])
                    + match (true) {
                        // Only for the resolver, which removes it: the branches do not agree on what is asked.
                        count($asked["{$choice->kind} {$choice->value}"]) > 1 => ['mixed' => true],
                        $choice->raw !== null => array_filter(['href' => $choice->raw, 'relative' => $choice->relative]),
                        default => [],
                    },
            ));
        }

        foreach ($element->guards as $guard) {
            if (isset($guard['condition'])) {
                continue; // a role requirement is `meta.access`, there is no node to link
            }
            $at = $this->evidence($source, $file, $guard['line']);
            in_array($guard['directive'], ['auth', 'guest'], true)
                ? $this->protectedBy($id, $guard, $at)
                : $this->authorizedBy($id, $guard, $at);
        }
    }

    /**
     * The component method an element runs, in a view that a component renders. A method none of them declares is
     * noted for the resolver to report.
     *
     * @param  list<array<string, mixed>>  $unresolved
     */
    private function triggers(string $element, string $view, string $action, Evidence $at, array &$unresolved): void
    {
        if (! isset($this->componentViews->all()[$view])) {
            return;
        }
        $targets = $this->componentViews->targets($view, $action);
        if ($targets['classes'] === []) {
            $unresolved[] = ['id' => "livewire:{$view}@{$action}", 'name' => $action, 'reason' => 'no-method', 'evidence' => $at->toArray()];

            return;
        }

        $confidence = $targets['inferred'] ? Confidence::Inferred : Confidence::Certain;
        foreach ($targets['classes'] as $class) {
            // A reference: `LivewireExtractor` defines the method.
            $to = "controller_action:{$class}@{$action}";
            $label = substr(strrchr('\\'.$class, '\\'), 1)."@{$action}";
            $this->graph->addNode(new Node($to, NodeType::ControllerAction, $label, null, null, [], $confidence, [$at]));
            $this->graph->addEdge(new Edge($element, $to, EdgeType::Triggers, $confidence, [$at]));
        }
    }

    /**
     * A placeholder the resolver turns into the real route.
     *
     * @param  list<Evidence>  $evidence
     */
    private function route(Target $target, string $method, array $evidence, Confidence $confidence): string
    {
        $value = $target->value;
        [$id, $meta] = match ($target->kind) {
            Target::NAME => in_array($method, ['GET', 'POST'], true)
                ? ["route:?:{$value}", ['name' => $value]]
                : ["route:?:{$method}:{$value}", ['name' => $value, 'method' => $method]],
            Target::ACTION => ["route:?:action:{$value}", ['action' => $value]],
            default => $method === 'GET'
                ? ["route:?:{$value}", ['uri' => $value]]
                : ["route:?:{$method}:{$value}", ['uri' => $value, 'method' => $method]],
        };
        if ($target->kind === Target::ASSET) {
            $meta['asset'] = true; // the resolver drops this placeholder when no route has the URI
        }

        $this->graph->addNode(new Node($id, NodeType::Route, $value, null, null, $meta, $confidence, $evidence));

        return $id;
    }

    /** @param  array<string, mixed>  $guard */
    private function protectedBy(string $element, array $guard, Evidence $evidence): void
    {
        $this->graph->addNode(new Node('middleware:auth', NodeType::Middleware, 'auth', null, null, [], Confidence::Certain, [$evidence]));
        $this->graph->addEdge(new Edge(
            $element, 'middleware:auth', EdgeType::ProtectedBy, Confidence::Certain, [$evidence],
            array_filter(['via' => '@auth', 'guard' => $guard['guard'] ?? null, 'negated' => $guard['negated'] ?? null]),
        ));
    }

    /**
     * `@can('update', $post)`: the model is guessed from the variable name, so that
     * edge is `inferred`. A gate ability without a model has no policy to point at.
     *
     * @param  array<string, mixed>  $guard
     */
    private function authorizedBy(string $element, array $guard, Evidence $evidence): void
    {
        $model = $guard['model'] ?? null;
        $guessed = $model === null;
        if ($guessed) {
            $model = isset($guard['variable']) ? 'App\\Models\\'.ucfirst($guard['variable']) : null;
        } elseif (! str_contains($model, '\\')) {
            $model = "App\\Models\\{$model}";
        }
        $policy = $model === null || $this->locator->declaration($model) === null ? null : $this->kinds->policyFor($model);
        if ($policy === null) {
            return;
        }

        $class = $policy['class'];
        $declared = $this->locator->declaration($class);
        $id = "policy:{$class}";
        $confidence = $guessed ? Confidence::Inferred : Confidence::Certain;

        $this->graph->addNode(new Node(
            $id, NodeType::Policy, substr(strrchr('\\'.$class, '\\'), 1),
            $declared['file'] ?? null, $declared === null ? null : $declared['node']->name->getStartLine(),
            [], $confidence, [$evidence],
        ));
        $this->graph->addEdge(new Edge(
            $element, $id, EdgeType::AuthorizedBy, $confidence, [$evidence],
            array_filter([
                'ability' => $guard['ability'] ?? null,
                'via' => $guessed ? 'variable-name' : $policy['via'],
                'negated' => $guard['negated'] ?? null,
            ]),
        ));
    }

    private function evidence(BladeSource $source, string $file, int $line): Evidence
    {
        return new Evidence($file, $line, self::NAME, $source->text($line));
    }
}
