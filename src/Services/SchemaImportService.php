<?php

declare(strict_types=1);

namespace Grazulex\LaravelModelschema\Services;

use Grazulex\LaravelModelschema\Exceptions\SchemaException;
use Grazulex\LaravelModelschema\Schema\ModelSchema;
use Illuminate\Database\Schema\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

/**
 * Imports model schemas from an existing database (reverse engineering)
 *
 * Reads the columns, indexes and foreign keys of existing tables through Laravel's
 * schema builder and produces the matching YAML schema:
 * - columns become fields (type, length, precision, scale, enum values, nullable, default, comment)
 * - single-column indexes become "unique" / "index" flags, composite ones are listed in options.indexes
 * - created_at / updated_at and deleted_at become the "timestamps" and "soft_deletes" options
 * - foreign keys become belongsTo relationships, and hasMany / hasOne / belongsToMany
 *   relationships on the referenced tables
 *
 * Supported options:
 * - model (string): model name of the imported table (importTable() only)
 * - models (array<string, string>): model name per table, default StudlyCase singular of the table
 * - namespace (string): model namespace, default config('modelschema.defaults.namespace') or App\Models
 * - version (string|int|float): schema version written in the schema
 * - wrap_in_core (bool, default true): put the schema under a "core" key
 * - inverse_relationships (bool, default true): add hasMany / hasOne / belongsToMany relationships
 * - exclude (string[]): tables to ignore, in addition to DEFAULT_EXCLUDED_TABLES
 * - tables (string[]): tables to import (importDatabase() and importDatabaseToDirectory())
 * - include_pivot_tables (bool, default false): also import detected pivot tables
 * - schema (string): database schema to read (PostgreSQL, SQL Server)
 * - overwrite (bool, default false): overwrite existing files (importDatabaseToDirectory())
 * - extension (string): file extension, default config('modelschema.files.extension') or .schema.yml
 */
class SchemaImportService
{
    /**
     * Tables ignored unless they are listed in the "tables" option
     */
    public const DEFAULT_EXCLUDED_TABLES = ['migrations'];

    private const INTEGER_TYPES = [
        'integer', 'bigInteger', 'tinyInteger', 'smallInteger', 'mediumInteger', 'unsignedBigInteger',
    ];

    private const DECIMAL_TYPES = ['decimal', 'float', 'double'];

    private const DATE_TIME_TYPES = ['timestamp', 'datetime'];

    /**
     * @var list<string>|null
     */
    private ?array $tablesCache = null;

    /**
     * @var array<string, list<array<string, mixed>>>
     */
    private array $columnsCache = [];

    /**
     * @var array<string, list<array<string, mixed>>>
     */
    private array $indexesCache = [];

    /**
     * @var array<string, list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_delete: ?string, on_update: ?string}>>
     */
    private array $foreignKeysCache = [];

    /**
     * @param  string|null  $connection  Database connection name (null for the default connection)
     */
    public function __construct(
        protected ?string $connection = null,
        protected Filesystem $filesystem = new Filesystem(),
    ) {}

    /**
     * List the importable tables of the connection (sorted, excluded tables removed)
     *
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    public function getTables(array $options = []): array
    {
        $this->resetCache();

        return $this->listTables($options);
    }

    /**
     * Import one table
     *
     * @param  array<string, mixed>  $options
     * @return array{model: string, table: string, data: array<string, mixed>, yaml: string, warnings: list<string>}
     *
     * @throws SchemaException When the table does not exist or the version is invalid
     */
    public function importTable(string $table, array $options = []): array
    {
        $this->resetCache();

        if (isset($options['model']) && is_string($options['model']) && $options['model'] !== '') {
            $models = is_array($options['models'] ?? null) ? $options['models'] : [];
            $models[$table] = $options['model'];
            $options['models'] = $models;
        }

        return $this->buildTable($table, $options);
    }

    /**
     * Import one table as YAML
     *
     * @param  array<string, mixed>  $options
     *
     * @throws SchemaException When the table does not exist or the version is invalid
     */
    public function importTableAsYaml(string $table, array $options = []): string
    {
        return $this->importTable($table, $options)['yaml'];
    }

    /**
     * Import one table as a ModelSchema
     *
     * @param  array<string, mixed>  $options
     *
     * @throws SchemaException When the table does not exist or the version is invalid
     */
    public function importTableAsSchema(string $table, array $options = []): ModelSchema
    {
        $result = $this->importTable($table, $options);
        $core = $result['data']['core'] ?? $result['data'];

        return ModelSchema::fromArray($result['model'], $core);
    }

    /**
     * Import every table of the connection (or the tables listed in the "tables" option)
     *
     * Detected pivot tables are skipped unless "include_pivot_tables" is true: they are
     * described by the belongsToMany relationships of the tables they link.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, array{model: string, table: string, data: array<string, mixed>, yaml: string, warnings: list<string>}>
     *
     * @throws SchemaException When a listed table does not exist or the version is invalid
     */
    public function importDatabase(array $options = []): array
    {
        $this->resetCache();
        unset($options['model']);

        $results = [];

        foreach ($this->selectTables($options) as $table) {
            $results[$table] = $this->buildTable($table, $options);
        }

        return $results;
    }

    /**
     * Import the tables and write one YAML file per table in a directory
     *
     * Files are named after the model (snake_case) with the configured extension. Existing
     * files are kept unless "overwrite" is true.
     *
     * @param  array<string, mixed>  $options
     * @return array{written: array<string, string>, skipped: array<string, string>, warnings: array<string, list<string>>}
     *
     * @throws SchemaException When a listed table does not exist, the version is invalid or a file cannot be written
     */
    public function importDatabaseToDirectory(string $directory, array $options = []): array
    {
        $results = $this->importDatabase($options);
        $overwrite = (bool) ($options['overwrite'] ?? false);
        $extension = $this->fileExtension($options);
        $directory = mb_rtrim($directory, '/\\');

        if ($results !== [] && ! $this->filesystem->isDirectory($directory)) {
            $this->filesystem->makeDirectory($directory, 0755, true);
        }

        $report = ['written' => [], 'skipped' => [], 'warnings' => []];

        foreach ($results as $table => $result) {
            $fileName = preg_replace('/[^A-Za-z0-9_]+/', '_', Str::snake($result['model'])) ?? 'schema';
            $path = $directory.DIRECTORY_SEPARATOR.mb_trim($fileName, '_').$extension;

            if ($result['warnings'] !== []) {
                $report['warnings'][$table] = $result['warnings'];
            }

            if (! $overwrite && $this->filesystem->exists($path)) {
                $report['skipped'][$table] = $path;

                continue;
            }

            if ($this->filesystem->put($path, $result['yaml']) === false) {
                throw new SchemaException("Unable to write the imported schema to: {$path}");
            }

            $report['written'][$table] = $path;
        }

        return $report;
    }

    /**
     * Convert a column description, as returned by Schema::getColumns(), into a field definition
     *
     * @param  array<string, mixed>  $column  Keys: name, type_name, type, nullable, default, auto_increment, comment, generation
     * @param  string  $driver  Database driver (mysql, mariadb, pgsql, sqlite, sqlsrv), used to read default values
     * @return array{field: array<string, mixed>, warnings: list<string>}
     */
    public function mapColumn(array $column, string $driver = 'mysql'): array
    {
        $name = (string) ($column['name'] ?? '');
        $fullType = mb_strtolower(mb_trim((string) ($column['type'] ?? '')));
        $typeName = mb_strtolower(mb_trim((string) ($column['type_name'] ?? '')));

        if ($typeName === '') {
            $typeName = mb_trim(explode('(', $fullType, 2)[0]);
        }

        if ($fullType === '') {
            $fullType = $typeName;
        }

        $arguments = $this->typeArguments($fullType);
        $warnings = [];

        $type = $this->mapType($typeName, $fullType, $arguments);
        if ($type === null) {
            $type = 'string';
            $warnings[] = "Column '{$name}': unsupported type '{$fullType}', imported as string";
        }

        $field = ['type' => $type];

        $autoIncrement = (bool) ($column['auto_increment'] ?? false);
        if ($autoIncrement) {
            $field['auto_increment'] = true;
        }

        $field['nullable'] = (bool) ($column['nullable'] ?? false);

        if ($type === 'string' && isset($arguments[0]) && ctype_digit($arguments[0])) {
            $field['length'] = (int) $arguments[0];
        }

        if ($type === 'decimal') {
            if (isset($arguments[0]) && ctype_digit($arguments[0])) {
                $field['precision'] = (int) $arguments[0];
            }

            if (isset($arguments[1]) && ctype_digit($arguments[1])) {
                $field['scale'] = (int) $arguments[1];
            }
        }

        if (in_array($type, ['enum', 'set'], true)) {
            $field['values'] = $this->quotedValues($fullType);
        }

        if (! $autoIncrement && array_key_exists('default', $column)) {
            [$hasDefault, $default, $expression] = $this->parseDefault($column['default'], $type, $driver);

            if ($hasDefault) {
                $field['default'] = $default;
            } elseif ($expression !== null) {
                $warnings[] = "Column '{$name}': default expression '{$expression}' was not imported";
            }
        }

        if (isset($column['comment']) && is_string($column['comment']) && mb_trim($column['comment']) !== '') {
            $field['comment'] = $column['comment'];
        }

        if (! empty($column['generation'])) {
            $warnings[] = "Column '{$name}' is a generated column: its expression was not imported";
        }

        return ['field' => $field, 'warnings' => $warnings];
    }

    /**
     * Build the import result of one table
     *
     * @param  array<string, mixed>  $options
     * @return array{model: string, table: string, data: array<string, mixed>, yaml: string, warnings: list<string>}
     *
     * @throws SchemaException
     */
    protected function buildTable(string $table, array $options): array
    {
        if (! $this->builder()->hasTable($this->qualify($table, $options))) {
            throw SchemaException::tableNotFound($table, $this->connectionName());
        }

        $connection = $this->builder()->getConnection();
        $driver = $connection->getDriverName();
        $model = $this->modelFor($table, $options);
        $warnings = [];

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $model) !== 1) {
            $warnings[] = "Model name '{$model}' derived from table '{$table}' is not a valid class name: set it with the \"model\" or \"models\" option";
        }

        $columns = $this->columns($table, $options);
        $columnNames = array_map(fn (array $column): string => (string) ($column['name'] ?? ''), $columns);

        // Indexes
        $primary = [];
        $uniqueColumns = [];
        $indexedColumns = [];
        $compositeIndexes = [];

        foreach ($this->indexes($table, $options) as $index) {
            $indexColumns = array_values(array_filter((array) ($index['columns'] ?? []), fn (mixed $column): bool => is_string($column) && $column !== ''));

            if ($indexColumns === []) {
                continue;
            }

            if (! empty($index['primary'])) {
                $primary = $indexColumns;

                continue;
            }

            $unique = ! empty($index['unique']);

            if (count($indexColumns) === 1) {
                if ($unique) {
                    $uniqueColumns[$indexColumns[0]] = true;
                } else {
                    $indexedColumns[$indexColumns[0]] = true;
                }

                continue;
            }

            $entry = ['columns' => $indexColumns, 'unique' => $unique];
            if (isset($index['name']) && is_string($index['name']) && $index['name'] !== '') {
                $entry['name'] = $index['name'];
            }

            $compositeIndexes[] = $entry;
        }

        if ($primary === []) {
            foreach ($columns as $column) {
                if (! empty($column['auto_increment'])) {
                    $primary[] = (string) $column['name'];
                }
            }
        }

        // Mapped columns
        $mapped = [];
        foreach ($columns as $column) {
            $result = $this->mapColumn($column, $driver);
            $mapped[(string) ($column['name'] ?? '')] = $result['field'];

            foreach ($result['warnings'] as $warning) {
                $warnings[] = "Table '{$table}': {$warning}";
            }
        }

        // Timestamps and soft deletes
        $timestamps = isset($mapped['created_at'], $mapped['updated_at'])
            && in_array($mapped['created_at']['type'], self::DATE_TIME_TYPES, true)
            && in_array($mapped['updated_at']['type'], self::DATE_TIME_TYPES, true);

        $softDeletes = isset($mapped['deleted_at'])
            && in_array($mapped['deleted_at']['type'], self::DATE_TIME_TYPES, true)
            && $mapped['deleted_at']['nullable'] === true;

        if ($timestamps) {
            unset($mapped['created_at'], $mapped['updated_at']);
        }

        if ($softDeletes) {
            unset($mapped['deleted_at']);
        }

        // Fields
        $fields = [];
        foreach ($mapped as $name => $field) {
            $isPrimary = count($primary) === 1 && $primary[0] === $name;

            $field = ['type' => $field['type']] + ($isPrimary ? ['primary' => true] : []) + $field;

            if (! $isPrimary && isset($uniqueColumns[$name])) {
                $field['unique'] = true;
            }

            if (! $isPrimary && isset($indexedColumns[$name]) && ! isset($uniqueColumns[$name])) {
                $field['index'] = true;
            }

            $fields[$name] = $field;
        }

        // Relationships
        $usedNames = array_fill_keys($columnNames, true);
        $relationships = $this->belongsToRelationships($table, $options, $usedNames, $warnings);

        if ((bool) ($options['inverse_relationships'] ?? true)) {
            $relationships += $this->inverseRelationships($table, $options, $usedNames);
        }

        // Options
        $schemaOptions = [
            'timestamps' => $timestamps,
            'soft_deletes' => $softDeletes,
        ];

        $namespace = $this->namespace($options);
        if ($namespace !== 'App\\Models') {
            $schemaOptions['namespace'] = $namespace;
        }

        if (count($primary) > 1) {
            $schemaOptions['primary_key'] = $primary;
        }

        if ($compositeIndexes !== []) {
            $schemaOptions['indexes'] = $compositeIndexes;
        }

        $core = ['model' => $model];

        if (isset($options['version'])) {
            $core['version'] = ModelSchema::normalizeVersion($options['version']);
        }

        $core['table'] = $table;
        $core['fields'] = $fields;

        if ($relationships !== []) {
            $core['relationships'] = $relationships;
        }

        $core['options'] = $schemaOptions;
        $core['metadata'] = [
            'source' => 'database',
            'connection' => $connection->getName(),
            'driver' => $driver,
        ];

        $data = (bool) ($options['wrap_in_core'] ?? true) ? ['core' => $core] : $core;

        $header = '# Imported from the "'.$this->singleLine($table).'" table of the "'
            .$this->singleLine((string) $connection->getName()).'" connection'."\n";

        return [
            'model' => $model,
            'table' => $table,
            'data' => $data,
            'yaml' => $header.Yaml::dump($data, 10, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK),
            'warnings' => $warnings,
        ];
    }

    /**
     * belongsTo relationships from the foreign keys of the table
     *
     * @param  array<string, mixed>  $options
     * @param  array<string, bool>  $usedNames
     * @param  list<string>  $warnings
     * @return array<string, array<string, mixed>>
     */
    protected function belongsToRelationships(string $table, array $options, array &$usedNames, array &$warnings): array
    {
        $relationships = [];

        foreach ($this->foreignKeys($table, $options) as $foreignKey) {
            if (count($foreignKey['columns']) !== 1) {
                $warnings[] = "Table '{$table}': composite foreign key (".implode(', ', $foreignKey['columns']).") to '{$foreignKey['foreign_table']}' was not imported as a relationship";

                continue;
            }

            $column = $foreignKey['columns'][0];
            $relatedModel = $this->modelFor($foreignKey['foreign_table'], $options);

            if (str_ends_with($column, '_id') && mb_strlen($column) > 3) {
                $preferred = Str::camel(mb_substr($column, 0, -3));
                $alternative = $preferred.'Relation';
            } else {
                $preferred = Str::camel($relatedModel);
                $alternative = Str::camel($column).'Relation';
            }

            $name = $this->uniqueName($preferred, $alternative, $usedNames);
            $usedNames[$name] = true;

            $relationship = [
                'type' => 'belongsTo',
                'model' => $this->modelClass($relatedModel, $options),
                'foreign_key' => $column,
            ];

            $ownerKey = $foreignKey['foreign_columns'][0] ?? null;
            if ($ownerKey !== null && $ownerKey !== 'id') {
                $relationship['local_key'] = $ownerKey;
            }

            $attributes = $this->foreignKeyActions($foreignKey);
            if ($attributes !== []) {
                $relationship['attributes'] = $attributes;
            }

            $relationships[$name] = $relationship;
        }

        return $relationships;
    }

    /**
     * hasMany, hasOne and belongsToMany relationships from the foreign keys of the other tables
     *
     * @param  array<string, mixed>  $options
     * @param  array<string, bool>  $usedNames
     * @return array<string, array<string, mixed>>
     */
    protected function inverseRelationships(string $table, array $options, array &$usedNames): array
    {
        $excluded = $this->excludedTables($options);
        $candidates = [];

        foreach ($this->allTables($options) as $other) {
            if (in_array($other, $excluded, true)) {
                continue;
            }

            foreach ($this->foreignKeys($other, $options) as $foreignKey) {
                if (count($foreignKey['columns']) !== 1 || $foreignKey['foreign_table'] !== $table) {
                    continue;
                }

                $candidates[] = ['table' => $other, 'foreign_key' => $foreignKey];
            }
        }

        // Conventional foreign keys ("<model>_id") get the plain relationship name first
        $conventionalColumn = Str::snake($this->modelFor($table, $options)).'_id';
        usort($candidates, fn (array $a, array $b): int => [($a['foreign_key']['columns'][0] === $conventionalColumn) ? 0 : 1, $a['table'], $a['foreign_key']['columns'][0]]
            <=> [($b['foreign_key']['columns'][0] === $conventionalColumn) ? 0 : 1, $b['table'], $b['foreign_key']['columns'][0]]);

        $relationships = [];

        foreach ($candidates as $candidate) {
            $other = $candidate['table'];
            $foreignKey = $candidate['foreign_key'];
            $column = $foreignKey['columns'][0];
            $localKey = $foreignKey['foreign_columns'][0] ?? null;
            $columnBase = str_ends_with($column, '_id') && mb_strlen($column) > 3 ? mb_substr($column, 0, -3) : $column;

            if ($other !== $table && $this->isPivotTable($other, $options)) {
                $relationship = $this->belongsToManyRelationship($other, $column, $options);

                if ($relationship === null) {
                    continue;
                }

                $preferred = Str::camel(Str::plural($relationship['related_model']));
                $alternative = $preferred.'By'.Str::studly($columnBase);
                unset($relationship['related_model']);
            } else {
                $otherModel = $this->modelFor($other, $options);
                $hasOne = $this->isUniqueColumn($other, $column, $options);
                $preferred = $hasOne ? Str::camel($otherModel) : Str::camel(Str::plural($otherModel));
                $alternative = $preferred.'By'.Str::studly($columnBase);

                $relationship = [
                    'type' => $hasOne ? 'hasOne' : 'hasMany',
                    'model' => $this->modelClass($otherModel, $options),
                    'foreign_key' => $column,
                ];

                if ($localKey !== null && $localKey !== 'id') {
                    $relationship['local_key'] = $localKey;
                }
            }

            $name = $this->uniqueName($preferred, $alternative, $usedNames);
            $usedNames[$name] = true;
            $relationships[$name] = $relationship;
        }

        return $relationships;
    }

    /**
     * belongsToMany relationship through a pivot table, seen from the table referenced by $column
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>|null
     */
    protected function belongsToManyRelationship(string $pivot, string $column, array $options): ?array
    {
        $related = null;

        foreach ($this->foreignKeys($pivot, $options) as $foreignKey) {
            if ($foreignKey['columns'][0] !== $column) {
                $related = $foreignKey;
            }
        }

        if ($related === null) {
            return null;
        }

        $relatedColumn = $related['columns'][0];
        $relatedModel = $this->modelFor($related['foreign_table'], $options);

        $pivotColumns = array_map(fn (array $pivotColumn): string => (string) ($pivotColumn['name'] ?? ''), $this->columns($pivot, $options));
        $pivotFields = array_values(array_diff($pivotColumns, [$column, $relatedColumn, 'id', 'created_at', 'updated_at']));

        $relationship = [
            'type' => 'belongsToMany',
            'model' => $this->modelClass($relatedModel, $options),
            'pivot_table' => $pivot,
        ];

        if ($pivotFields !== []) {
            $relationship['pivot_fields'] = $pivotFields;
        }

        if (in_array('created_at', $pivotColumns, true) && in_array('updated_at', $pivotColumns, true)) {
            $relationship['with_timestamps'] = true;
        }

        $relationship['attributes'] = [
            'foreign_pivot_key' => $column,
            'related_pivot_key' => $relatedColumn,
        ];

        $relationship['related_model'] = $relatedModel;

        return $relationship;
    }

    /**
     * A pivot table has exactly two single-column foreign keys and either follows Laravel's
     * naming convention (singular model names in alphabetical order) or has no "id" column
     *
     * @param  array<string, mixed>  $options
     */
    protected function isPivotTable(string $table, array $options): bool
    {
        $foreignKeys = $this->foreignKeys($table, $options);

        if (count($foreignKeys) !== 2 || count($foreignKeys[0]['columns']) !== 1 || count($foreignKeys[1]['columns']) !== 1) {
            return false;
        }

        $segments = [
            Str::snake($this->modelFor($foreignKeys[0]['foreign_table'], $options)),
            Str::snake($this->modelFor($foreignKeys[1]['foreign_table'], $options)),
        ];
        sort($segments);

        if ($table === implode('_', $segments)) {
            return true;
        }

        $columnNames = array_map(fn (array $column): string => (string) ($column['name'] ?? ''), $this->columns($table, $options));

        return ! in_array('id', $columnNames, true);
    }

    /**
     * Check whether a column alone carries a unique or primary index
     *
     * @param  array<string, mixed>  $options
     */
    protected function isUniqueColumn(string $table, string $column, array $options): bool
    {
        foreach ($this->indexes($table, $options) as $index) {
            $columns = array_values((array) ($index['columns'] ?? []));

            if ($columns === [$column] && (! empty($index['unique']) || ! empty($index['primary']))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     *
     * @throws SchemaException
     */
    protected function selectTables(array $options): array
    {
        $requested = $this->stringList($options['tables'] ?? []);

        if ($requested !== []) {
            foreach ($requested as $table) {
                if (! $this->builder()->hasTable($this->qualify($table, $options))) {
                    throw SchemaException::tableNotFound($table, $this->connectionName());
                }
            }

            return array_values(array_unique($requested));
        }

        $includePivots = (bool) ($options['include_pivot_tables'] ?? false);

        return array_values(array_filter(
            $this->listTables($options),
            fn (string $table): bool => $includePivots || ! $this->isPivotTable($table, $options)
        ));
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    protected function listTables(array $options): array
    {
        $excluded = $this->excludedTables($options);

        return array_values(array_filter(
            $this->allTables($options),
            fn (string $table): bool => ! in_array($table, $excluded, true)
        ));
    }

    /**
     * All the tables of the connection, without the table prefix
     *
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    protected function allTables(array $options): array
    {
        if ($this->tablesCache !== null) {
            return $this->tablesCache;
        }

        $schema = $this->schemaOption($options);
        $names = [];

        foreach ($this->rows($this->builder()->getTables($schema)) as $table) {
            $name = $table['name'] ?? null;

            if (! is_string($name) || $name === '' || str_starts_with($name, 'sqlite_')) {
                continue;
            }

            $names[$this->stripPrefix($name)] = true;
        }

        $tables = array_map(strval(...), array_keys($names));
        sort($tables);

        return $this->tablesCache = $tables;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<array<string, mixed>>
     */
    protected function columns(string $table, array $options): array
    {
        return $this->columnsCache[$table] ??= $this->rows($this->builder()->getColumns($this->qualify($table, $options)));
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<array<string, mixed>>
     */
    protected function indexes(string $table, array $options): array
    {
        return $this->indexesCache[$table] ??= $this->rows($this->builder()->getIndexes($this->qualify($table, $options)));
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_delete: ?string, on_update: ?string}>
     */
    protected function foreignKeys(string $table, array $options): array
    {
        if (isset($this->foreignKeysCache[$table])) {
            return $this->foreignKeysCache[$table];
        }

        $foreignKeys = [];

        foreach ($this->rows($this->builder()->getForeignKeys($this->qualify($table, $options))) as $foreignKey) {
            $columns = $this->stringList($foreignKey['columns'] ?? []);
            $foreignTable = $foreignKey['foreign_table'] ?? null;

            if ($columns === [] || ! is_string($foreignTable) || $foreignTable === '') {
                continue;
            }

            $foreignKeys[] = [
                'columns' => $columns,
                'foreign_table' => $this->stripPrefix($foreignTable),
                'foreign_columns' => $this->stringList($foreignKey['foreign_columns'] ?? []),
                'on_delete' => is_string($foreignKey['on_delete'] ?? null) ? mb_strtolower($foreignKey['on_delete']) : null,
                'on_update' => is_string($foreignKey['on_update'] ?? null) ? mb_strtolower($foreignKey['on_update']) : null,
            ];
        }

        return $this->foreignKeysCache[$table] = $foreignKeys;
    }

    /**
     * Map a database type to a field type of the package (null when the type is not supported)
     *
     * @param  list<string>  $arguments
     */
    protected function mapType(string $typeName, string $fullType, array $arguments): ?string
    {
        $unsigned = str_contains($fullType, 'unsigned');

        return match ($typeName) {
            'tinyint' => str_starts_with($fullType, 'tinyint(1)') ? 'boolean' : 'tinyInteger',
            'bool', 'boolean' => 'boolean',
            'bit' => ($arguments[0] ?? '1') === '1' ? 'boolean' : 'binary',
            'smallint', 'int2', 'smallserial', 'serial2', 'year' => 'smallInteger',
            'mediumint' => 'mediumInteger',
            'int', 'integer', 'int4', 'serial', 'serial4' => 'integer',
            'bigint', 'int8', 'bigserial', 'serial8' => $unsigned ? 'unsignedBigInteger' : 'bigInteger',
            'decimal', 'numeric', 'dec', 'fixed', 'money', 'smallmoney' => 'decimal',
            'float', 'real', 'float4' => 'float',
            'double', 'double precision', 'float8' => 'double',
            'char', 'bpchar', 'character', 'nchar' => ($arguments[0] ?? null) === '36' ? 'uuid' : 'string',
            'varchar', 'character varying', 'nvarchar', 'varchar2', 'citext' => 'string',
            'tinytext', 'text', 'ntext', 'clob' => 'text',
            'mediumtext' => 'mediumText',
            'longtext' => 'longText',
            'json', 'jsonb' => 'json',
            'uuid', 'uniqueidentifier' => 'uuid',
            'date' => 'date',
            'datetime', 'datetime2', 'smalldatetime', 'datetimeoffset' => 'datetime',
            'timestamp', 'timestamptz', 'timestamp without time zone', 'timestamp with time zone' => 'timestamp',
            'time', 'timetz', 'time without time zone', 'time with time zone' => 'time',
            'enum' => 'enum',
            'set' => 'set',
            'binary', 'varbinary', 'blob', 'tinyblob', 'mediumblob', 'longblob', 'bytea', 'image' => 'binary',
            'point' => 'point',
            'polygon' => 'polygon',
            'geometry', 'geography', 'linestring', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection' => 'geometry',
            default => null,
        };
    }

    /**
     * Read a column default value
     *
     * @return array{0: bool, 1: mixed, 2: string|null} [has a literal default, value, unsupported expression]
     */
    protected function parseDefault(mixed $default, string $type, string $driver): array
    {
        if ($default === null) {
            return [false, null, null];
        }

        if (is_bool($default) || is_int($default) || is_float($default)) {
            return [true, $this->castDefault($default, $type), null];
        }

        if (! is_string($default)) {
            return [false, null, null];
        }

        $original = mb_trim($default);
        $raw = $original;

        // PostgreSQL casts: 'draft'::character varying
        while (preg_match('/^(.+)::[a-z_][a-z0-9_ ]*(\[\])?$/is', $raw, $matches) === 1) {
            $raw = mb_trim($matches[1]);
        }

        // Wrapping parentheses: ((0)), ('draft')
        while (mb_strlen($raw) >= 2 && str_starts_with($raw, '(') && str_ends_with($raw, ')') && $this->isWrapped($raw)) {
            $raw = mb_trim(mb_substr($raw, 1, -1));
        }

        if ($raw === '' || strcasecmp($raw, 'null') === 0) {
            return [false, null, null];
        }

        if (preg_match("/^N?'(.*)'$/s", $raw, $matches) === 1) {
            return [true, $this->castDefault(str_replace("''", "'", $matches[1]), $type), null];
        }

        if (is_numeric($raw)) {
            return [true, $this->castDefault($raw, $type), null];
        }

        if (in_array(mb_strtolower($raw), ['true', 'false'], true)) {
            return [true, $this->castDefault(mb_strtolower($raw) === 'true', $type), null];
        }

        // MySQL returns literal defaults without quotes
        if ($driver === 'mysql' && ! $this->looksLikeExpression($raw)) {
            return [true, $this->castDefault($raw, $type), null];
        }

        return [false, null, $original];
    }

    protected function castDefault(mixed $value, string $type): mixed
    {
        if ($type === 'boolean') {
            if (is_bool($value)) {
                return $value;
            }

            $normalized = mb_strtolower(mb_trim((string) $value));

            if (in_array($normalized, ['1', 'true', 't', 'y', 'yes', 'on'], true)) {
                return true;
            }

            if (in_array($normalized, ['0', 'false', 'f', 'n', 'no', 'off'], true)) {
                return false;
            }

            return $value;
        }

        if (in_array($type, self::INTEGER_TYPES, true)) {
            if (is_bool($value)) {
                return (int) $value;
            }

            if (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
                return (int) $value;
            }

            return $value;
        }

        if (in_array($type, self::DECIMAL_TYPES, true) && is_string($value) && is_numeric($value)) {
            return preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : (float) $value;
        }

        return $value;
    }

    protected function looksLikeExpression(string $value): bool
    {
        return str_contains($value, '(')
            || preg_match('/^(current_timestamp|current_date|current_time|localtime|localtimestamp|now)\b/i', $value) === 1;
    }

    /**
     * Check that the first opening parenthesis is closed by the last character
     */
    protected function isWrapped(string $value): bool
    {
        $depth = 0;
        $inQuote = false;
        $length = mb_strlen($value);

        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($value, $i, 1);

            if ($char === "'") {
                $inQuote = ! $inQuote;

                continue;
            }

            if ($inQuote) {
                continue;
            }

            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;

                if ($depth === 0 && $i < $length - 1) {
                    return false;
                }
            }
        }

        return $depth === 0;
    }

    /**
     * Arguments between the parentheses of a type: "decimal(8,2)" gives ["8", "2"]
     *
     * @return list<string>
     */
    protected function typeArguments(string $fullType): array
    {
        if (preg_match('/\(([^)]*)\)/', $fullType, $matches) !== 1) {
            return [];
        }

        return array_values(array_filter(
            array_map(trim(...), explode(',', $matches[1])),
            fn (string $argument): bool => $argument !== ''
        ));
    }

    /**
     * Quoted values of an enum or set type: "enum('a','b')" gives ["a", "b"]
     *
     * @return list<string>
     */
    protected function quotedValues(string $fullType): array
    {
        if (preg_match_all("/'((?:[^']|'')*)'/", $fullType, $matches) === false) {
            return [];
        }

        return array_map(fn (string $value): string => str_replace("''", "'", $value), $matches[1]);
    }

    /**
     * @param  array<string, mixed>  $foreignKey
     * @return array<string, string>
     */
    protected function foreignKeyActions(array $foreignKey): array
    {
        $attributes = [];

        foreach (['on_delete', 'on_update'] as $action) {
            $value = $foreignKey[$action] ?? null;

            if (is_string($value) && $value !== '' && $value !== 'no action') {
                $attributes[$action] = $value;
            }
        }

        return $attributes;
    }

    /**
     * @param  array<string, bool>  $usedNames
     */
    protected function uniqueName(string $preferred, string $alternative, array $usedNames): string
    {
        foreach ([$preferred, $alternative] as $candidate) {
            if ($candidate !== '' && ! isset($usedNames[$candidate])) {
                return $candidate;
            }
        }

        $suffix = 2;
        while (isset($usedNames[$alternative.$suffix])) {
            $suffix++;
        }

        return $alternative.$suffix;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function modelFor(string $table, array $options): string
    {
        $models = $options['models'] ?? [];

        if (is_array($models) && isset($models[$table]) && is_string($models[$table]) && $models[$table] !== '') {
            return $models[$table];
        }

        return Str::studly(Str::singular($table));
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function modelClass(string $model, array $options): string
    {
        return $this->namespace($options).'\\'.$model;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function namespace(array $options): string
    {
        $namespace = $options['namespace'] ?? config('modelschema.defaults.namespace', 'App\\Models');

        $namespace = is_string($namespace) ? mb_trim($namespace, '\\') : '';

        return $namespace !== '' ? $namespace : 'App\\Models';
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function fileExtension(array $options): string
    {
        $extension = $options['extension'] ?? config('modelschema.files.extension', '.schema.yml');

        if (! is_string($extension) || $extension === '') {
            return '.schema.yml';
        }

        return str_starts_with($extension, '.') ? $extension : '.'.$extension;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    protected function excludedTables(array $options): array
    {
        return array_values(array_unique(array_merge(
            self::DEFAULT_EXCLUDED_TABLES,
            $this->stringList($options['exclude'] ?? [])
        )));
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function schemaOption(array $options): ?string
    {
        $schema = $options['schema'] ?? null;

        return is_string($schema) && $schema !== '' ? $schema : null;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function qualify(string $table, array $options): string
    {
        $schema = $this->schemaOption($options);

        return $schema === null ? $table : $schema.'.'.$table;
    }

    protected function stripPrefix(string $table): string
    {
        $prefix = $this->builder()->getConnection()->getTablePrefix();

        if ($prefix !== '' && str_starts_with($table, $prefix) && mb_strlen($table) > mb_strlen($prefix)) {
            return mb_substr($table, mb_strlen($prefix));
        }

        return $table;
    }

    /**
     * @return list<string>
     */
    protected function stringList(mixed $values): array
    {
        $list = [];

        foreach (is_array($values) ? $values : [] as $value) {
            if (is_string($value) && $value !== '') {
                $list[] = $value;
            }
        }

        return $list;
    }

    /**
     * Rows returned by the schema builder, as a list of arrays
     *
     * @return list<array<string, mixed>>
     */
    protected function rows(mixed $rows): array
    {
        $list = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row)) {
                $list[] = $row;
            }
        }

        return $list;
    }

    protected function singleLine(string $value): string
    {
        return (string) preg_replace('/[\r\n]+/', ' ', $value);
    }

    protected function connectionName(): string
    {
        return (string) $this->builder()->getConnection()->getName();
    }

    protected function builder(): Builder
    {
        return Schema::connection($this->connection);
    }

    private function resetCache(): void
    {
        $this->tablesCache = null;
        $this->columnsCache = [];
        $this->indexesCache = [];
        $this->foreignKeysCache = [];
    }
}
