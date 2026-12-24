<?php

namespace Mapit\Extractors;

use Illuminate\Support\Str;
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
use PhpParser\Node as AstNode;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Eloquent models, the table each one maps to and how they relate (ADR 0009).
 *
 * Nodes: `model` (defined here); `table` and related `model` references.
 * Edges: `maps_to_table`, `relates_to`.
 */
final class ModelExtractor implements Extractor
{
    private const NAME = 'ModelExtractor';

    /** Relation method => its parameter names, as in Eloquent's HasRelationships. */
    private const RELATIONS = [
        'hasOne' => ['related', 'foreignKey', 'localKey'],
        'hasMany' => ['related', 'foreignKey', 'localKey'],
        'belongsTo' => ['related', 'foreignKey', 'ownerKey', 'relation'],
        'belongsToMany' => ['related', 'table', 'foreignPivotKey'],
        'hasOneThrough' => ['related', 'through', 'firstKey'],
        'hasManyThrough' => ['related', 'through', 'firstKey'],
        'morphOne' => ['related', 'name', 'type', 'id'],
        'morphMany' => ['related', 'name', 'type', 'id'],
        'morphTo' => ['name', 'type', 'id'],
        'morphToMany' => ['related', 'name', 'table', 'foreignPivotKey'],
        'morphedByMany' => ['related', 'name', 'table', 'foreignPivotKey'],
    ];

    private ProjectFiles $files;

    private ClassLocator $locator;

    /** @var array<string, list<string>> */
    private array $lines = [];

    public function supports(Stack $stack): bool
    {
        return true;
    }

    public function extract(ProjectFiles $files, Graph $graph): void
    {
        $this->files = $files;
        $this->locator = new ClassLocator($files);
        $this->lines = [];
        $kinds = new ClassKinds($this->locator, $files);

        foreach ($files->app() as $file) {
            foreach ((new NodeFinder)->findInstanceOf($this->locator->stmts($file), Stmt\Class_::class) as $class) {
                $name = $class->namespacedName?->toString();
                if ($name === null || $class->isAbstract() || $kinds->of($name) !== ClassKinds::MODEL) {
                    continue;
                }
                $this->model($graph, $name, $class, $file);
            }
        }
    }

    private function model(Graph $graph, string $name, Stmt\Class_ $class, string $file): void
    {
        $lineage = $this->lineage($class, $file);
        $line = $class->name->getStartLine();
        $evidence = [$this->evidence($file, $line)];
        $id = "model:{$name}";

        $meta = [];
        [$table, $resolvedBy] = $this->table($name, $lineage);
        if ($table !== null) {
            $meta += ['table' => $table, 'table_resolved_by' => $resolvedBy];
        }
        foreach (['fillable', 'guarded'] as $property) {
            $default = $this->property($lineage, $property);
            if ($default === null) {
                continue;
            }
            $values = $this->strings($default);
            $values === null ? $meta["{$property}_partial"] = true : $meta[$property] = $values;
        }
        $meta += $this->casts($lineage);

        $morphTo = [];
        $relations = [];
        foreach ($this->methods($lineage) as ['method' => $method, 'file' => $declaredIn]) {
            foreach ($this->relationCalls($method) as $call) {
                $relation = $call->name->toString();
                if ($relation === 'morphTo') {
                    $morphTo[] = $method->name->toString();

                    continue;
                }
                $related = $this->className($this->argument($call, 'related'), $name);
                if ($related !== null) {
                    $relations[] = [$related, $this->relationMeta($name, $related, $method->name->toString(), $call, $lineage), $declaredIn, $method->name->getStartLine()];
                }
            }
        }
        if ($morphTo !== []) {
            $meta['morph_to'] = $morphTo;
        }

        $graph->addNode(new Node($id, NodeType::Model, $class->name->toString(), $file, $line, $meta, Confidence::Certain, $evidence));

        if ($table !== null) {
            $graph->addNode(new Node("table:{$table}", NodeType::Table, $table, null, null, [], Confidence::Certain, $evidence));
            $graph->addEdge(new Edge($id, "table:{$table}", EdgeType::MapsToTable, Confidence::Certain, $evidence, ['table' => $table, 'via' => $resolvedBy]));
        }

        foreach ($relations as [$related, $relationMeta, $declaredIn, $at]) {
            $proof = [$this->evidence($declaredIn, $at)];
            $graph->addNode(new Node("model:{$related}", NodeType::Model, class_basename($related), null, null, [], Confidence::Certain, $proof));
            $graph->addEdge(new Edge($id, "model:{$related}", EdgeType::RelatesTo, Confidence::Certain, $proof, $relationMeta));
        }
    }

    /**
     * The class, its traits, then its parents, as far as the app declares them: PHP's lookup order.
     *
     * @return list<array{node: Stmt\ClassLike, file: string}>
     */
    private function lineage(Stmt\ClassLike $class, string $file, int $depth = 0): array
    {
        $found = [['node' => $class, 'file' => $file]];
        $inherited = [];
        foreach ($class->getTraitUses() as $use) {
            array_push($inherited, ...$use->traits);
        }
        if ($class instanceof Stmt\Class_ && $class->extends !== null) {
            $inherited[] = $class->extends;
        }

        foreach ($depth < 10 ? $inherited : [] as $name) {
            $parent = $this->locator->declaration($name->toString());
            if ($parent !== null) {
                array_push($found, ...$this->lineage($parent['node'], $parent['file'], $depth + 1));
            }
        }

        return $found;
    }

    /**
     * @param  list<array{node: Stmt\ClassLike, file: string}>  $lineage
     * @return array<string, array{method: Stmt\ClassMethod, file: string}> nearest declaration per name
     */
    private function methods(array $lineage): array
    {
        $methods = [];
        foreach ($lineage as ['node' => $node, 'file' => $file]) {
            foreach ($node->getMethods() as $method) {
                $methods[$method->name->toLowerString()] ??= ['method' => $method, 'file' => $file];
            }
        }

        return $methods;
    }

    /** @param  list<array{node: Stmt\ClassLike, file: string}>  $lineage */
    private function property(array $lineage, string $name): ?Expr
    {
        foreach ($lineage as ['node' => $node]) {
            foreach ($node->getProperties() as $property) {
                foreach ($property->props as $prop) {
                    if ($prop->name->toString() === $name) {
                        return $prop->default;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Mirrors `Model::getTable()` / `Pivot::getTable()`. Nothing is returned when the
     * app computes the name.
     *
     * @param  list<array{node: Stmt\ClassLike, file: string}>  $lineage
     * @return array{0: string|null, 1: string}
     */
    private function table(string $class, array $lineage): array
    {
        if (isset($this->methods($lineage)['gettable'])) {
            return [null, ''];
        }

        $property = $this->property($lineage, 'table');
        $connection = $this->property($lineage, 'connection');
        $prefix = $connection instanceof Scalar\String_ ? "{$connection->value}." : '';

        if ($property !== null && ! $this->isNull($property)) {
            return $property instanceof Scalar\String_ ? [$prefix.$property->value, 'property'] : [null, ''];
        }

        // The framework parent declares `$table = 'notifications'`.
        if ($this->extendsDatabaseNotification($lineage)) {
            return [$prefix.'notifications', 'property'];
        }

        $table = $this->isPivot($lineage)
            ? Str::snake(Str::singular(class_basename($class)))
            : Str::snake(Str::pluralStudly(class_basename($class)));

        return [$prefix.$table, 'convention'];
    }

    /** @param  list<array{node: Stmt\ClassLike, file: string}>  $lineage */
    private function extendsDatabaseNotification(array $lineage): bool
    {
        foreach ($lineage as ['node' => $node]) {
            if ($node instanceof Stmt\Class_ && $node->extends?->toString() === 'Illuminate\Notifications\DatabaseNotification') {
                return true;
            }
        }

        return false;
    }

    /** @param  list<array{node: Stmt\ClassLike, file: string}>  $lineage */
    private function isPivot(array $lineage): bool
    {
        foreach ($lineage as ['node' => $node]) {
            if ($node instanceof Stmt\Class_ && $node->extends !== null
                && in_array(class_basename($node->extends->toString()), ['Pivot', 'MorphPivot'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `$casts` of the whole lineage, then `casts()`, which wins as it does in Laravel.
     *
     * @param  list<array{node: Stmt\ClassLike, file: string}>  $lineage
     * @return array{casts?: array<string, string>, casts_partial?: true}
     */
    private function casts(array $lineage): array
    {
        $sources = [];
        $property = $this->property($lineage, 'casts');
        if ($property !== null) {
            $sources[] = $property;
        }
        $method = $this->methods($lineage)['casts']['method'] ?? null;
        if ($method !== null) {
            $returns = (new NodeFinder)->findInstanceOf($method->stmts ?? [], Stmt\Return_::class);
            $sources[] = count($returns) === 1 ? $returns[0]->expr : null;
        }

        $casts = [];
        $partial = false;
        foreach ($sources as $source) {
            if (! $source instanceof Expr\Array_) {
                $partial = true;

                continue;
            }
            foreach ($source->items as $item) {
                $value = $item->value instanceof Scalar\String_ ? $item->value->value : ClassKinds::classConstant($item->value);
                if ($item->key instanceof Scalar\String_ && $value !== null) {
                    $casts[$item->key->value] = $value;
                } else {
                    $partial = true;
                }
            }
        }

        return ($casts === [] ? [] : ['casts' => $casts]) + ($partial ? ['casts_partial' => true] : []);
    }

    /** @return list<string>|null null unless every item is a literal string */
    private function strings(Expr $expr): ?array
    {
        if (! $expr instanceof Expr\Array_) {
            return null;
        }
        $values = [];
        foreach ($expr->items as $item) {
            if ($item->unpack || ! $item->value instanceof Scalar\String_) {
                return null;
            }
            $values[] = $item->value->value;
        }

        return $values;
    }

    /**
     * The `$this->hasMany(...)` calls a method returns, under any fluent chain.
     *
     * @return list<Expr\MethodCall>
     */
    private function relationCalls(Stmt\ClassMethod $method): array
    {
        $calls = [];
        foreach ((new NodeFinder)->findInstanceOf($method->stmts ?? [], Stmt\Return_::class) as $return) {
            for ($expr = $return->expr; $expr instanceof Expr\MethodCall; $expr = $expr->var) {
                if ($expr->var instanceof Expr\Variable && $expr->var->name === 'this'
                    && $expr->name instanceof AstNode\Identifier && isset(self::RELATIONS[$expr->name->toString()])
                    && ! $expr->isFirstClassCallable()) {
                    $calls[] = $expr;
                }
            }
        }

        return $calls;
    }

    /** The argument for a parameter of the relation method, passed by position or by name. */
    private function argument(Expr\MethodCall $call, string $parameter): ?Expr
    {
        $position = array_search($parameter, self::RELATIONS[$call->name->toString()], true);
        foreach ($call->getArgs() as $index => $arg) {
            if ($arg->name === null ? $index === $position : $arg->name->toString() === $parameter) {
                return $arg->value;
            }
        }

        return null;
    }

    private function className(?Expr $expr, string $self): ?string
    {
        $class = $expr instanceof Scalar\String_ ? ltrim($expr->value, '\\') : ClassKinds::classConstant($expr);

        return in_array($class, ['self', 'static'], true) ? $self : $class;
    }

    /**
     * A key written in code is kept as is. Without one, Laravel's default is recorded
     * (`via: convention`) for the three relations where it is a single obvious column.
     *
     * @param  list<array{node: Stmt\ClassLike, file: string}>  $lineage
     * @return array<string, string>
     */
    private function relationMeta(string $model, string $related, string $name, Expr\MethodCall $call, array $lineage): array
    {
        $relation = $call->name->toString();
        $meta = ['relation' => $relation, 'name' => $name];

        if (str_ends_with($relation, 'Through')) {
            $through = $this->className($this->argument($call, 'through'), $model);
            if ($through !== null) {
                $meta['through'] = $through;
            }
        }
        $pivot = in_array('table', self::RELATIONS[$relation], true) ? $this->argument($call, 'table') : null;
        if ($pivot instanceof Scalar\String_) {
            $meta['pivot_table'] = $pivot->value;
        }

        $parameter = array_values(array_intersect(['foreignKey', 'foreignPivotKey', 'firstKey', 'id'], self::RELATIONS[$relation]))[0];
        $key = $this->argument($call, $parameter);
        if ($key !== null && ! $this->isNull($key)) {
            return $key instanceof Scalar\String_ ? $meta + ['foreign_key' => $key->value] : $meta;
        }

        $default = match ($relation) {
            'hasOne', 'hasMany' => $this->conventionKey(class_basename($model), $lineage),
            'belongsTo' => $this->conventionKey(
                ($as = $this->argument($call, 'relation')) instanceof Scalar\String_ ? $as->value : $name,
                $this->relatedLineage($related),
            ),
            default => null,
        };

        return $default === null ? $meta : $meta + ['foreign_key' => $default, 'via' => 'convention'];
    }

    /**
     * `snake(name)_<primary key of the referenced model>`.
     *
     * @param  list<array{node: Stmt\ClassLike, file: string}>  $referenced
     */
    private function conventionKey(string $name, array $referenced): ?string
    {
        $primary = $this->property($referenced, 'primaryKey');
        if ($primary !== null && ! $primary instanceof Scalar\String_) {
            return null;
        }

        return Str::snake($name).'_'.($primary->value ?? 'id');
    }

    /** @return list<array{node: Stmt\ClassLike, file: string}> empty for a class outside the app */
    private function relatedLineage(string $class): array
    {
        $found = $this->locator->declaration($class);

        return $found === null ? [] : $this->lineage($found['node'], $found['file']);
    }

    private function isNull(Expr $expr): bool
    {
        return $expr instanceof Expr\ConstFetch && $expr->name->toLowerString() === 'null';
    }

    private function evidence(string $file, int $line): Evidence
    {
        $this->lines[$file] ??= SourceLines::split($this->files->read($file));

        return new Evidence($file, $line, self::NAME, $this->lines[$file][$line - 1] ?? '');
    }
}
