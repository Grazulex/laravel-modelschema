<?php

declare(strict_types=1);

use Grazulex\LaravelModelschema\Schema\Field;
use Grazulex\LaravelModelschema\Schema\ModelSchema;
use Grazulex\LaravelModelschema\Services\AutoValidationService;
use Grazulex\LaravelModelschema\Services\Generation\GenerationService;
use Grazulex\LaravelModelschema\Services\SchemaService;
use Grazulex\LaravelModelschema\Support\FieldTypePluginManager;
use Illuminate\Support\Facades\Validator;

function constraintsSchemaYaml(): string
{
    return <<<'YAML'
model: Post
table: posts
fields:
  title:
    type: string
    length: 120
  contact:
    type: email
    length: 80
    nullable: true
  slug:
    type: string
    unique: true
  status:
    type: string
    rules: ['in:draft,published,archived']
  role:
    type: enum
    values: [user, editor]
  level:
    type: enum
    attributes:
      values: [bronze, silver]
YAML;
}

function constraintsValidInput(): array
{
    return [
        'title' => 'Hello',
        'contact' => 'jane@example.com',
        'slug' => 'hello',
        'status' => 'draft',
        'role' => 'user',
        'level' => 'silver',
    ];
}

describe('Field values of enum and set fields', function () {
    it('keeps the values declared at the field level', function () {
        $field = Field::fromArray('role', ['type' => 'enum', 'values' => ['user', 'editor']]);

        expect($field->attributes['values'])->toBe(['user', 'editor']);
        expect($field->getAllowedValues())->toBe(['user', 'editor']);
    });

    it('keeps the values declared under attributes first', function () {
        $field = Field::fromArray('role', [
            'type' => 'enum',
            'values' => ['ignored'],
            'attributes' => ['values' => ['user', 'editor']],
        ]);

        expect($field->getAllowedValues())->toBe(['user', 'editor']);
    });

    it('keeps the values of set fields', function () {
        $field = Field::fromArray('tags', ['type' => 'set', 'values' => ['a', 'b']]);

        expect($field->getAllowedValues())->toBe(['a', 'b']);
    });

    it('does not move a "values" key of other field types', function () {
        $field = Field::fromArray('title', ['type' => 'string', 'values' => ['a']]);

        expect($field->attributes)->toBe([]);
    });
});

describe('Field::inRule()', function () {
    it('builds a plain rule for simple values', function () {
        expect(Field::inRule(['user', 'editor', 3]))->toBe('in:user,editor,3');
        expect(Field::inRule([]))->toBe('in:');
    });

    it('quotes values containing a comma or a double quote', function () {
        $rule = Field::inRule(['a,b', 'say "hi"']);

        expect($rule)->toBe('in:"a,b","say ""hi"""');
        expect(Validator::make(['v' => 'a,b'], ['v' => [$rule]])->passes())->toBeTrue();
        expect(Validator::make(['v' => 'say "hi"'], ['v' => [$rule]])->passes())->toBeTrue();
        expect(Validator::make(['v' => 'a'], ['v' => [$rule]])->passes())->toBeFalse();
        expect(Validator::make(['v' => 'b'], ['v' => [$rule]])->passes())->toBeFalse();
    });
});

describe('Core validation rules (Field::getValidationRules)', function () {
    it('restricts enum fields to their values', function () {
        $rules = ModelSchema::fromYaml(constraintsSchemaYaml(), 'Post')->getValidationRules();

        expect($rules['role'])->toContain('in:user,editor');
        expect($rules['level'])->toContain('in:bronze,silver');
        expect($rules['contact'])->toContain('max:80');
    });

    it('rejects values outside the enum', function (string $field, string $value) {
        $rules = ModelSchema::fromYaml(constraintsSchemaYaml(), 'Post')->getValidationRules();
        $input = array_merge(constraintsValidInput(), [$field => $value]);

        $validator = Validator::make($input, collect($rules)->except('slug')->all());

        expect($validator->fails())->toBeTrue();
        expect($validator->errors()->has($field))->toBeTrue();
    })->with([
        ['role', 'admin'],
        ['level', 'platinum'],
        ['contact', str_repeat('a', 80).'@example.com'],
    ]);

    it('accepts the declared values', function () {
        $rules = ModelSchema::fromYaml(constraintsSchemaYaml(), 'Post')->getValidationRules();

        expect(Validator::make(constraintsValidInput(), collect($rules)->except('slug')->all())->passes())->toBeTrue();
    });

    it('keeps enum rules in the generated request and model fragments', function () {
        $schema = ModelSchema::fromYaml(constraintsSchemaYaml(), 'Post');
        $generation = new GenerationService();

        $requests = json_decode($generation->generateRequests($schema)['json'], true);
        $model = json_decode($generation->generateModel($schema)['json'], true);

        expect($requests['requests']['store_request']['validation_rules']['role'])->toContain('in:user,editor');
        expect($requests['requests']['update_request']['validation_rules']['role'])->toBe(['sometimes', 'in:user,editor']);
        expect($model['model']['validation_rules']['level'])->toContain('in:bronze,silver');
    });

    it('keeps enum rules in the generation data', function () {
        $data = app(SchemaService::class)->extractCoreContentForGeneration(constraintsSchemaYaml());

        expect($data['validation_rules']['role'])->toContain('in:user,editor');
    });

    it('leaves enum fields without values unrestricted as before', function () {
        $field = Field::fromArray('kind', ['type' => 'enum']);

        expect($field->getValidationRules())->toBe(['required']);
    });
});

describe('Automatic validation rules (AutoValidationService)', function () {
    it('keeps the constraints declared on the fields', function () {
        $rules = app(SchemaService::class)->generateValidationRulesFromYaml(constraintsSchemaYaml(), 'Post');

        expect($rules['title'])->toBe(['required', 'string', 'max:120']);
        expect($rules['contact'])->toBe(['nullable', 'email', 'max:80']);
        expect($rules['slug'])->toBe(['required', 'string', 'unique:posts,slug']);
        expect($rules['status'])->toBe(['required', 'string', 'in:draft,published,archived']);
        expect($rules['role'])->toBe(['required', 'string', 'in:user,editor']);
        expect($rules['level'])->toBe(['required', 'string', 'in:bronze,silver']);
    });

    it('rejects values the schema does not allow', function (string $field, string $value) {
        $rules = app(SchemaService::class)->generateValidationRulesFromYaml(constraintsSchemaYaml(), 'Post');
        $input = array_merge(constraintsValidInput(), [$field => $value]);

        $validator = Validator::make($input, collect($rules)->except('slug')->all());

        expect($validator->fails())->toBeTrue();
        expect($validator->errors()->has($field))->toBeTrue();
    })->with([
        ['status', 'deleted'],
        ['role', 'admin'],
        ['level', 'platinum'],
        ['title', str_repeat('A', 121)],
    ]);

    it('accepts valid input', function () {
        $rules = app(SchemaService::class)->generateValidationRulesFromYaml(constraintsSchemaYaml(), 'Post');

        expect(Validator::make(constraintsValidInput(), collect($rules)->except('slug')->all())->passes())->toBeTrue();
    });

    it('keeps the declared rules in the complete validation configuration', function () {
        $service = app(SchemaService::class);
        $config = $service->generateValidationConfig($service->parseYamlContent(constraintsSchemaYaml(), 'Post'));

        expect($config['rules']['status'])->toContain('in:draft,published,archived');
    });

    it('splits declared rules written as a pipe-separated string', function () {
        $field = Field::fromArray('code', ['type' => 'string', 'validation' => ['alpha_dash|max:10']]);

        $rules = (new AutoValidationService(new FieldTypePluginManager()))->generateFieldValidationRules($field);

        expect($rules)->toBe(['required', 'string', 'alpha_dash', 'max:10']);
    });

    it('keeps the table placeholder when the table is unknown', function () {
        $field = Field::fromArray('slug', ['type' => 'string', 'unique' => true]);

        $rules = (new AutoValidationService(new FieldTypePluginManager()))->generateFieldValidationRules($field);

        expect($rules)->toBe(['required', 'string', 'unique:{{table}},slug']);
    });

    it('resolves the table placeholder of attribute-based unique rules', function () {
        $schema = ModelSchema::fromArray('User', [
            'table' => 'users',
            'fields' => ['email' => ['type' => 'email', 'attributes' => ['unique' => true]]],
        ]);

        $rules = (new AutoValidationService(new FieldTypePluginManager()))->generateValidationRules($schema);

        expect($rules['email'])->toBe(['required', 'email', 'unique:users,email']);
    });
});
