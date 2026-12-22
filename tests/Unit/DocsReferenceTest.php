<?php

use Mapit\Graph\EdgeType;
use Mapit\Graph\NodeType;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->out = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mapit-docs-'.uniqid();
    $script = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'docs-reference.php';
    (new Process([PHP_BINARY, $script, $this->out]))->mustRun();
});

afterEach(function () {
    array_map(unlink(...), glob($this->out.DIRECTORY_SEPARATOR.'*.json'));
    rmdir($this->out);
});

function referenceJson(string $directory, string $file): array
{
    return json_decode(file_get_contents($directory.DIRECTORY_SEPARATOR.$file.'.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('lists every node and edge type', function () {
    expect(array_column(referenceJson($this->out, 'node-types'), 'type'))
        ->toBe(array_column(NodeType::cases(), 'value'))
        ->and(array_column(referenceJson($this->out, 'edge-types'), 'type'))
        ->toBe(array_column(EdgeType::cases(), 'value'));
});

it('describes the scan command from its signature', function () {
    $command = referenceJson($this->out, 'cli')[0];

    expect($command['name'])->toBe('mapit:scan')
        ->and(array_column($command['options'], 'name'))->toBe(['json', 'output', 'open', 'host', 'scheme', 'no-static-fallback'])
        ->and(array_column($command['options'], 'takes_value'))->toBe([false, true, false, true, true, false]);
});

it('describes the doctor command from its signature', function () {
    $command = referenceJson($this->out, 'cli')[1];

    expect($command['name'])->toBe('mapit:doctor')
        ->and(array_column($command['options'], 'name'))->toBe(['json', 'severity'])
        ->and(array_column($command['options'], 'default'))->toBe([null, 'low']);
});

it('describes the impact command from its signature', function () {
    $command = referenceJson($this->out, 'cli')[2];

    expect($command['name'])->toBe('mapit:impact')
        ->and(array_column($command['arguments'], 'name'))->toBe(['target'])
        ->and(array_column($command['options'], 'name'))->toBe(['json', 'certain']);
});

it('matches the committed files', function () {
    $committed = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'docs'.DIRECTORY_SEPARATOR.'reference';
    $read = fn (string $path) => str_replace("\r\n", "\n", file_get_contents($path));
    $fresh = glob($this->out.DIRECTORY_SEPARATOR.'*.json');

    expect($fresh)->toHaveCount(5);

    foreach ($fresh as $path) {
        expect($read($committed.DIRECTORY_SEPARATOR.basename($path)))
            ->toBe($read($path), basename($path).' is stale: run composer docs:reference');
    }
});
