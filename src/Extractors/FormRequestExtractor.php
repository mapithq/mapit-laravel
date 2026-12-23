<?php

namespace Mapit\Extractors;

use Mapit\Controllers\ClassKinds;
use Mapit\Detect\Stack;
use Mapit\Graph\Confidence;
use Mapit\Graph\Evidence;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Routes\ClassLocator;
use Mapit\Support\ProjectFiles;
use Mapit\Support\SourceLines;
use PhpParser\Node as AstNode;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * What each form request validates and who may send it (ADR 0008).
 *
 * Nodes: `form_request` (defined here, with `fields`, `rules`, `rules_partial` and
 * `authorize` meta). No edges: schema v1 has none starting at a form request.
 */
final class FormRequestExtractor implements Extractor
{
    private const NAME = 'FormRequestExtractor';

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
                if ($name === null || $class->isAbstract() || $kinds->of($name) !== ClassKinds::FORM_REQUEST) {
                    continue;
                }
                $graph->addNode($this->node($name, $class, $file));
            }
        }
    }

    private function node(string $name, Stmt\Class_ $class, string $file): Node
    {
        $line = $class->name->getStartLine();
        $evidence = [$this->evidence($file, $line)];
        $rules = $this->method($name, 'rules');
        $authorize = $this->method($name, 'authorize');
        foreach ([$authorize, $rules] as $found) {
            if ($found !== null) {
                $evidence[] = $this->evidence($found['file'], $found['node']->name->getStartLine());
            }
        }

        [$fields, $partial] = $rules === null ? [[], false] : $this->rules($rules['node']);
        $meta = ['fields' => array_map(strval(...), array_keys($fields)), 'rules' => $fields];
        if ($partial) {
            $meta['rules_partial'] = true;
        }
        $meta['authorize'] = $authorize === null ? ['result' => 'default'] : $this->authorize($authorize['node']);

        return new Node("form_request:{$name}", NodeType::FormRequest, $class->name->toString(), $file, $line, $meta, Confidence::Certain, $evidence);
    }

    /** @return array{file: string, node: Stmt\ClassMethod}|null the method, on the class or an app parent */
    private function method(string $class, string $method): ?array
    {
        for ($depth = 0; $depth < 10; $depth++) {
            $found = $this->locator->declaration($class);
            if ($found === null || ! $found['node'] instanceof Stmt\Class_) {
                return null;
            }
            $node = $found['node']->getMethod($method);
            if ($node !== null) {
                return ['file' => $found['file'], 'node' => $node];
            }
            if ($found['node']->extends === null) {
                return null;
            }
            $class = $found['node']->extends->toString();
        }

        return null;
    }

    /**
     * Literal arrays are read from `return [...]` and from the arguments of
     * `return array_merge(...)`. Anything else marks the result as partial.
     *
     * @return array{0: array<string, list<string>>, 1: bool} rules per field, partial
     */
    private function rules(Stmt\ClassMethod $method): array
    {
        $returns = $this->returns($method->stmts ?? []);
        $partial = count($returns) !== 1;
        $fields = [];

        foreach ($returns as $expr) {
            $arrays = [$expr];
            if (! $expr instanceof Expr\Array_) {
                $partial = true;
                $arrays = $expr instanceof Expr\FuncCall && $expr->name instanceof Name && $expr->name->toLowerString() === 'array_merge'
                    ? array_map(static fn (AstNode\Arg $a): Expr => $a->value, $expr->getArgs())
                    : [];
            }

            foreach ($arrays as $array) {
                foreach ($array instanceof Expr\Array_ ? $array->items : [] as $item) {
                    if ($item->unpack || ! $item->key instanceof Scalar\String_) {
                        $partial = true;

                        continue;
                    }
                    $fields[$item->key->value] = $this->fieldRules($item->value);
                }
            }
        }

        return [$fields, $partial];
    }

    /**
     * Returned expressions of a method body, not those of closures inside it.
     *
     * @param  array<mixed>  $nodes
     * @return list<Expr>
     */
    private function returns(array $nodes): array
    {
        $found = [];
        foreach ($nodes as $node) {
            if (is_array($node)) {
                array_push($found, ...$this->returns($node));
            } elseif ($node instanceof Stmt\Return_) {
                if ($node->expr !== null) {
                    $found[] = $node->expr;
                }
            } elseif ($node instanceof AstNode && ! $node instanceof AstNode\FunctionLike && ! $node instanceof Stmt\ClassLike) {
                $children = array_map(static fn (string $name): mixed => $node->$name, $node->getSubNodeNames());
                array_push($found, ...$this->returns($children));
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function fieldRules(Expr $value): array
    {
        if ($value instanceof Scalar\String_) {
            return explode('|', $value->value);
        }
        if (! $value instanceof Expr\Array_) {
            return [$this->rule($value)];
        }

        return array_values(array_map(fn (AstNode\ArrayItem $item): string => $item->unpack ? '?' : $this->rule($item->value), $value->items));
    }

    private function rule(Expr $expr): string
    {
        if ($expr instanceof Scalar\String_) {
            return $expr->value;
        }
        if ($expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction) {
            return 'closure';
        }
        if ($expr instanceof Expr\New_ && $expr->class instanceof Name) {
            return 'new '.$expr->class->toString();
        }

        return $this->ruleObject($expr) ?? '?';
    }

    /** `Rule::exists('a', 'b')->where('c', 1)` as written, or null when not built on `Rule::`. */
    private function ruleObject(Expr $expr): ?string
    {
        if ($expr instanceof Expr\MethodCall && $expr->name instanceof AstNode\Identifier && ! $expr->isFirstClassCallable()) {
            $base = $this->ruleObject($expr->var);

            return $base === null ? null : "{$base}->{$expr->name}({$this->arguments($expr->getArgs())})";
        }
        if ($expr instanceof Expr\StaticCall && $this->isClass($expr->class, 'Illuminate\Validation\Rule')
            && $expr->name instanceof AstNode\Identifier && ! $expr->isFirstClassCallable()) {
            return "Rule::{$expr->name}({$this->arguments($expr->getArgs())})";
        }

        return null;
    }

    /** @param  array<AstNode\Arg>  $args */
    private function arguments(array $args): string
    {
        return implode(',', array_map(fn (AstNode\Arg $a): string => $this->literal($a->value), $args));
    }

    private function literal(Expr $expr): string
    {
        return match (true) {
            $expr instanceof Scalar\String_ => $expr->value,
            $expr instanceof Scalar\Int_, $expr instanceof Scalar\Float_ => (string) $expr->value,
            $expr instanceof Expr\ConstFetch => $expr->name->toLowerString(),
            $expr instanceof Expr\Array_ => '['.implode(',', array_map(fn (AstNode\ArrayItem $i): string => $this->literal($i->value), $expr->items)).']',
            default => ClassKinds::classConstant($expr) ?? '?',
        };
    }

    /** @return array{result: string, ability?: string, subject?: string} */
    private function authorize(Stmt\ClassMethod $method): array
    {
        // Only a single `return` is understood; branching logic is never guessed at.
        $stmts = array_values(array_filter($method->stmts ?? [], static fn (Stmt $s): bool => ! $s instanceof Stmt\Nop));
        $expr = count($stmts) === 1 && $stmts[0] instanceof Stmt\Return_ ? $stmts[0]->expr : null;

        if ($expr instanceof Expr\ConstFetch && in_array($expr->name->toLowerString(), ['true', 'false'], true)) {
            return ['result' => $expr->name->toLowerString()];
        }

        return ($expr === null ? null : $this->policyCheck($expr)) ?? ['result' => 'unknown'];
    }

    /** @return array{result: string, ability: string, subject?: string}|null */
    private function policyCheck(Expr $expr): ?array
    {
        $userCan = ($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall)
            && $this->isNamed($expr->name, ['can']) && $this->isUser($expr->var);
        $gate = $expr instanceof Expr\StaticCall && $this->isClass($expr->class, 'Illuminate\Support\Facades\Gate')
            && $this->isNamed($expr->name, ['allows', 'denies', 'check']);
        if ((! $userCan && ! $gate) || $expr->isFirstClassCallable()) {
            return null;
        }

        $args = $expr->getArgs();
        if (! isset($args[0]) || ! $args[0]->value instanceof Scalar\String_) {
            return null;
        }

        $check = ['result' => 'policy', 'ability' => $args[0]->value->value];
        if (isset($args[1])) {
            $check['subject'] = $this->subject($args[1]->value);
        }

        return $check;
    }

    /** `Order::class` => the class, `$this->route('order')` => `route:order`, else `?`. */
    private function subject(Expr $expr): string
    {
        if ($expr instanceof Expr\MethodCall && $this->isNamed($expr->name, ['route'])
            && $expr->var instanceof Expr\Variable && $expr->var->name === 'this'
            && ! $expr->isFirstClassCallable() && ($expr->getArgs()[0]->value ?? null) instanceof Scalar\String_) {
            return 'route:'.$expr->getArgs()[0]->value->value;
        }

        return ClassKinds::classConstant($expr) ?? '?';
    }

    /** `$this->user()`, `auth()->user()`, `request()->user()`, `Auth::user()`. */
    private function isUser(Expr $expr): bool
    {
        if ($expr instanceof Expr\StaticCall) {
            return $this->isClass($expr->class, 'Illuminate\Support\Facades\Auth') && $this->isNamed($expr->name, ['user']);
        }

        return ($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall) && $this->isNamed($expr->name, ['user']);
    }

    /** Whether `$name` is the given facade or class, imported or through its root alias. */
    private function isClass(AstNode $name, string $class): bool
    {
        return $name instanceof Name && in_array($name->toString(), [$class, substr(strrchr($class, '\\'), 1)], true);
    }

    /** @param  list<string>  $names */
    private function isNamed(AstNode $name, array $names): bool
    {
        return $name instanceof AstNode\Identifier && in_array($name->toString(), $names, true);
    }

    private function evidence(string $file, int $line): Evidence
    {
        $this->lines[$file] ??= SourceLines::split($this->files->read($file));

        return new Evidence($file, $line, self::NAME, $this->lines[$file][$line - 1] ?? '');
    }
}
