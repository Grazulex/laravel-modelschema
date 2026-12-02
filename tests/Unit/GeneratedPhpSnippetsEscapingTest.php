<?php

declare(strict_types=1);

use Grazulex\LaravelModelschema\Examples\JsonSchemaFieldTypePlugin;
use Grazulex\LaravelModelschema\Examples\UrlFieldTypePlugin;
use Grazulex\LaravelModelschema\Schema\Field;
use Grazulex\LaravelModelschema\Schema\ModelSchema;
use Grazulex\LaravelModelschema\Schema\Relationship;
use Grazulex\LaravelModelschema\Services\AutoValidationService;
use Grazulex\LaravelModelschema\Services\Generation\Generators\MigrationGenerator;
use Grazulex\LaravelModelschema\Services\Generation\Generators\ModelGenerator;
use Grazulex\LaravelModelschema\Support\FieldTypePluginManager;
use Grazulex\LaravelModelschema\Support\FieldTypeRegistry;
use Grazulex\LaravelModelschema\Support\PhpLiteral;

/** Names of the functions called in a PHP snippet (outside string literals) */
function snippetCalledFunctions(string $code): array
{
    $tokens = token_get_all('<?php '.$code.';');
    $calls = [];

    foreach ($tokens as $index => $token) {
        if (! is_array($token) || $token[0] !== T_STRING) {
            continue;
        }

        $next = $tokens[$index + 1] ?? null;
        $previous = $tokens[$index - 1] ?? null;

        if ($next === '(' && ! (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON], true))) {
            $calls[] = mb_strtolower($token[1]);
        }
    }

    return $calls;
}

const SNIPPET_PAYLOAD = "x'); system('id'); //";

describe('PhpLiteral', function () {
    it('exports values as PHP literals', function () {
        expect(PhpLiteral::export("it's"))->toBe("'it\\'s'");
        expect(PhpLiteral::export(null))->toBe('null');
        expect(PhpLiteral::export(false))->toBe('false');
        expect(PhpLiteral::export(12))->toBe('12');
        expect(PhpLiteral::export(1.5))->toBe('1.5');
        expect(PhpLiteral::export(['a', 'b']))->toBe("['a', 'b']");
        expect(PhpLiteral::export(['k' => 'v']))->toBe("['k' => 'v']");
    });

    it('checks identifiers and class names', function () {
        expect(PhpLiteral::isIdentifier('author'))->toBeTrue();
        expect(PhpLiteral::isIdentifier('author()'))->toBeFalse();
        expect(PhpLiteral::isClassName('\\App\\Models\\User'))->toBeTrue();
        expect(PhpLiteral::isClassName('User'))->toBeTrue();
        expect(PhpLiteral::isClassName('User::class); system(1); //'))->toBeFalse();
        expect(fn () => PhpLiteral::className('A B'))->toThrow(InvalidArgumentException::class);
    });
});

describe('Relationship::getModelDefinition()', function () {
    it('escapes keys, pivot table and pivot fields', function () {
        $relationship = Relationship::fromArray('author', [
            'type' => 'belongsTo',
            'model' => 'User',
            'foreign_key' => SNIPPET_PAYLOAD,
            'local_key' => SNIPPET_PAYLOAD,
        ]);

        $code = $relationship->getModelDefinition();

        expect(snippetCalledFunctions($code))->not->toContain('system');
        expect($code)->toBe("return \$this->belongsTo(\\App\\Models\\User::class, 'x\\'); system(\\'id\\'); //', 'x\\'); system(\\'id\\'); //');");

        $pivot = Relationship::fromArray('tags', [
            'type' => 'belongsToMany',
            'model' => 'Tag',
            'pivot_table' => SNIPPET_PAYLOAD,
            'pivot_fields' => ['note', SNIPPET_PAYLOAD],
        ]);

        expect(snippetCalledFunctions($pivot->getModelDefinition()))->not->toContain('system');
    });

    it('keeps the output of regular relationships', function () {
        $relationship = Relationship::fromArray('tags', [
            'type' => 'belongsToMany',
            'model' => 'App\\Models\\Tag',
            'pivot_table' => 'post_tag',
            'pivot_fields' => ['order', 'note'],
            'with_timestamps' => true,
        ]);

        expect($relationship->getModelDefinition())
            ->toBe("return \$this->belongsToMany(\\App\\Models\\Tag::class, 'post_tag')->withTimestamps()->withPivot('order', 'note');");
    });

    it('rejects a model that is not a class name', function () {
        $relationship = Relationship::fromArray('author', [
            'type' => 'hasMany',
            'model' => 'User::class); system(1); //',
        ]);

        expect(fn () => $relationship->getModelDefinition())->toThrow(InvalidArgumentException::class);
    });
});

describe('Migration calls of field types', function () {
    it('escapes the field name', function () {
        $call = FieldTypeRegistry::get('string')->getMigrationCall(SNIPPET_PAYLOAD, []);

        expect(snippetCalledFunctions($call))->not->toContain('system');
        expect(FieldTypeRegistry::get('string')->getMigrationCall('title', ['length' => 100]))->toBe("\$table->string('title', 100)");
    });

    it('exports array parameters', function () {
        expect(FieldTypeRegistry::get('enum')->getMigrationCall('status', ['values' => ['a', 'b']]))
            ->toBe("\$table->enum('status', ['a', 'b'])");
    });

    it('escapes the example plugins', function () {
        $url = (new UrlFieldTypePlugin())->getMigrationCall(SNIPPET_PAYLOAD, ['default' => SNIPPET_PAYLOAD]);
        $json = (new JsonSchemaFieldTypePlugin())->getMigrationCall(SNIPPET_PAYLOAD, [
            'default' => SNIPPET_PAYLOAD,
            'schema' => ['title' => SNIPPET_PAYLOAD],
        ]);

        expect(snippetCalledFunctions($url))->not->toContain('system');
        expect(snippetCalledFunctions($json))->not->toContain('system');
    });
});

describe('Validation rules in string format', function () {
    it('escapes field names and rules', function () {
        $schema = ModelSchema::fromArray('Post', [
            'fields' => [
                SNIPPET_PAYLOAD => ['type' => 'string', 'rules' => [SNIPPET_PAYLOAD]],
                'title' => ['type' => 'string'],
            ],
        ]);

        $code = (new AutoValidationService(new FieldTypePluginManager()))->generateValidationRulesForRequest($schema, 'string');

        expect(snippetCalledFunctions($code))->not->toContain('system');
        $rules = eval('return '.$code.';');
        expect($rules)->toHaveKey(SNIPPET_PAYLOAD);
        expect($rules[SNIPPET_PAYLOAD])->toBe('required|string|'.SNIPPET_PAYLOAD);
        expect($rules['title'])->toBe('required|string');
    });
});

describe('Code helpers of the generators', function () {
    it('escapes the migration field definitions', function () {
        $field = Field::fromArray(SNIPPET_PAYLOAD, [
            'type' => 'string',
            'default' => SNIPPET_PAYLOAD,
            'comment' => SNIPPET_PAYLOAD,
            'index' => true,
        ]);
        $generator = new MigrationGenerator();

        $definition = (fn () => $this->generateFieldDefinition($field))->call($generator);
        expect(snippetCalledFunctions($definition))->not->toContain('system');

        $schema = ModelSchema::fromArray('Post', [
            'fields' => [SNIPPET_PAYLOAD => ['type' => 'string', 'index' => true]],
            'relationships' => ['author' => ['type' => 'belongsTo', 'model' => 'User', 'foreign_key' => SNIPPET_PAYLOAD]],
        ]);

        $indexes = (fn () => $this->formatMigrationIndexes($schema))->call($generator);
        $foreignKeys = (fn () => $this->formatMigrationForeignKeys($schema))->call($generator);

        expect(snippetCalledFunctions($indexes))->not->toContain('system');
        expect(snippetCalledFunctions($foreignKeys))->not->toContain('system');
    });

    it('escapes the shared generator helpers', function () {
        $schema = ModelSchema::fromArray('Post', [
            'fields' => [SNIPPET_PAYLOAD => ['type' => 'boolean']],
            'relationships' => ['author' => ['type' => 'belongsTo', 'model' => 'User', 'foreign_key' => SNIPPET_PAYLOAD]],
        ]);
        $generator = new ModelGenerator();

        $fillable = (fn () => $this->formatFieldsList(array_keys($schema->getFillableFields())))->call($generator);
        $casts = (fn () => $this->formatCasts($schema->getCastableFields()))->call($generator);
        $relations = (fn () => $this->formatRelationships($schema))->call($generator);

        expect(snippetCalledFunctions($fillable))->not->toContain('system');
        expect(snippetCalledFunctions($casts))->not->toContain('system');
        expect(snippetCalledFunctions('class X { '.$relations.' }'))->not->toContain('system');
    });

    it('rejects relationship names that are not identifiers', function () {
        $schema = ModelSchema::fromArray('Post', [
            'fields' => ['title' => ['type' => 'string']],
            'relationships' => ['author() {} function x' => ['type' => 'belongsTo', 'model' => 'User']],
        ]);

        expect(fn () => (fn () => $this->formatRelationships($schema))->call(new ModelGenerator()))
            ->toThrow(InvalidArgumentException::class);
    });
});
