<?php

namespace Mapit\Extractors;

use Mapit\Blade\BladeSource;
use Mapit\Blade\ViewScanner;
use Mapit\Controllers\ChainWalker;
use Mapit\Detect\Stack;
use Mapit\Graph\Graph;
use Mapit\Livewire\ComponentActions;
use Mapit\Livewire\ComponentRegistry;
use Mapit\Livewire\ComponentViews;
use Mapit\Support\ProjectFiles;

/**
 * The component methods that views call with `wire:click` and `wire:submit`, followed like controller actions.
 * `BladeExtractor` draws the `triggers` edges; this defines where they lead.
 *
 * Nodes: `controller_action`, and what its body reaches.
 */
final class LivewireExtractor implements Extractor
{
    private const NAME = 'LivewireExtractor';

    private ?int $major = null;

    public function supports(Stack $stack): bool
    {
        $this->major = $stack->livewireMajor;

        return $stack->hasLivewire;
    }

    public function extract(ProjectFiles $files, Graph $graph): void
    {
        $walker = new ChainWalker($files, $graph, self::NAME);
        $actions = new ComponentActions($walker);
        $components = new ComponentViews($files, $walker->locator, new ComponentRegistry($files, $walker->locator, $this->major));

        $views = $files->viewNames();
        $done = [];
        foreach (array_keys($components->all()) as $view) {
            $file = $views[$view] ?? null;
            if ($file === null || ProjectFiles::isPlainView($file)) {
                continue;
            }
            foreach ((new ViewScanner(new BladeSource($files->read($file))))->elements as $element) {
                $call = $element->kind === 'livewire' ? $element->meta['livewire'] : null;
                if ($call === null || ($call['computed'] ?? false) || ComponentViews::isMagic($call['action'])) {
                    continue;
                }
                foreach ($components->targets($view, $call['action'])['classes'] as $class) {
                    $key = strtolower("{$class}@{$call['action']}");
                    if (! isset($done[$key])) {
                        $done[$key] = true;
                        $actions->method($class, $call['action']);
                    }
                }
            }
        }
        $actions->follow();
    }
}
