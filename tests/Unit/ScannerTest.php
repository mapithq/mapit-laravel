<?php

use Mapit\Output\JsonWriter;
use Mapit\Scanner;

const SCANNER_SHOP = __DIR__.'/../Fixtures/apps/shop';

it('describes the scan without leaking absolute paths', function () {
    $result = Scanner::staticOnly()->scan(SCANNER_SHOP);

    expect($result->metadata['app_name'])->toBe('shop')
        ->and($result->metadata['extractors'])->toBe(['BladeExtractor', 'CommandExtractor', 'ControllerExtractor', 'EventExtractor', 'FormRequestExtractor', 'JobExtractor', 'MigrationExtractor', 'ModelExtractor', 'NotificationExtractor', 'PolicyExtractor', 'RouteExtractor', 'ScheduleExtractor'])
        ->and($result->metadata['stats']['files_scanned'])->toBeGreaterThan(20)
        ->and((new JsonWriter)->encode($result->graph, $result->metadata))->not->toContain(realpath(SCANNER_SHOP));
});

it('is deterministic apart from the time fields', function () {
    $encode = function (): string {
        $result = Scanner::staticOnly()->scan(SCANNER_SHOP);
        $metadata = $result->metadata;
        unset($metadata['scanned_at'], $metadata['stats']['duration_ms']);

        return (new JsonWriter)->encode($result->graph, $metadata);
    };

    expect($encode())->toBe($encode());
});
