<?php

use Mapit\Graph\Confidence;
use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Evidence;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Tests\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

uses(TestCase::class)->in(__DIR__);

function ev(string $file = 'app/A.php', int $line = 1, string $extractor = 'ModelExtractor', string $snippet = 'x'): Evidence
{
    return new Evidence($file, $line, $extractor, $snippet);
}

function makeNode(
    string $id,
    NodeType $type,
    ?string $file = 'app/A.php',
    ?int $line = 1,
    string $label = 'A',
    array $meta = [],
    Confidence $confidence = Confidence::Certain,
    ?array $evidence = null,
): Node {
    return new Node($id, $type, $label, $file, $line, $meta, $confidence, $evidence ?? [ev()]);
}

function makeEdge(
    string $from,
    string $to,
    EdgeType $type,
    array $meta = [],
    Confidence $confidence = Confidence::Certain,
    ?array $evidence = null,
): Edge {
    return new Edge($from, $to, $type, $confidence, $evidence ?? [ev()], $meta);
}

/**
 * Runs the viewer on a graph in Node, with a node selected, and returns what its panels say.
 *
 * @param  array<string, mixed>  $graph
 * @return array{detail: string, tree: string, unresolved: string, detailTags: list<string>, unresolvedTags: list<string>}
 */
function viewerText(array $graph, string $selected = ''): array
{
    $viewer = __DIR__.'/../resources/viewer/';
    $process = new Process([(new ExecutableFinder)->find('node')]);
    $hash = $selected === '' ? '' : '#node='.rawurlencode($selected);
    $process->setInput(file_get_contents(__DIR__.'/Support/viewer-dom.js')
        .'const page = viewerPage('.json_encode($graph, JSON_THROW_ON_ERROR).', '.json_encode($hash, JSON_THROW_ON_ERROR).");\n"
        .file_get_contents($viewer.'layout.js').file_get_contents($viewer.'viewer.js')
        ."\nprocess.stdout.write(JSON.stringify({ detail: page('detail').textContent, tree: page('tree').textContent, detailTags: page('detail').tags(), unresolved: page('unresolved').querySelector('ul').textContent, unresolvedTags: page('unresolved').querySelector('ul').tags() }));");
    $process->mustRun();

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}
