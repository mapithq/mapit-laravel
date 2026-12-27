<?php

namespace Mapit\Extractors;

use Mapit\Controllers\ChainWalker;
use Mapit\Detect\Stack;
use Mapit\Graph\Confidence;
use Mapit\Graph\Evidence;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Resolve\UnresolvedReference;
use Mapit\Support\ArtisanCommands;
use Mapit\Support\ProjectFiles;

/**
 * Artisan commands and what running one does (ADR 0038, amendment): command classes and
 * `Artisan::command()` closures, scheduled or not.
 *
 * Nodes: `command` (defined here). Edges: those of `ChainWalker`.
 */
final class CommandExtractor implements Extractor
{
    private const NAME = 'CommandExtractor';

    /** @var list<UnresolvedReference> */
    private array $unreadable = [];

    public function supports(Stack $stack): bool
    {
        return true;
    }

    /** @return list<UnresolvedReference> commands whose name the code does not write out */
    public function unreadable(): array
    {
        return $this->unreadable;
    }

    public function extract(ProjectFiles $files, Graph $graph): void
    {
        $this->unreadable = [];
        $walker = new ChainWalker($files, $graph, self::NAME);
        $queue = [];

        foreach (ArtisanCommands::classes($files) as ['class' => $class, 'name' => $name, 'parent' => $parent, 'file' => $file, 'line' => $line]) {
            $evidence = $walker->evidence($file, $line);
            if ($name === null) {
                $this->unnamed($class, $evidence);

                continue;
            }
            $graph->addNode(new Node("command:{$name}", NodeType::Command, $name, $file, $line, ['class' => $class], Confidence::Certain, [$evidence]));

            // What Laravel calls; a plain Symfony command runs `execute()` instead.
            $entries = $parent === ArtisanCommands::SYMFONY ? ['execute', '__invoke'] : ['handle', '__invoke'];
            foreach ($entries as $method) {
                if ($walker->analyzer->find($class, $method) !== null) {
                    $queue += $walker->emit("command:{$name}", $method, $walker->analyzer->method($class, $method));
                    break;
                }
            }
        }

        foreach (ArtisanCommands::closures($files) as ['name' => $name, 'closure' => $closure, 'file' => $file, 'line' => $line]) {
            $evidence = $walker->evidence($file, $line);
            if ($name === null) {
                $this->unnamed("closure@{$file}:{$line}", $evidence);

                continue;
            }
            $graph->addNode(new Node("command:{$name}", NodeType::Command, $name, $file, $line, ['closure' => true], Confidence::Certain, [$evidence]));
            $queue += $walker->emit("command:{$name}", null, $walker->analyzer->closure($closure, $file));
        }

        $walker->follow($queue);
    }

    /** No node: an id is the artisan name, and Mapit does not make one up. */
    private function unnamed(string $what, Evidence $evidence): void
    {
        $this->unreadable[] = new UnresolvedReference(
            UnresolvedReference::COMMAND, "command:?:{$what}", [$evidence], null, ['by' => 'command', 'value' => $what],
        );
    }
}
