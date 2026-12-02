<?php

declare(strict_types=1);

use Grazulex\LaravelModelschema\Services\SchemaService;
use Grazulex\LaravelModelschema\Support\YamlLineLocator;

describe('YamlLineLocator on long lines', function () {
    it('indexes a document with very long lines in linear time', function () {
        // A long run of spaces followed by a colon that is not a key separator
        $longLine = 'a'.str_repeat(' ', 300000).'http://example.com';
        $yaml = "core:\n  model: Post\n  fields:\n    title:\n      type: string\n      comment: \"first line\n        {$longLine}\"\n";

        $start = microtime(true);
        $locator = new YamlLineLocator($yaml);
        $elapsed = microtime(true) - $start;

        expect($elapsed)->toBeLessThan(2.0);
        expect($locator->getLine('core.fields.title.comment'))->toBe(6);
    });

    it('validates such a document with line numbers in linear time', function () {
        $longLine = 'a'.str_repeat(' ', 300000).'b:c';
        $yaml = "core:\n  model: Post\n  fields:\n    title:\n      type: unknown_type\n      comment: \"first line\n        {$longLine}\"\n";

        $start = microtime(true);
        $errors = app(SchemaService::class)->validateYamlWithLineNumbers($yaml);
        $elapsed = microtime(true) - $start;

        expect($elapsed)->toBeLessThan(5.0);
        expect($errors[0]['line'])->toBe(5);
    });

    it('keeps the same keys for plain keys with colons, spaces and hashes', function () {
        $yaml = implode("\n", [
            'a:b: 1',
            'url:http://x: 2',
            'spaced key   : 3',
            'with#hash: 4',
            'last:',
            '  nested key : 5',
        ]);

        $locator = new YamlLineLocator($yaml);

        expect($locator->getLine('a:b', false))->toBe(1);
        expect($locator->getLine('url:http://x', false))->toBe(2);
        expect($locator->getLine('spaced key', false))->toBe(3);
        expect($locator->getLine('with#hash', false))->toBeNull();
        expect($locator->getLine(['last', 'nested key'], false))->toBe(6);
    });
});
