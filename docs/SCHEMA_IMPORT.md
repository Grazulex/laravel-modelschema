# Importing Schemas from an Existing Database

`SchemaImportService` reads the tables of an existing database and produces the matching YAML schemas. Use it to adopt the package on a project that already has a database, or to bootstrap schemas from a legacy one.

Like the rest of the package, it is a PHP API with no Artisan command: call it from your own command, a tinker session or a parent application.

## Quick Start

```php
use Grazulex\LaravelModelschema\Services\SchemaImportService;

$importer = new SchemaImportService();          // default connection
// $importer = new SchemaImportService('mysql'); // or a named connection

// One table
$yaml = $importer->importTableAsYaml('posts');
$schema = $importer->importTableAsSchema('posts');   // ModelSchema instance

// Every table, one file per table
$report = $importer->importDatabaseToDirectory(resource_path('schemas'));
// ['written' => ['posts' => '.../post.schema.yml', ...], 'skipped' => [...], 'warnings' => [...]]
```

The service reads the database through Laravel's schema builder (`Schema::getColumns()`, `getIndexes()`, `getForeignKeys()`), so it works with every driver Laravel supports: MySQL, MariaDB, PostgreSQL, SQLite and SQL Server. It only reads; it never changes the database.

## Example

For these tables:

```php
Schema::create('posts', function (Blueprint $table) {
    $table->id();
    $table->foreignId('user_id')->constrained()->cascadeOnDelete();
    $table->string('title', 150);
    $table->enum('status', ['draft', 'published'])->default('draft');
    $table->unsignedInteger('views')->default(0)->index();
    $table->timestamps();
    $table->softDeletes();
});

Schema::create('post_tag', function (Blueprint $table) {
    $table->foreignId('post_id')->constrained();
    $table->foreignId('tag_id')->constrained();
    $table->timestamps();
});
```

`importTableAsYaml('posts')` on MySQL gives:

```yaml
# Imported from the "posts" table of the "mysql" connection
core:
  model: Post
  table: posts
  fields:
    id:
      type: unsignedBigInteger
      primary: true
      auto_increment: true
      nullable: false
    user_id:
      type: unsignedBigInteger
      nullable: false
      index: true # index created by MySQL for the foreign key
    title:
      type: string
      nullable: false
      length: 150
    status:
      type: enum
      nullable: false
      values:
        - draft
        - published
      default: draft
    views:
      type: integer
      nullable: false
      default: 0
      index: true
  relationships:
    user:
      type: belongsTo
      model: App\Models\User
      foreign_key: user_id
      attributes:
        on_delete: cascade
    tags:
      type: belongsToMany
      model: App\Models\Tag
      pivot_table: post_tag
      with_timestamps: true
      attributes:
        foreign_pivot_key: post_id
        related_pivot_key: tag_id
  options:
    timestamps: true
    soft_deletes: true
  metadata:
    source: database
    connection: mysql
    driver: mysql
```

## What Is Imported

### Columns

Each column becomes a field with its type, `nullable`, `length` (string columns), `precision` and `scale` (decimal columns), `values` (enum and set columns), `default` and `comment`. The primary key column gets `primary: true`, and `auto_increment: true` when the database generates it.

| Database types | Field type |
|----------------|------------|
| `varchar`, `character varying`, `char`, `nvarchar`, `citext` | `string` |
| `char(36)` | `uuid` |
| `text`, `tinytext`, `ntext`, `clob` | `text` |
| `mediumtext` / `longtext` | `mediumText` / `longText` |
| `tinyint(1)`, `bool`, `boolean`, `bit` | `boolean` |
| `tinyint`, `smallint`, `mediumint`, `int`, `integer`, `serial` | `tinyInteger`, `smallInteger`, `mediumInteger`, `integer` |
| `bigint`, `bigserial` | `bigInteger` (`unsignedBigInteger` when unsigned) |
| `decimal`, `numeric`, `money` | `decimal` |
| `float`, `real` / `double`, `double precision` | `float` / `double` |
| `date`, `time`, `datetime`, `timestamp` (with or without time zone) | `date`, `time`, `datetime`, `timestamp` |
| `json`, `jsonb` | `json` |
| `uuid`, `uniqueidentifier` | `uuid` |
| `enum`, `set` | `enum`, `set` (with their `values`) |
| `binary`, `varbinary`, `blob`, `bytea` | `binary` |
| `point`, `polygon`, `geometry`, `geography`, ... | `point`, `polygon`, `geometry` |

Other types are imported as `string` with a warning.

Literal defaults are converted to the field type (`'1'` becomes `true` on a boolean, `'0'` becomes `0` on an integer). Database expressions such as `CURRENT_TIMESTAMP` or `uuid()` cannot be represented in the schema: they are left out with a warning. Defaults of auto-increment columns (`nextval(...)` on PostgreSQL) are ignored silently.

### Timestamps and Soft Deletes

When `created_at` and `updated_at` are both present (timestamp or datetime columns), they are removed from the fields and `options.timestamps` is `true`. A nullable `deleted_at` column sets `options.soft_deletes: true` the same way. Otherwise both options are `false` and the columns stay as fields.

### Indexes

- a single-column unique index sets `unique: true` on the field
- a single-column index sets `index: true` on the field
- composite indexes are listed in `options.indexes` (`columns`, `unique`, `name`)
- a composite primary key is listed in `options.primary_key`

### Relationships

- Each single-column foreign key gives a **belongsTo** relationship, named after the column without its `_id` suffix (`author_id` gives `author`). `foreign_key` is always set, `local_key` when the referenced column is not `id`, and the `on_delete` / `on_update` actions (except `no action`) are kept under `attributes`.
- Each foreign key of another table that references the imported table gives a **hasMany** relationship (`posts`), or **hasOne** when the column is unique (`profile`).
- Through a pivot table, both linked tables get a **belongsToMany** relationship with `pivot_table`, `pivot_fields` (the extra columns) and `with_timestamps`.

A table is treated as a pivot table when it has exactly two single-column foreign keys and either follows Laravel's naming convention (the two singular model names in alphabetical order, like `post_tag`) or has no `id` column.

When two relationships would get the same name (two foreign keys to the same table), the second one is suffixed with its column: `posts` and `postsByEditor`. Names that clash with a column get a `Relation` suffix. Composite foreign keys are not imported as relationships; a warning lists them.

### Model Names

Model names are the StudlyCase singular of the table name (`blog_posts` gives `BlogPost`), and related models use the `App\Models` namespace (or `modelschema.defaults.namespace`). Both can be changed with the options below. The connection's table prefix is removed from table names.

## API

| Method | Description | Returns |
|--------|-------------|---------|
| `getTables(array $options = [])` | Importable tables, sorted (`migrations` and the `exclude` option removed) | `list<string>` |
| `importTable(string $table, array $options = [])` | Import one table | `array` (`model`, `table`, `data`, `yaml`, `warnings`) |
| `importTableAsYaml(string $table, array $options = [])` | Import one table as YAML | `string` |
| `importTableAsSchema(string $table, array $options = [])` | Import one table as a `ModelSchema` | `ModelSchema` |
| `importDatabase(array $options = [])` | Import every table (pivot tables skipped) or the `tables` option | `array<string, array>` keyed by table |
| `importDatabaseToDirectory(string $directory, array $options = [])` | Write one YAML file per table | `array` (`written`, `skipped`, `warnings`) |
| `mapColumn(array $column, string $driver = 'mysql')` | Convert one `Schema::getColumns()` entry into a field definition | `array` (`field`, `warnings`) |

A missing table throws a `SchemaException` (`Table not found: 'posts' on connection 'mysql'`).

### Options

| Option | Default | Description |
|--------|---------|-------------|
| `model` | derived from the table | Model name of the table (`importTable()` and its variants) |
| `models` | `[]` | Model name per table, e.g. `['users' => 'Member']`, also used for related models |
| `namespace` | `App\Models` | Namespace of the related models; written to `options.namespace` when it is not `App\Models` |
| `version` | none | Schema `version` to write (validated like any schema version) |
| `wrap_in_core` | `true` | Put the schema under a `core` key; `false` gives the flat format |
| `inverse_relationships` | `true` | Add hasMany / hasOne / belongsToMany relationships from the other tables |
| `exclude` | `[]` | Tables to ignore, in addition to `migrations` |
| `tables` | all tables | Tables to import (`importDatabase()`, `importDatabaseToDirectory()`) |
| `include_pivot_tables` | `false` | Also import the detected pivot tables |
| `schema` | default schema | Database schema to read (PostgreSQL, SQL Server) |
| `overwrite` | `false` | Overwrite existing files (`importDatabaseToDirectory()`) |
| `extension` | `.schema.yml` | File extension (`modelschema.files.extension`) |

Files are named after the model in snake_case: `BlogPost` is written to `blog_post.schema.yml`. Existing files are reported under `skipped` and left untouched unless `overwrite` is `true`.

### Warnings

Every result carries a `warnings` list describing what could not be represented: unsupported column types, default expressions, generated columns, composite foreign keys and invalid model names. Review them before using the schemas.

```php
foreach ($importer->importDatabase() as $table => $result) {
    foreach ($result['warnings'] as $warning) {
        logger()->warning($warning);
    }
}
```

## Limitations

- Some types are reported differently by each database: SQLite stores booleans as `tinyint(1)`, JSON as `text`, decimals as `numeric` (without precision) and big integer keys as `integer`, so the imported types follow what the database reports.
- Enum values are read from MySQL and MariaDB column types. PostgreSQL enum types and SQLite check constraints are imported as `string` (with a warning for PostgreSQL user-defined types).
- Validation rules, casts and custom field types (`email`, `url`, ...) cannot be inferred from the database: add them to the generated YAML.
- Polymorphic relationships (`morphTo`, `morphMany`) and has-through relationships are not inferred, since they have no foreign key.
