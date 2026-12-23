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
use Mapit\Support\PhpParserFactory;
use Mapit\Support\ProjectFiles;
use Mapit\Support\SourceLines;
use PhpParser\Node as AstNode;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * The schema the migrations leave behind, replayed in filename order (ADR 0010).
 *
 * Nodes: `table`, with `columns` and `foreign_keys` meta.
 * Edges: `references`, one per foreign key.
 */
final class MigrationExtractor implements Extractor
{
    private const NAME = 'MigrationExtractor';

    private const TYPES = [
        'bigIncrements', 'bigInteger', 'binary', 'boolean', 'char', 'date', 'dateTime', 'dateTimeTz', 'decimal',
        'double', 'enum', 'float', 'foreignId', 'foreignUlid', 'foreignUuid', 'geography', 'geometry', 'increments',
        'integer', 'ipAddress', 'json', 'jsonb', 'longText', 'macAddress', 'mediumIncrements', 'mediumInteger',
        'mediumText', 'set', 'smallIncrements', 'smallInteger', 'string', 'text', 'time', 'timeTz', 'timestamp',
        'timestampTz', 'tinyIncrements', 'tinyInteger', 'tinyText', 'unsignedBigInteger', 'unsignedInteger',
        'unsignedMediumInteger', 'unsignedSmallInteger', 'unsignedTinyInteger', 'ulid', 'uuid', 'vector', 'year',
    ];

    /** Column methods whose name argument is optional. */
    private const DEFAULT_NAMES = ['id' => 'id', 'uuid' => 'uuid', 'ulid' => 'ulid', 'ipAddress' => 'ip_address', 'macAddress' => 'mac_address'];

    private const ON_DELETE = [
        'cascadeOnDelete' => 'cascade', 'nullOnDelete' => 'set null',
        'restrictOnDelete' => 'restrict', 'noActionOnDelete' => 'no action',
    ];

    private ProjectFiles $files;

    /**
     * @var array<string, array{file: ?string, line: ?int, evidence: list<Evidence>, partial: bool,
     *     columns: array<string, array<string, mixed>>, foreign: array<string, array{meta: array<string, string>, evidence: Evidence}>}>
     */
    private array $tables = [];

    /** @var list<string> */
    private array $lines = [];

    private string $file = '';

    public function supports(Stack $stack): bool
    {
        return true;
    }

    public function extract(ProjectFiles $files, Graph $graph): void
    {
        $this->files = $files;
        $this->tables = [];

        $migrations = $files->migrations();
        usort($migrations, static fn (string $a, string $b): int => strcmp(basename($a), basename($b)) ?: strcmp($a, $b));

        foreach ($migrations as $file) {
            $this->replay($file);
        }

        $this->write($graph);
    }

    private function replay(string $file): void
    {
        $source = $this->files->read($file);
        $this->file = $file;
        $this->lines = SourceLines::split($source);

        $finder = new NodeFinder;
        foreach ($finder->findInstanceOf(PhpParserFactory::parse($source)->stmts, Stmt\ClassMethod::class) as $method) {
            if ($method->name->toLowerString() !== 'up') {
                continue;
            }
            foreach ($finder->find($method->stmts ?? [], static fn (AstNode $n): bool => $n instanceof Expr\StaticCall || $n instanceof Expr\MethodCall) as $call) {
                $this->schemaCall($call);
            }
        }
    }

    /** `Schema::create(...)`, also behind `Schema::connection('x')->`. */
    private function schemaCall(Expr\StaticCall|Expr\MethodCall $call): void
    {
        $prefix = '';
        if ($call instanceof Expr\StaticCall) {
            if (! $this->isSchema($call->class)) {
                return;
            }
        } else {
            $on = $call->var;
            if (! $on instanceof Expr\StaticCall || ! $this->isSchema($on->class) || $this->name($on) !== 'connection') {
                return;
            }
            $connection = $this->string($this->args($on)[0] ?? null);
            if ($connection === null) {
                return;
            }
            $prefix = "{$connection}.";
        }

        $method = $this->name($call);
        $args = $this->args($call);
        $table = $this->string($args[0] ?? null);
        if ($table === null) {
            return;
        }
        $table = $prefix.$table;

        if ($method === 'drop' || $method === 'dropIfExists') {
            unset($this->tables[$table]);
        } elseif ($method === 'rename') {
            $to = $this->string($args[1] ?? null);
            if ($to !== null) {
                $this->renameTable($table, $prefix.$to);
            }
        } elseif ($method === 'create' || $method === 'table') {
            $line = $call->name->getStartLine();
            if ($method === 'create') {
                $this->tables[$table] = ['file' => $this->file, 'line' => $line] + $this->emptyTable();
            }
            $this->tables[$table] ??= $this->emptyTable();
            $this->tables[$table]['evidence'][] = $this->evidence($line);

            $closure = $args[1] ?? null;
            if ($closure instanceof Expr\Closure || $closure instanceof Expr\ArrowFunction) {
                $this->blueprint($table, $closure);
            }
        }
    }

    /** @return array{file: null, line: null, evidence: list<Evidence>, partial: bool, columns: array<string, array<string, mixed>>, foreign: array<string, mixed>} */
    private function emptyTable(): array
    {
        return ['file' => null, 'line' => null, 'evidence' => [], 'partial' => false, 'columns' => [], 'foreign' => []];
    }

    private function blueprint(string $table, Expr\Closure|Expr\ArrowFunction $closure): void
    {
        $variable = $closure->params[0]->var->name ?? null;
        $body = $closure instanceof Expr\Closure ? $closure->stmts : [new Stmt\Expression($closure->expr)];

        foreach ((new NodeFinder)->findInstanceOf($body, Stmt\Expression::class) as $statement) {
            $chain = [];
            for ($expr = $statement->expr; $expr instanceof Expr\MethodCall; $expr = $expr->var) {
                array_unshift($chain, $expr);
            }
            if ($chain !== [] && $expr instanceof Expr\Variable && $expr->name === $variable) {
                $this->statement($table, $chain);
            }
        }
    }

    /** @param  non-empty-list<Expr\MethodCall>  $chain `$table->first()->then()...` */
    private function statement(string $table, array $chain): void
    {
        $call = $chain[0];
        $method = $this->name($call);
        $args = $this->args($call);
        $first = $this->string($args[0] ?? null);
        $state = &$this->tables[$table];

        $added = [];
        if (in_array($method, self::TYPES, true) || $method === 'id') {
            $name = $args === [] ? (self::DEFAULT_NAMES[$method] ?? null) : $first;
            $name === null ? $state['partial'] = true : $added[$name] = [$method, false];
        } elseif ($method === 'foreignIdFor') {
            $model = ClassKinds::classConstant($args[0] ?? null);
            $name = isset($args[1]) ? $this->string($args[1]) : ($model === null ? null : Str::snake(class_basename($model)).'_id');
            $name === null ? $state['partial'] = true : $added[$name] = ['foreignId', false];
        } elseif ($method === 'timestamps' || $method === 'timestampsTz') {
            $type = $method === 'timestamps' ? 'timestamp' : 'timestampTz';
            $added = ['created_at' => [$type, true], 'updated_at' => [$type, true]];
        } elseif ($method === 'softDeletes' || $method === 'softDeletesTz') {
            $added[$first ?? 'deleted_at'] = [$method === 'softDeletes' ? 'timestamp' : 'timestampTz', true];
        } elseif ($method === 'rememberToken') {
            $added['remember_token'] = ['string', true];
        } elseif (preg_match('/^(nullable)?(uuid|ulid)?morphs$/i', $method, $morph) && $first !== null) {
            $nullable = ($morph[1] ?? '') !== '';
            $key = strtolower($morph[2] ?? '');
            $added = ["{$first}_type" => ['string', $nullable], "{$first}_id" => [$key === '' ? 'unsignedBigInteger' : $key, $nullable]];
        } elseif ($method === 'dropColumn') {
            $this->dropColumns($table, $this->names($args));
        } elseif ($method === 'dropConstrainedForeignId' && $first !== null) {
            $this->dropColumns($table, [$first]);
        } elseif ($method === 'dropTimestamps' || $method === 'dropTimestampsTz') {
            $this->dropColumns($table, ['created_at', 'updated_at']);
        } elseif ($method === 'dropSoftDeletes' || $method === 'dropSoftDeletesTz') {
            $this->dropColumns($table, [$first ?? 'deleted_at']);
        } elseif ($method === 'dropRememberToken') {
            $this->dropColumns($table, ['remember_token']);
        } elseif ($method === 'dropMorphs' && $first !== null) {
            $this->dropColumns($table, ["{$first}_type", "{$first}_id"]);
        } elseif ($method === 'dropForeign') {
            $this->dropForeign($table, $args[0] ?? null);
        } elseif ($method === 'renameColumn') {
            $this->renameColumn($table, $first, $this->string($args[1] ?? null));
        } elseif ($method === 'foreign') {
            $columns = $this->names($args === [] ? [] : [$args[0]]);
            if ($columns !== []) {
                $this->foreignKey($table, implode(',', $columns), $chain);
            }
        }

        foreach ($added as $name => [$type, $nullable]) {
            $state['columns'][$name] = $this->column((string) $name, $type, $nullable, $chain);
        }
        if ($added !== [] && str_starts_with($method, 'foreign')) {
            $this->foreignKey($table, (string) array_key_first($added), $chain);
        }
    }

    /**
     * @param  list<Expr\MethodCall>  $chain
     * @return array<string, mixed>
     */
    private function column(string $name, string $type, bool $nullable, array $chain): array
    {
        $column = ['name' => $name, 'type' => $type, 'nullable' => $nullable];
        foreach (array_slice($chain, 1) as $modifier) {
            $args = $this->args($modifier);
            match ($this->name($modifier)) {
                'nullable' => $column['nullable'] = ! isset($args[0]) || $this->value($args[0]) !== false,
                'default' => $column['default'] = isset($args[0]) ? $this->value($args[0]) : null,
                'useCurrent' => $column['default'] = 'CURRENT_TIMESTAMP',
                'unique' => $column['unique'] = true,
                'primary' => $column['primary'] = true,
                default => null,
            };
        }

        return $column;
    }

    /**
     * Reads `constrained()` or `references()->on()` from a chain; a chain with
     * neither is a plain column, not a foreign key.
     *
     * @param  list<Expr\MethodCall>  $chain
     */
    private function foreignKey(string $table, string $column, array $chain): void
    {
        $target = $references = $onDelete = null;
        $convention = false;
        foreach ($chain as $call) {
            $method = $this->name($call);
            $args = $this->args($call);
            if ($method === 'constrained') {
                $references = $this->string($args[1] ?? null) ?? 'id';
                $target = $this->string($args[0] ?? null);
                if ($target === null && (! isset($args[0]) || $this->value($args[0]) === null)) {
                    $target = Str::of($column)->beforeLast("_{$references}")->plural()->toString();
                    $convention = true;
                }
            } elseif ($method === 'references') {
                $references = implode(',', $this->names($args === [] ? [] : [$args[0]]));
            } elseif ($method === 'on') {
                $target = $this->string($args[0] ?? null);
            } elseif (isset(self::ON_DELETE[$method])) {
                $onDelete = self::ON_DELETE[$method];
            } elseif ($method === 'onDelete') {
                $onDelete = $this->string($args[0] ?? null);
            }
        }
        if ($target === null || $references === null || $references === '') {
            return;
        }

        // A key on a named connection points at a table of the same connection.
        $prefix = str_contains($table, '.') ? Str::before($table, '.').'.' : '';
        $meta = ['column' => $column, 'references' => "{$prefix}{$target}.{$references}"];
        if ($onDelete !== null) {
            $meta['on_delete'] = $onDelete;
        }
        if ($convention) {
            $meta['via'] = 'convention';
        }

        $this->tables[$table]['foreign'][$column] = ['meta' => $meta, 'evidence' => $this->evidence($chain[0]->name->getStartLine())];
    }

    /** @param  list<string>  $columns */
    private function dropColumns(string $table, array $columns): void
    {
        foreach ($columns as $column) {
            unset($this->tables[$table]['columns'][$column], $this->tables[$table]['foreign'][$column]);
        }
    }

    /** `dropForeign(['user_id'])` or `dropForeign('posts_user_id_foreign')`. */
    private function dropForeign(string $table, ?Expr $index): void
    {
        if ($index instanceof Expr\Array_) {
            unset($this->tables[$table]['foreign'][implode(',', $this->names([$index]))]);

            return;
        }

        foreach (array_keys($this->tables[$table]['foreign']) as $column) {
            if ($this->string($index) === str_replace(['.', ','], '_', "{$table}_{$column}_foreign")) {
                unset($this->tables[$table]['foreign'][$column]);
            }
        }
    }

    private function renameColumn(string $table, ?string $from, ?string $to): void
    {
        if ($from === null || $to === null) {
            return;
        }

        foreach (['columns', 'foreign'] as $part) {
            $renamed = [];
            foreach ($this->tables[$table][$part] as $name => $value) {
                if ($name === $from) {
                    $name = $to;
                    $part === 'columns' ? $value['name'] = $to : $value['meta']['column'] = $to;
                }
                $renamed[$name] = $value;
            }
            $this->tables[$table][$part] = $renamed;
        }
    }

    private function renameTable(string $from, string $to): void
    {
        if (! isset($this->tables[$from])) {
            return;
        }
        $this->tables[$to] = $this->tables[$from];
        unset($this->tables[$from]);

        foreach ($this->tables as &$table) {
            foreach ($table['foreign'] as &$foreign) {
                if (str_starts_with($foreign['meta']['references'], "{$from}.")) {
                    $foreign['meta']['references'] = $to.substr($foreign['meta']['references'], strlen($from));
                }
            }
        }
    }

    private function write(Graph $graph): void
    {
        foreach ($this->tables as $name => $table) {
            $name = (string) $name;
            $meta = $table['columns'] === [] ? [] : ['columns' => array_values($table['columns'])];
            if ($table['partial']) {
                $meta['columns_partial'] = true;
            }
            if ($table['foreign'] !== []) {
                $meta['foreign_keys'] = array_values(array_map(
                    static fn (array $f): array => array_diff_key($f['meta'], ['via' => true]),
                    $table['foreign'],
                ));
            }
            $graph->addNode(new Node("table:{$name}", NodeType::Table, $name, $table['file'], $table['line'], $meta, Confidence::Certain, $table['evidence']));

            foreach ($table['foreign'] as $foreign) {
                $target = Str::beforeLast($foreign['meta']['references'], '.');
                $graph->addNode(new Node("table:{$target}", NodeType::Table, $target, null, null, [], Confidence::Certain, [$foreign['evidence']]));
                $graph->addEdge(new Edge("table:{$name}", "table:{$target}", EdgeType::References, Confidence::Certain, [$foreign['evidence']], $foreign['meta']));
            }
        }
    }

    private function isSchema(AstNode $class): bool
    {
        return $class instanceof Name && in_array($class->toString(), ['Illuminate\Support\Facades\Schema', 'Schema'], true);
    }

    private function name(Expr\StaticCall|Expr\MethodCall $call): string
    {
        return $call->name instanceof AstNode\Identifier ? $call->name->toString() : '';
    }

    /** @return list<Expr> */
    private function args(Expr\StaticCall|Expr\MethodCall $call): array
    {
        return $call->isFirstClassCallable() ? [] : array_map(static fn (AstNode\Arg $a): Expr => $a->value, array_values($call->getArgs()));
    }

    private function string(?Expr $expr): ?string
    {
        return $expr instanceof Scalar\String_ ? $expr->value : null;
    }

    /**
     * `('a', 'b')` or `(['a', 'b'])`; non-literals are left out.
     *
     * @param  list<Expr>  $args
     * @return list<string>
     */
    private function names(array $args): array
    {
        if (($args[0] ?? null) instanceof Expr\Array_) {
            $args = array_map(static fn (AstNode\ArrayItem $i): Expr => $i->value, $args[0]->items);
        }

        return array_values(array_filter(array_map($this->string(...), $args), static fn (?string $s): bool => $s !== null));
    }

    /** A literal default, or `?` when it is computed. */
    private function value(Expr $expr): string|int|float|bool|null
    {
        if ($expr instanceof Scalar\String_ || $expr instanceof Scalar\Int_ || $expr instanceof Scalar\Float_) {
            return $expr->value;
        }
        if ($expr instanceof Expr\ConstFetch) {
            return match ($expr->name->toLowerString()) {
                'true' => true, 'false' => false, 'null' => null, default => '?',
            };
        }

        return '?';
    }

    private function evidence(int $line): Evidence
    {
        return new Evidence($this->file, $line, self::NAME, $this->lines[$line - 1] ?? '');
    }
}
