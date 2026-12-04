# Architecture Guide with Trait-Based Plugin System

This guide explains the modern trait-based architecture of Laravel ModelSchema and how it's designed to integrate with parent applications like TurboMaker and Arc.

## Core Principles

### 1. Trait-Based Separation of Concerns
- **Core Schema Logic**: Handled by ModelSchema package with trait support
- **Application Generation**: Handled by parent applications
- **Fragment Production**: Clean insertable data structures with trait processing
- **Plugin Architecture**: Trait-based field type plugins for extensibility

### 2. Trait-Enhanced Fragment Architecture
Instead of generating complete files, ModelSchema produces **insertable fragments** with trait-based field configurations that parent applications can integrate into their own templates.

### 3. Core/Extension/Trait Separation
The package uses a "core" structure in YAML with trait-based field configurations to clearly separate:
- Core schema data (managed by traits)
- Application-specific extensions  
- Field-level trait configurations

## Modern Trait-Based Architecture Overview

```
┌─────────────────────────────────────────────────────────────┐
│                    Parent Application                       │
│                 (TurboMaker, Arc, etc.)                     │
├─────────────────────────────────────────────────────────────┤
│ • Generates complete YAML from stubs                       │
│ • Configures trait-based field types                       │
│ • Validates schemas using ModelSchema (with trait support) │
│ • Extracts generation fragments (with processed traits)    │
│ • Integrates fragments into app-specific templates         │
│ • Produces final PHP files                                 │
└─────────────────────────────────────────────────────────────┘
                             │
                             ▼
┌─────────────────────────────────────────────────────────────┐
│          Laravel ModelSchema Package (Trait-Enhanced)      │
├─────────────────────────────────────────────────────────────┤
│ SchemaService (Core API with Trait Support)               │
│ ├─ parseAndSeparateSchema() - with trait processing       │
│ ├─ validateCoreSchema() - includes trait validation       │
│ ├─ extractCoreContentForGeneration() - processes traits   │
│ ├─ generateCompleteYamlFromStub() - trait integration     │
│ └─ getGenerationDataFromCompleteYaml() - trait fragments   │
│                                                             │
│ FieldTypePluginManager (Trait Plugin System)              │
│ ├─ registerPlugin() - register trait-based plugins        │
│ ├─ discoverPlugins() - auto-discover trait plugins        │
│ ├─ validatePluginTraits() - validate trait configurations │
│ └─ processTraitAttributes() - apply trait logic           │
│                                                             │
│ GenerationService (Trait-Aware Fragment Coordinator)      │
│ ├─ generateAll() - with trait processing                  │
│ ├─ generateSingle() - trait-aware generation              │
│ └─ getAvailableGenerators() - trait-enhanced generators   │
│                                                             │
│ 13 Specialized Generators                                  │
│ ├─ ModelGenerator                                          │
│ ├─ MigrationGenerator                                      │
│ ├─ RequestGenerator                                        │
│ ├─ ResourceGenerator                                       │
│ ├─ FactoryGenerator                                        │
│ ├─ SeederGenerator                                         │
│ ├─ ControllerGenerator                                     │
│ ├─ TestGenerator                                           │
│ ├─ PolicyGenerator                                         │
│ ├─ ObserverGenerator (New in v2.0)                        │
│ ├─ ServiceGenerator (New in v2.0)                         │
│ ├─ ActionGenerator (New in v2.0)                          │
│ └─ RuleGenerator (New in v2.0)                            │
│                                                             │
│ Performance & Optimization Services                       │
│ ├─ YamlOptimizationService (High-Performance YAML Parsing)│
│ ├─ SchemaCacheService (Schema Caching)                    │
│ └─ LoggingService (Performance Metrics & Debugging)       │
│                                                             │
│ Analysis Services                                          │
│ ├─ SchemaDiffService (Schema Comparison)                  │
│ ├─ SchemaOptimizationService (Multi-dimensional Analysis) │
│ └─ SchemaImportService (Database Reverse Engineering)     │
│                                                             │
│ Field Type Plugin System                                   │
│ ├─ FieldTypePluginManager                                  │
│ ├─ FieldTypePlugin (Base Class)                           │
│ ├─ Custom Attributes System ✨                           │
│ └─ Custom Plugin Discovery                                 │
└─────────────────────────────────────────────────────────────┘
```

## Service Layer

### SchemaService
The main API service providing schema parsing, validation, and integration methods.

**Key Methods:**
- `parseAndSeparateSchema()` - Separates core schema from extensions
- `validateCoreSchema()` - Validates only the core section
- `extractCoreContentForGeneration()` - Extracts structured data for generators
- `generateCompleteYamlFromStub()` - Generates complete YAML from stub + extensions
- `getGenerationDataFromCompleteYaml()` - Extracts all generation fragments

**YAML Optimization Methods:**
- `parseYamlOptimized()` - High-performance YAML parsing with intelligent strategy selection
- `parseSectionOnly()` - Parse only specific YAML sections for faster processing
- `quickValidateYaml()` - Rapid YAML validation without full parsing
- `getYamlPerformanceMetrics()` - Access performance metrics and cache statistics
- `clearYamlOptimizationCache()` - Clear optimization caches when needed

### YamlOptimizationService
Advanced YAML parsing optimization service providing enterprise-level performance for large schemas.

**Key Features:**
- **3 Automatic Parsing Strategies**: Standard, Lazy Loading, and Streaming
- **Intelligent Caching**: Multi-layer caching with TTL and memory management
- **Performance Metrics**: Detailed monitoring and optimization tracking
- **Memory Management**: Automatic memory optimization for large files
- **Selective Parsing**: Parse only required YAML sections

**Parsing Strategies:**
1. **Standard (< 100KB)**: Traditional full YAML parsing for small files
2. **Lazy Loading (100KB - 1MB)**: On-demand section parsing with caching
3. **Streaming (> 1MB)**: Memory-efficient streaming for very large files

**Performance Gains:**
- 95% faster repeated parsing through intelligent caching
- 2-10x faster selective section parsing 
- 10-50x faster YAML validation
- Automatic memory optimization for large schemas

### SchemaImportService
Reverse engineers existing tables into YAML schemas. It reads columns, indexes and foreign keys through Laravel's schema builder (any supported driver) and never writes to the database.

**Key Methods:**
- `getTables()` - Lists the importable tables of the connection
- `importTable()` / `importTableAsYaml()` / `importTableAsSchema()` - Imports one table as data, YAML or a `ModelSchema`
- `importDatabase()` - Imports every table (pivot tables become `belongsToMany` relationships)
- `importDatabaseToDirectory()` - Writes one YAML file per table, keeping existing files unless asked to overwrite them

Columns become fields, single-column indexes become `unique` / `index` flags, timestamp columns become the `timestamps` / `soft_deletes` options and foreign keys become `belongsTo`, `hasMany`, `hasOne` and `belongsToMany` relationships. What cannot be represented is returned as warnings. See [Database Import](SCHEMA_IMPORT.md).

### GenerationService
Coordinates all generators to produce insertable fragments.

**Key Methods:**
- `generateAll()` - Generates fragments for all generators
- `generateSingle()` - Generates fragment for specific generator
- `getAvailableGenerators()` - Lists available generators

## Generator System

Each generator produces insertable fragments in both JSON and YAML formats:

### Generator Interface
```php
interface GeneratorInterface
{
    public function getGeneratorName(): string;
    public function getAvailableFormats(): array;
    public function generate(ModelSchema $schema, array $options = []): array;
}
```

### AbstractGenerator
Base class providing common functionality:
- Stub loading and processing
- Format validation
- Metadata generation
- Error handling

### Specialized Generators

1. **ModelGenerator** - Eloquent model fragments
2. **MigrationGenerator** - Database migration fragments  
3. **RequestGenerator** - Form request validation fragments
4. **ResourceGenerator** - API resource transformation fragments
5. **FactoryGenerator** - Model factory fragments
6. **SeederGenerator** - Database seeder fragments
7. **ControllerGenerator** - API and web controller fragments
8. **TestGenerator** - Feature and unit test fragments  
9. **PolicyGenerator** - Authorization policy fragments
10. **ObserverGenerator** - Eloquent observer event handler fragments *(New in v2.0)*
11. **ServiceGenerator** - Business logic service class fragments *(New in v2.0)*
12. **ActionGenerator** - Single-responsibility action class fragments *(New in v2.0)*
13. **RuleGenerator** - Custom validation rule class fragments *(New in v2.0)*

### Frontend Generator

The `TypeScriptGenerator` produces a TypeScript `interface` or `type` alias from the fields and
relationships of a schema (`GenerationService::generateTypeScript()`). Field types are mapped
through the `FieldTypeRegistry`, so aliases and custom field types are supported. Besides the
`json` and `yaml` fragments it returns the ready-to-save source in a `ts` output. It is opt-in in
`generateAll()` and is not part of the 13 generators listed by `getAvailableGenerators()`. See
[TypeScript Types](TYPESCRIPT.md).

## Editor and CI Tooling

- **`JsonSchemaService`** exports a JSON Schema (draft-07) of the YAML schema files, built from the
  `FieldTypeRegistry` (field types and aliases) and the supported relationship types. Editors use it
  for autocompletion and inline validation; CI pipelines can validate schema files with any JSON
  Schema validator. Also available as `SchemaService::exportJsonSchema()` and
  `SchemaService::exportJsonSchemaToFile()`.
- **`YamlLineLocator`** (`Support`) maps each YAML key path (e.g. `core.fields.title.type`) to the
  line where it is declared. `SchemaService::validateYamlWithLineNumbers()` uses it to attach a line
  number and a path to every validation error.

See [JSON Schema and Line Numbers](JSON_SCHEMA.md).

## Analysis Services

Laravel ModelSchema provides comprehensive analysis services for schema introspection and optimization:

### SchemaDiffService
Analyzes differences between schema versions to understand impact and migration requirements.

**Key Features:**
- Detects added, modified, and removed fields
- Analyzes relationship changes
- Assesses migration impact and data loss risks
- Provides breaking change detection
- Generates comprehensive diff reports

**Methods:**
- `compareSchemas()` - Compare two schemas and detect differences
- `analyzeImpact()` - Assess migration impact and breaking changes
- `generateReport()` - Create detailed diff report with recommendations

The diff feeds the `AlterMigrationGenerator`, which turns two schema versions into an incremental
`Schema::table` migration (`GenerationService::generateAlterMigration()`). See
[Incremental (Alter) Migrations](ALTER_MIGRATIONS.md).

### SchemaOptimizationService
Provides multi-dimensional analysis and optimization recommendations for schemas.

**Analysis Dimensions:**
- **Performance** - Index recommendations, relationship optimization, N+1 query detection
- **Storage** - Field sizing, type efficiency, nullable optimization
- **Validation** - Redundant rules detection, missing validation identification
- **Maintenance** - Naming conventions, documentation coverage, complexity scoring
- **Security** - Sensitive data detection, protection recommendations

**Key Features:**
- Intelligent scoring system (0-100) across all dimensions
- Priority-based recommendations (Critical → Low)
- Health status classification (Excellent → Critical)
- Actionable implementation guidance with code examples

**Methods:**
- `analyzeSchema()` - Comprehensive multi-dimensional analysis
- `generateOptimizationReport()` - Detailed optimization recommendations
- `calculateHealthScore()` - Overall schema health assessment

## Schema Structure

### Core Schema Format
```yaml
core:
  model: User
  table: users
  fields:
    name:
      type: string
      nullable: false
      rules: ['required', 'string', 'max:255']
    email:
      type: string
      unique: true
      rules: ['required', 'email', 'unique:users']
  relations:
    posts:
      type: hasMany
      model: App\Models\Post
  options:
    timestamps: true
    soft_deletes: false
```

### Schema Version
The core section accepts an optional `version` key (`major`, `major.minor` or
`major.minor.patch`):

```yaml
core:
  model: User
  version: "1.2.0"
  table: users
```

The version is validated when the schema is read (an invalid value throws a `SchemaException`),
normalized to `major.minor.patch` and exposed as `ModelSchema::$version`, together with
`hasVersion()`, `compareVersion()`, `isNewerThan()` and `isOlderThan()`. `SchemaDiffService`
reports version changes in `schema_changes.version`. See [Schema Versioning](SCHEMA_VERSIONING.md).

### Extension Format
```yaml
# Extensions added by parent applications
turbomaker:
  views: ['index', 'create', 'edit', 'show']
  routes: ['web', 'api']
  controllers: ['UserController', 'ApiUserController']

arc:
  permissions: ['view', 'create', 'edit', 'delete']
  roles: ['admin', 'user']
  middleware: ['auth', 'verified']
```

## Fragment Output

### Fragment Structure
Each generator produces fragments with this pattern:
```json
{
  "generator_name": {
    "key1": "value1",
    "key2": "value2",
    "nested": {
      "data": "structure"
    }
  }
}
```

### Example Model Fragment
```json
{
  "model": {
    "class_name": "User",
    "table": "users",
    "namespace": "App\\Models",
    "fillable": ["name", "email"],
    "casts": {
      "email_verified_at": "timestamp"
    },
    "relations": {
      "posts": {
        "type": "hasMany",
        "model": "App\\Models\\Post"
      }
    },
    "options": {
      "timestamps": true,
      "soft_deletes": false
    }
  }
}
```

## Integration Workflow

### 1. Parent App Preparation
```php
// Parent app defines extension data
$extensionData = [
    'turbomaker' => [
        'views' => ['index', 'create', 'edit'],
        'routes' => ['web', 'api']
    ]
];
```

### 2. Complete YAML Generation
```php
// Generate complete YAML from stub
$completeYaml = $schemaService->generateCompleteYamlFromStub(
    'user.schema.stub',
    ['MODEL_NAME' => 'User', 'TABLE_NAME' => 'users'],
    $extensionData
);
```

### 3. Validation
```php
// Validate the complete YAML (focuses on core)
$errors = $schemaService->validateFromCompleteAppYaml($completeYaml);
if (!empty($errors)) {
    throw new ValidationException($errors);
}
```

### 4. Fragment Extraction
```php
// Extract all generation fragments
$data = $schemaService->getGenerationDataFromCompleteYaml($completeYaml);

// Access individual fragments
$modelFragment = json_decode($data['generation_data']['model']['json'], true);
$migrationFragment = json_decode($data['generation_data']['migration']['json'], true);
```

### 5. Parent App Integration
```php
// Parent app uses fragments in its templates
$parentAppGenerator->generateModelFile($modelFragment);
$parentAppGenerator->generateMigrationFile($migrationFragment);
// ... etc for all generators
```

## Field Type Plugin System

The package features an extensible plugin system for creating custom field types beyond the built-in ones.

### Plugin Architecture

```
FieldTypePluginManager
├─ Plugin Registration
├─ Auto-Discovery
├─ Dependency Management
└─ Metadata Handling

FieldTypePlugin (Abstract Base)
├─ Configuration Validation
├─ Value Transformation  
├─ Migration Generation
└─ Validation Rules
```

### Plugin Manager

The `FieldTypePluginManager` handles the complete lifecycle of field type plugins:

- **Registration**: Manual and automatic plugin registration
- **Discovery**: Auto-discovery using configurable patterns
- **Validation**: Plugin dependency and configuration validation
- **Metadata**: Plugin metadata management and caching

### Creating Plugins

Custom field type plugins extend the `FieldTypePlugin` abstract class:

```php
use Grazulex\LaravelModelschema\Support\FieldTypePlugin;

class CustomFieldTypePlugin extends FieldTypePlugin
{
    public function getType(): string
    {
        return 'custom_type';
    }

    public function validateConfig(array $config): array
    {
        // Custom validation logic
        return $errors;
    }

    public function transformValue($value, array $config)
    {
        // Value transformation logic
        return $transformedValue;
    }
}
```

### Integration with Core System

Plugins integrate seamlessly with the existing field type system:

1. **Registration**: Plugins are registered with the `FieldTypeRegistry`
2. **Discovery**: Automatic discovery using namespace patterns
3. **Validation**: Full integration with schema validation
4. **Generation**: Automatic inclusion in all generators

### Custom Attributes System ✨

The plugin system now supports sophisticated custom attributes beyond Laravel's standard field attributes:

#### Key Features
- **Type Validation**: Strict type checking (string, int, boolean, array, etc.)
- **Constraints**: Min/max values, required fields, enum restrictions
- **Default Values**: Automatic application of default values
- **Custom Validators**: Callback functions for complex validation logic
- **Integration**: Seamless merge with Laravel standard attributes

#### Example Implementation
```php
class UrlFieldTypePlugin extends FieldTypePlugin
{
    public function __construct()
    {
        $this->customAttributes = ['schemes', 'verify_ssl', 'timeout'];
        
        $this->customAttributeConfig = [
            'schemes' => [
                'type' => 'array',
                'enum' => ['http', 'https', 'ftp'],
                'default' => ['http', 'https']
            ],
            'timeout' => [
                'type' => 'integer',
                'min' => 1,
                'max' => 300,
                'default' => 30
            ]
        ];
    }
}
```

#### Usage in Schemas
```yaml
fields:
  website:
    type: url
    schemes: ['https']
    verify_ssl: true
    timeout: 45
```

**See [Field Type Plugins Documentation](FIELD_TYPE_PLUGINS.md) for complete implementation guide.**

## Stub System

### Schema Stubs
Base schema templates for different use cases:
- `basic.schema.stub` - Basic model schema
- `blog.schema.stub` - Blog-related schemas
- `user.schema.stub` - User management schemas

### Generator Stubs
Template fragments for each generator:
- `generators/model.json.stub`
- `generators/migration.yaml.stub`
- `generators/requests.json.stub`
- etc.

## Extension Points

### Custom Field Types
```php
class CustomFieldType extends AbstractFieldType
{
    public function getType(): string
    {
        return 'custom';
    }

    public function getMigrationMethod(): string
    {
        return 'string';
    }

    public function getCastType(): ?string
    {
        return 'string';
    }
}
```

### Custom Generators
```php
class CustomGenerator extends AbstractGenerator
{
    public function getGeneratorName(): string
    {
        return 'custom';
    }

    public function getAvailableFormats(): array
    {
        return ['json', 'yaml'];
    }

    protected function generateFormat(ModelSchema $schema, string $format, array $options): string
    {
        // Implementation
    }
}
```

## Testing Strategy

### Unit Tests
- Individual service methods
- Generator output validation
- Schema parsing and validation
- Error handling

### Integration Tests
- Complete workflow testing
- Fragment integration
- Parent app simulation
- Performance testing

### Test Coverage
- 151 tests with 743 assertions
- Full coverage of all public APIs
- Error scenarios and edge cases
- Cross-generator consistency

## Performance Considerations

### Caching
- Parsed schemas can be cached
- Generated fragments are stateless
- Validation results are cacheable

### Memory Management
- Lazy loading of generators
- Efficient YAML parsing with Symfony YAML
- Minimal object creation

### Scalability
- Stateless design allows horizontal scaling
- Fragment-based architecture reduces memory footprint
- Async processing compatibility

## Security Considerations

### Input Validation
- Strict YAML schema validation
- SQL injection prevention in migration fragments
- XSS prevention in resource fragments

### File System Security
- Stub file validation
- Path traversal prevention
- Temporary file cleanup

### Data Sanitization
- Field name sanitization
- Class name validation
- Namespace validation

## Future Enhancements

### Planned Features
- Additional generators (Controller, Test, etc.)
- Enhanced validation rules
- Custom stub locations
- Plugin system for generators

### Extension Possibilities
- GraphQL schema generation
- OpenAPI specification generation
- Visual schema editor integration

Database reverse engineering is available through `SchemaImportService` (see [Database Import](SCHEMA_IMPORT.md)).
