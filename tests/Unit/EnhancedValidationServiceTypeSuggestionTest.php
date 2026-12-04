<?php

declare(strict_types=1);

use Grazulex\LaravelModelschema\Services\Validation\EnhancedValidationService;

describe('EnhancedValidationService field type suggestions', function () {
    beforeEach(function () {
        $this->service = new EnhancedValidationService();

        $this->unknownTypeError = function (string $type): string {
            $result = $this->service->validateCustomFieldTypes([
                (object) [
                    'name' => 'Post',
                    'fields' => [
                        (object) ['name' => 'title', 'type' => $type],
                    ],
                ],
            ]);

            $matches = array_values(array_filter(
                $result['errors'],
                fn (string $error): bool => str_starts_with($error, "Unknown custom field type '{$type}'")
            ));

            expect($matches)->toHaveCount(1);

            return $matches[0];
        };
    });

    it('suggests the closest built-in type for a typo', function () {
        $error = ($this->unknownTypeError)('strng');

        expect($error)
            ->toStartWith("Unknown custom field type 'strng' in field 'title' of schema 'Post'. Available custom types: enum, ")
            ->toEndWith(". Did you mean 'string'?");
    });

    it('suggests the closest custom type for a typo', function () {
        expect(($this->unknownTypeError)('enumm'))->toEndWith(". Did you mean 'enum'?");
        expect(($this->unknownTypeError)('pointt'))->toEndWith(". Did you mean 'point'?");
    });

    it('matches types case-insensitively and keeps the canonical spelling', function () {
        expect(($this->unknownTypeError)('biginteger'))->toEndWith(". Did you mean 'bigInteger'?");
        expect(($this->unknownTypeError)('String'))->toEndWith(". Did you mean 'string'?");
    });

    it('prefers the candidate with the smallest distance', function () {
        expect(($this->unknownTypeError)('datetme'))->toEndWith(". Did you mean 'datetime'?");
    });

    it('does not suggest anything when no type is close enough', function () {
        $error = ($this->unknownTypeError)('nonexistent_type');

        expect($error)
            ->not->toContain('Did you mean')
            ->toEndWith('boundary, region');
    });

    it('does not suggest anything for very short unrelated types', function () {
        expect(($this->unknownTypeError)('xyz'))->not->toContain('Did you mean');
    });

    it('skips suggestions for overly long types', function () {
        $type = str_repeat('a', 200);

        expect(($this->unknownTypeError)($type))->not->toContain('Did you mean');
    });
});
