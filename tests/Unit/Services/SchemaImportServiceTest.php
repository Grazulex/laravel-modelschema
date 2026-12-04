<?php

declare(strict_types=1);

use Grazulex\LaravelModelschema\Exceptions\SchemaException;
use Grazulex\LaravelModelschema\Schema\ModelSchema;
use Grazulex\LaravelModelschema\Services\SchemaImportService;
use Grazulex\LaravelModelschema\Services\SchemaService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Yaml\Yaml;

describe('SchemaImportService with a database', function () {
    beforeEach(function () {
        $schema = Schema::connection('testing');

        foreach (['imp_post_imp_tag', 'imp_profiles', 'imp_posts', 'imp_tags', 'imp_authors'] as $table) {
            $schema->dropIfExists($table);
        }

        $schema->create('imp_authors', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->boolean('is_active')->default(true);
            $table->decimal('balance', 10, 2)->default(0);
            $table->text('bio')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $schema->create('imp_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('editor_id')->nullable()->constrained('imp_authors');
            $table->foreignId('imp_author_id')->constrained('imp_authors')->cascadeOnDelete();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->integer('views')->default(0)->index();
            $table->index(['status', 'views'], 'imp_posts_status_views_index');
            $table->timestamps();
        });

        $schema->create('imp_tags', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
        });

        $schema->create('imp_post_imp_tag', function (Blueprint $table) {
            $table->foreignId('imp_post_id')->constrained('imp_posts');
            $table->foreignId('imp_tag_id')->constrained('imp_tags');
            $table->integer('position')->default(0);
            $table->timestamps();
            $table->primary(['imp_post_id', 'imp_tag_id']);
        });

        $schema->create('imp_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imp_author_id')->unique()->constrained('imp_authors');
            $table->string('website')->nullable();
        });

        $this->importer = new SchemaImportService('testing');
    });

    it('lists the tables without the migrations table', function () {
        $tables = $this->importer->getTables();

        expect($tables)->toContain('imp_authors', 'imp_posts', 'imp_tags', 'imp_post_imp_tag', 'imp_profiles');
        expect($tables)->not->toContain('migrations');

        expect($this->importer->getTables(['exclude' => ['imp_tags']]))->not->toContain('imp_tags');
    });

    it('imports the columns of a table as fields', function () {
        $result = $this->importer->importTable('imp_authors');

        expect($result['model'])->toBe('ImpAuthor');
        expect($result['table'])->toBe('imp_authors');
        expect($result['data'])->toHaveKey('core');

        $core = $result['data']['core'];
        expect($core['model'])->toBe('ImpAuthor');
        expect($core['table'])->toBe('imp_authors');
        expect(array_keys($core['fields']))->toBe(['id', 'name', 'email', 'is_active', 'balance', 'bio']);

        expect($core['fields']['id'])->toMatchArray(['type' => 'integer', 'primary' => true, 'auto_increment' => true, 'nullable' => false]);
        expect($core['fields']['name'])->toBe(['type' => 'string', 'nullable' => false]);
        expect($core['fields']['email'])->toMatchArray(['type' => 'string', 'unique' => true]);
        expect($core['fields']['is_active'])->toMatchArray(['type' => 'boolean', 'default' => true]);
        expect($core['fields']['balance'])->toMatchArray(['type' => 'decimal', 'default' => 0]);
        expect($core['fields']['bio'])->toBe(['type' => 'text', 'nullable' => true]);

        expect($core['metadata'])->toBe(['source' => 'database', 'connection' => 'testing', 'driver' => 'sqlite']);
    });

    it('turns timestamp columns into the timestamps and soft_deletes options', function () {
        $authors = $this->importer->importTable('imp_authors')['data']['core'];
        expect($authors['options'])->toMatchArray(['timestamps' => true, 'soft_deletes' => true]);
        expect($authors['fields'])->not->toHaveKeys(['created_at', 'updated_at', 'deleted_at']);

        $tags = $this->importer->importTable('imp_tags')['data']['core'];
        expect($tags['options'])->toMatchArray(['timestamps' => false, 'soft_deletes' => false]);
    });

    it('imports single-column indexes as flags and composite indexes as options', function () {
        $core = $this->importer->importTable('imp_posts')['data']['core'];

        expect($core['fields']['views'])->toMatchArray(['type' => 'integer', 'index' => true, 'default' => 0]);
        expect($core['fields']['status'])->toMatchArray(['type' => 'string', 'default' => 'draft']);
        expect($core['fields']['status'])->not->toHaveKey('index');
        expect($core['options']['indexes'])->toBe([
            ['columns' => ['status', 'views'], 'unique' => false, 'name' => 'imp_posts_status_views_index'],
        ]);
    });

    it('imports foreign keys as belongsTo relationships', function () {
        $relationships = $this->importer->importTable('imp_posts')['data']['core']['relationships'];

        expect($relationships['impAuthor'])->toBe([
            'type' => 'belongsTo',
            'model' => 'App\\Models\\ImpAuthor',
            'foreign_key' => 'imp_author_id',
            'attributes' => ['on_delete' => 'cascade'],
        ]);
        expect($relationships['editor'])->toBe([
            'type' => 'belongsTo',
            'model' => 'App\\Models\\ImpAuthor',
            'foreign_key' => 'editor_id',
        ]);
    });

    it('adds hasMany, hasOne and belongsToMany relationships on the referenced tables', function () {
        $authors = $this->importer->importTable('imp_authors')['data']['core']['relationships'];

        expect($authors['impPosts'])->toBe([
            'type' => 'hasMany',
            'model' => 'App\\Models\\ImpPost',
            'foreign_key' => 'imp_author_id',
        ]);
        expect($authors['impPostsByEditor'])->toMatchArray(['type' => 'hasMany', 'foreign_key' => 'editor_id']);
        expect($authors['impProfile'])->toBe([
            'type' => 'hasOne',
            'model' => 'App\\Models\\ImpProfile',
            'foreign_key' => 'imp_author_id',
        ]);

        $posts = $this->importer->importTable('imp_posts')['data']['core']['relationships'];
        expect($posts['impTags'])->toBe([
            'type' => 'belongsToMany',
            'model' => 'App\\Models\\ImpTag',
            'pivot_table' => 'imp_post_imp_tag',
            'pivot_fields' => ['position'],
            'with_timestamps' => true,
            'attributes' => ['foreign_pivot_key' => 'imp_post_id', 'related_pivot_key' => 'imp_tag_id'],
        ]);

        $tags = $this->importer->importTable('imp_tags')['data']['core']['relationships'];
        expect($tags['impPosts'])->toMatchArray(['type' => 'belongsToMany', 'model' => 'App\\Models\\ImpPost', 'pivot_table' => 'imp_post_imp_tag']);
    });

    it('can skip inverse relationships', function () {
        $core = $this->importer->importTable('imp_authors', ['inverse_relationships' => false])['data']['core'];

        expect($core)->not->toHaveKey('relationships');
    });

    it('applies the model, models, namespace, version and wrap_in_core options', function () {
        $core = $this->importer->importTable('imp_posts', [
            'model' => 'Article',
            'models' => ['imp_authors' => 'Writer'],
            'namespace' => 'Domain\\Blog\\Models',
            'version' => '1.2',
            'wrap_in_core' => false,
        ])['data'];

        expect($core)->not->toHaveKey('core');
        expect($core['model'])->toBe('Article');
        expect($core['version'])->toBe('1.2.0');
        expect($core['options']['namespace'])->toBe('Domain\\Blog\\Models');
        expect($core['relationships']['impAuthor']['model'])->toBe('Domain\\Blog\\Models\\Writer');
    });

    it('records the composite primary key of a pivot table', function () {
        $core = $this->importer->importTable('imp_post_imp_tag')['data']['core'];

        expect($core['options']['primary_key'])->toBe(['imp_post_id', 'imp_tag_id']);
        expect($core['relationships'])->toHaveKeys(['impPost', 'impTag']);
    });

    it('produces YAML that the schema service reads back', function () {
        $yaml = $this->importer->importTableAsYaml('imp_posts');

        expect($yaml)->toStartWith('# Imported from the "imp_posts" table of the "testing" connection');
        expect(Yaml::parse($yaml))->toHaveKey('core');

        $schema = (new SchemaService())->parseAndSeparateSchema($yaml)['core_schema'];

        expect($schema)->toBeInstanceOf(ModelSchema::class);
        expect($schema->name)->toBe('ImpPost');
        expect($schema->table)->toBe('imp_posts');
        expect($schema->fields['title']->type)->toBe('string');
        expect($schema->fields['status']->default)->toBe('draft');
        expect($schema->relationships['impAuthor']->foreignKey)->toBe('imp_author_id');
        expect($schema->relationships['impTags']->pivotTable)->toBe('imp_post_imp_tag');
        expect($schema->hasTimestamps())->toBeTrue();
    });

    it('produces a schema that passes the core validation', function () {
        $yaml = $this->importer->importTableAsYaml('imp_tags');

        expect((new SchemaService())->validateCoreSchema($yaml))->toBe([]);
    });

    it('returns a ModelSchema', function () {
        $schema = $this->importer->importTableAsSchema('imp_authors');

        expect($schema->name)->toBe('ImpAuthor');
        expect($schema->hasSoftDeletes())->toBeTrue();
        expect($schema->fields['email']->unique)->toBeTrue();
        expect($schema->relationships['impPosts']->type)->toBe('hasMany');
    });

    it('imports the whole database and skips pivot tables', function () {
        $results = $this->importer->importDatabase();

        expect($results)->toHaveKeys(['imp_authors', 'imp_posts', 'imp_tags', 'imp_profiles']);
        expect($results)->not->toHaveKey('imp_post_imp_tag');
        expect($results)->not->toHaveKey('migrations');

        expect($this->importer->importDatabase(['include_pivot_tables' => true]))->toHaveKey('imp_post_imp_tag');
    });

    it('imports only the listed tables', function () {
        $results = $this->importer->importDatabase(['tables' => ['imp_tags', 'imp_posts']]);

        expect(array_keys($results))->toBe(['imp_tags', 'imp_posts']);
    });

    it('throws when a table does not exist', function () {
        expect(fn () => $this->importer->importTable('imp_missing'))
            ->toThrow(SchemaException::class, "Table not found: 'imp_missing' on connection 'testing'");

        expect(fn () => $this->importer->importDatabase(['tables' => ['imp_missing']]))
            ->toThrow(SchemaException::class);
    });

    it('writes one file per table and keeps existing files', function () {
        $directory = sys_get_temp_dir().'/modelschema-import-'.uniqid();

        try {
            $report = $this->importer->importDatabaseToDirectory($directory, ['tables' => ['imp_authors', 'imp_tags']]);

            expect($report['written'])->toBe([
                'imp_authors' => $directory.DIRECTORY_SEPARATOR.'imp_author.schema.yml',
                'imp_tags' => $directory.DIRECTORY_SEPARATOR.'imp_tag.schema.yml',
            ]);
            expect($report['skipped'])->toBe([]);
            expect(File::get($report['written']['imp_tags']))->toContain('model: ImpTag');

            File::put($report['written']['imp_tags'], 'edited');

            $second = $this->importer->importDatabaseToDirectory($directory, ['tables' => ['imp_tags']]);
            expect($second['written'])->toBe([]);
            expect($second['skipped'])->toHaveKey('imp_tags');
            expect(File::get($second['skipped']['imp_tags']))->toBe('edited');

            $third = $this->importer->importDatabaseToDirectory($directory, ['tables' => ['imp_tags'], 'overwrite' => true, 'extension' => 'yaml']);
            expect($third['written']['imp_tags'])->toBe($directory.DIRECTORY_SEPARATOR.'imp_tag.yaml');
        } finally {
            File::deleteDirectory($directory);
        }
    });
});

describe('SchemaImportService column mapping', function () {
    beforeEach(function () {
        $this->importer = new SchemaImportService();
    });

    $column = fn (array $overrides): array => array_merge([
        'name' => 'column',
        'type_name' => 'varchar',
        'type' => 'varchar(255)',
        'nullable' => false,
        'default' => null,
        'auto_increment' => false,
        'comment' => null,
        'generation' => null,
    ], $overrides);

    it('maps MySQL column types', function () use ($column) {
        $map = fn (array $overrides): array => $this->importer->mapColumn($column($overrides), 'mysql')['field'];

        expect($map(['type_name' => 'varchar', 'type' => 'varchar(100)']))->toBe(['type' => 'string', 'nullable' => false, 'length' => 100]);
        expect($map(['type_name' => 'char', 'type' => 'char(36)'])['type'])->toBe('uuid');
        expect($map(['type_name' => 'tinyint', 'type' => 'tinyint(1)', 'default' => '1']))->toBe(['type' => 'boolean', 'nullable' => false, 'default' => true]);
        expect($map(['type_name' => 'tinyint', 'type' => 'tinyint(4)'])['type'])->toBe('tinyInteger');
        expect($map(['type_name' => 'bigint', 'type' => 'bigint unsigned'])['type'])->toBe('unsignedBigInteger');
        expect($map(['type_name' => 'bigint', 'type' => 'bigint'])['type'])->toBe('bigInteger');
        expect($map(['type_name' => 'decimal', 'type' => 'decimal(8,2)', 'default' => '0.50']))
            ->toBe(['type' => 'decimal', 'nullable' => false, 'precision' => 8, 'scale' => 2, 'default' => 0.5]);
        expect($map(['type_name' => 'longtext', 'type' => 'longtext'])['type'])->toBe('longText');
        expect($map(['type_name' => 'json', 'type' => 'json', 'nullable' => true]))->toBe(['type' => 'json', 'nullable' => true]);
        expect($map(['type_name' => 'timestamp', 'type' => 'timestamp'])['type'])->toBe('timestamp');
        expect($map(['type_name' => 'datetime', 'type' => 'datetime'])['type'])->toBe('datetime');
        expect($map(['type_name' => 'blob', 'type' => 'blob'])['type'])->toBe('binary');
        expect($map(['type_name' => 'point', 'type' => 'point'])['type'])->toBe('point');
    });

    it('reads enum and set values and unquoted MySQL defaults', function () use ($column) {
        $result = $this->importer->mapColumn($column([
            'name' => 'status',
            'type_name' => 'enum',
            'type' => "enum('draft','it''s live','a,b')",
            'default' => 'draft',
            'comment' => 'Publication status',
        ]), 'mysql');

        expect($result['field'])->toBe([
            'type' => 'enum',
            'nullable' => false,
            'values' => ['draft', "it's live", 'a,b'],
            'default' => 'draft',
            'comment' => 'Publication status',
        ]);
        expect($result['warnings'])->toBe([]);

        $set = $this->importer->mapColumn($column(['type_name' => 'set', 'type' => "set('a','b')"]), 'mysql')['field'];
        expect($set['values'])->toBe(['a', 'b']);
    });

    it('reads PostgreSQL types and quoted defaults', function () use ($column) {
        $map = fn (array $overrides): array => $this->importer->mapColumn($column($overrides), 'pgsql');

        $status = $map(['type_name' => 'varchar', 'type' => 'character varying(50)', 'default' => "'draft'::character varying"]);
        expect($status['field'])->toBe(['type' => 'string', 'nullable' => false, 'length' => 50, 'default' => 'draft']);

        $id = $map(['type_name' => 'int8', 'type' => 'bigint', 'auto_increment' => true, 'default' => "nextval('posts_id_seq'::regclass)"]);
        expect($id['field'])->toBe(['type' => 'bigInteger', 'auto_increment' => true, 'nullable' => false]);
        expect($id['warnings'])->toBe([]);

        expect($map(['type_name' => 'bool', 'type' => 'boolean', 'default' => 'false'])['field']['default'])->toBeFalse();
        expect($map(['type_name' => 'uuid', 'type' => 'uuid'])['field']['type'])->toBe('uuid');
        expect($map(['type_name' => 'jsonb', 'type' => 'jsonb'])['field']['type'])->toBe('json');
        expect($map(['type_name' => 'timestamptz', 'type' => 'timestamp(0) with time zone'])['field']['type'])->toBe('timestamp');
        expect($map(['type_name' => 'float8', 'type' => 'double precision'])['field']['type'])->toBe('double');
        expect($map(['type_name' => 'int4', 'type' => 'integer', 'default' => '(-1)'])['field']['default'])->toBe(-1);
    });

    it('reports default expressions it cannot import', function () use ($column) {
        $result = $this->importer->mapColumn($column([
            'name' => 'published_at',
            'type_name' => 'timestamp',
            'type' => 'timestamp',
            'default' => 'CURRENT_TIMESTAMP',
        ]), 'mysql');

        expect($result['field'])->not->toHaveKey('default');
        expect($result['warnings'])->toBe(["Column 'published_at': default expression 'CURRENT_TIMESTAMP' was not imported"]);
    });

    it('imports unknown types as strings with a warning', function () use ($column) {
        $result = $this->importer->mapColumn($column(['name' => 'ip', 'type_name' => 'inet', 'type' => 'inet']), 'pgsql');

        expect($result['field']['type'])->toBe('string');
        expect($result['warnings'])->toBe(["Column 'ip': unsupported type 'inet', imported as string"]);
    });

    it('reads SQL Server style defaults wrapped in parentheses', function () use ($column) {
        $map = fn (array $overrides): array => $this->importer->mapColumn($column($overrides), 'sqlsrv')['field'];

        expect($map(['type_name' => 'int', 'type' => 'int', 'default' => '((0))'])['default'])->toBe(0);
        expect($map(['type_name' => 'nvarchar', 'type' => 'nvarchar(20)', 'default' => "(N'new')"])['default'])->toBe('new');
        expect($map(['type_name' => 'bit', 'type' => 'bit', 'default' => '((1))']))->toBe(['type' => 'boolean', 'nullable' => false, 'default' => true]);
        expect($map(['type_name' => 'uniqueidentifier', 'type' => 'uniqueidentifier'])['type'])->toBe('uuid');
    });
});
