<?php

declare(strict_types=1);

namespace SiroSoft\McpServer\Tool;

use SiroSoft\McpServer\Security\PathValidator;

/**
 * scaffold_migration — Generate a database migration file.
 *
 * @package SiroSoft\McpServer\Tool
 */
final class ScaffoldMigration implements ToolInterface
{
    private PathValidator $pathValidator;
    private string $basePath;

    /** @var array<string, string> Column type definitions */
    private const COLUMN_TYPES = [
        'id'       => "\$table->id();",
        'string'   => "\$table->string('{name}')",
        'text'     => "\$table->text('{name}')",
        'integer'  => "\$table->integer('{name}')",
        'bigint'   => "\$table->bigint('{name}')",
        'float'    => "\$table->float('{name}')",
        'boolean'  => "\$table->boolean('{name}')",
        'date'     => "\$table->date('{name}')",
        'datetime' => "\$table->datetime('{name}')",
        'json'     => "\$table->json('{name}')",
        'decimal'  => "\$table->decimal('{name}', {precision}, {scale})",
    ];

    /** @var list<string> Allowed ON DELETE / ON UPDATE actions for foreign keys. */
    private const FOREIGN_KEY_ACTIONS = ['cascade', 'set null', 'restrict', 'no action'];

    /** Identifier regex: [A-Za-z_][A-Za-z0-9_]* — enforced before any value is interpolated into generated PHP. */
    private const IDENTIFIER_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, '\\/');
        $this->pathValidator = new PathValidator($this->basePath);
    }

    public function getName(): string
    {
        return 'scaffold_migration';
    }

    public function getDescription(): string
    {
        return 'Generate a database migration file with schema columns, indexes, and foreign keys.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => [
                    'type' => 'string',
                    'description' => 'Migration name (e.g. create_users_table, add_email_to_users)',
                ],
                'table' => [
                    'type' => 'string',
                    'description' => 'Target table name',
                ],
                'action' => [
                    'type' => 'string',
                    'description' => 'Migration action: create, alter, drop',
                    'enum' => ['create', 'alter', 'drop'],
                    'default' => 'create',
                ],
                'columns' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'type' => ['type' => 'string', 'enum' => array_keys(self::COLUMN_TYPES)],
                            'nullable' => ['type' => 'boolean', 'default' => false],
                            'default' => ['type' => 'string'],
                            'unique' => ['type' => 'boolean', 'default' => false],
                            'precision' => ['type' => 'integer'],
                            'scale' => ['type' => 'integer'],
                        ],
                    ],
                    'description' => 'Column definitions',
                ],
                'foreign_keys' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'column' => ['type' => 'string'],
                            'references' => ['type' => 'string'],
                            'on' => ['type' => 'string'],
                            'onDelete' => ['type' => 'string'],
                        ],
                    ],
                ],
                'timestamps' => [
                    'type' => 'boolean',
                    'description' => 'Add created_at / updated_at columns',
                    'default' => true,
                ],
                'soft_deletes' => [
                    'type' => 'boolean',
                    'description' => 'Add deleted_at column',
                    'default' => false,
                ],
            ],
            'required' => ['name', 'table'],
        ];
    }

    public function execute(array $arguments): string
    {
        $name = $arguments['name'] ?? '';
        $table = $arguments['table'] ?? '';
        $action = is_string($arguments['action'] ?? null) ? $arguments['action'] : 'create';
        /** @var array<int, array{name?: string, type?: string, nullable?: bool, default?: string|null, unique?: bool, precision?: int, scale?: int}> $columns */
        $columns = is_array($arguments['columns'] ?? null) ? $arguments['columns'] : [];
        /** @var array<int, array{column?: string, references?: string, on?: string, onDelete?: string}> $foreignKeys */
        $foreignKeys = is_array($arguments['foreign_keys'] ?? null) ? $arguments['foreign_keys'] : [];
        $timestamps = is_bool($arguments['timestamps'] ?? null) ? $arguments['timestamps'] : true;
        $softDeletes = is_bool($arguments['soft_deletes'] ?? null) ? $arguments['soft_deletes'] : false;

        if (!is_string($name) || trim($name) === '') {
            return 'Error: name parameter is required.';
        }
        if (!is_string($table) || trim($table) === '') {
            return 'Error: table parameter is required.';
        }
        if (!preg_match(self::IDENTIFIER_PATTERN, $table)) {
            return "Error: Invalid table name '{$table}'. Use letters, digits and underscores, starting with a letter or underscore.";
        }

        $validationError = $this->validateColumns($columns, $foreignKeys);
        if ($validationError !== null) {
            return $validationError;
        }

        $filename = date('Y_m_d_His') . '_' . $this->sanitizeName($name) . '.php';
        $path = $this->basePath . '/database/migrations/' . $filename;

        // Validate the destination before creating any directory (S11).
        try {
            $this->pathValidator->resolve('database/migrations/' . $filename);
        } catch (\RuntimeException $e) {
            return "Error: {$e->getMessage()}";
        }

        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }

        $content = $this->generateMigration($name, $table, $action, $columns, $foreignKeys, $timestamps, $softDeletes);

        $bytesWritten = @file_put_contents($path, $content);
        if ($bytesWritten === false) {
            return "Error: Failed to write migration file.";
        }

        return "OK: Generated database/migrations/{$filename} ({$bytesWritten} bytes)";
    }

    /**
     * Validate every value that will be interpolated into generated PHP:
     * column/table identifiers must match the identifier regex and column
     * types must be allowlisted; foreign-key identifiers and actions too.
     *
     * @param array<int, array{name?: string, type?: string, nullable?: bool, default?: string|null, unique?: bool, precision?: int, scale?: int}> $columns
     * @param array<int, array{column?: string, references?: string, on?: string, onDelete?: string}> $foreignKeys
     */
    private function validateColumns(array $columns, array $foreignKeys): ?string
    {
        foreach ($columns as $col) {
            $colName = $col['name'] ?? '';
            $type = $col['type'] ?? 'string';

            if ($colName !== '' && !preg_match(self::IDENTIFIER_PATTERN, $colName)) {
                return "Error: Invalid column name '{$colName}'. Use letters, digits and underscores, starting with a letter or underscore.";
            }
            if (!isset(self::COLUMN_TYPES[$type])) {
                return "Error: Unknown column type '{$type}'. Allowed: " . implode(', ', array_keys(self::COLUMN_TYPES)) . '.';
            }
            $default = $col['default'] ?? null;
            if ($default !== null && str_contains($default, "'")) {
                return 'Error: Column default value must not contain a single quote.';
            }
        }

        foreach ($foreignKeys as $fk) {
            foreach (['column' => $fk['column'] ?? '', 'references' => $fk['references'] ?? 'id', 'on' => $fk['on'] ?? ''] as $field => $value) {
                if ($value !== '' && !preg_match(self::IDENTIFIER_PATTERN, $value)) {
                    return "Error: Invalid foreign key {$field} '{$value}'. Use letters, digits and underscores, starting with a letter or underscore.";
                }
            }
            $onDelete = strtolower($fk['onDelete'] ?? 'cascade');
            if (!in_array($onDelete, self::FOREIGN_KEY_ACTIONS, true)) {
                return "Error: Invalid onDelete action '{$onDelete}'. Allowed: " . implode(', ', self::FOREIGN_KEY_ACTIONS) . '.';
            }
        }

        return null;
    }

    /**
     * @param array<int, array{name?: string, type?: string, nullable?: bool, default?: string|null, unique?: bool, precision?: int, scale?: int}> $columns
     * @param array<int, array{column?: string, references?: string, on?: string, onDelete?: string}> $foreignKeys
     */
    private function generateMigration(string $name, string $table, string $action, array $columns, array $foreignKeys, bool $timestamps, bool $softDeletes): string
    {
        if ($action === 'create') {
            $schemaCalls = $this->buildCreateSchema($table, $columns, $foreignKeys, $timestamps, $softDeletes);
        } elseif ($action === 'alter') {
            $schemaCalls = $this->buildAlterSchema($table, $columns, $foreignKeys, $timestamps, $softDeletes);
        } else {
            $schemaCalls = "        Schema::dropIfExists('{$table}');";
        }

        return <<<PHP
<?php

declare(strict_types=1);

use Siro\\Core\\Schema;
use Siro\\Core\\DB\\Blueprint;

/**
 * {$name}
 *
 * Auto-generated by Siro MCP Server
 */
return new class
{
    public function up(): void
    {
{$schemaCalls}
    }

    public function down(): void
    {
        // TODO: Define reverse migration
    }
};
PHP;
    }

    /**
     * @param array<int, array{name?: string, type?: string, nullable?: bool, default?: string|null, unique?: bool, precision?: int, scale?: int}> $columns
     * @param array<int, array{column?: string, references?: string, on?: string, onDelete?: string}> $foreignKeys
     */
    private function buildCreateSchema(string $table, array $columns, array $foreignKeys, bool $timestamps, bool $softDeletes): string
    {
        $lines = [];
        $lines[] = "        Schema::create('{$table}', function (Blueprint \$table) {";

        $hasId = false;
        foreach ($columns as $col) {
            $line = '            ' . $this->buildColumnLine($col);
            $lines[] = $line;
            if (($col['name'] ?? '') === 'id') {
                $hasId = true;
            }
        }

        if (!$hasId) {
            $lines[] = "            \$table->id();";
        }

        if ($timestamps) {
            $lines[] = "            \$table->timestamps();";
        }
        if ($softDeletes) {
            $lines[] = "            \$table->softDeletes();";
        }

        foreach ($foreignKeys as $fk) {
            $line = '            ' . $this->buildForeignKeyLine($fk);
            $lines[] = $line;
        }

        $lines[] = "        });";

        return implode("\n", $lines);
    }

    /**
     * @param array<int, array{name?: string, type?: string, nullable?: bool, default?: string|null, unique?: bool, precision?: int, scale?: int}> $columns
     * @param array<int, array{column?: string, references?: string, on?: string, onDelete?: string}> $foreignKeys
     */
    private function buildAlterSchema(string $table, array $columns, array $foreignKeys, bool $timestamps, bool $softDeletes): string
    {
        $lines = [];
        $lines[] = "        Schema::table('{$table}', function (Blueprint \$table) {";

        foreach ($columns as $col) {
            $line = '            ' . $this->buildColumnLine($col);
            $lines[] = $line;
        }

        if ($timestamps) {
            $lines[] = "            \$table->timestamps();";
        }
        if ($softDeletes) {
            $lines[] = "            \$table->softDeletes();";
        }

        foreach ($foreignKeys as $fk) {
            $line = '            ' . $this->buildForeignKeyLine($fk);
            $lines[] = $line;
        }

        $lines[] = "        });";

        return implode("\n", $lines);
    }

    /**
     * @param array{name?: string, type?: string, nullable?: bool, default?: string|null, unique?: bool, precision?: int, scale?: int} $col
     */
    private function buildColumnLine(array $col): string
    {
        $name = $col['name'] ?? '';
        $type = $col['type'] ?? 'string';
        $nullable = $col['nullable'] ?? false;
        $default = $col['default'] ?? null;
        $unique = $col['unique'] ?? false;

        if ($type === 'id' && $name === '') {
            return "\$table->id();";
        }

        if ($type === 'id') {
            return "\$table->id('{$name}');";
        }

        if (!isset(self::COLUMN_TYPES[$type])) {
            $type = 'string';
        }

        $template = self::COLUMN_TYPES[$type];
        $line = str_replace('{name}', $name, $template);
        $line = str_replace('{precision}', (string) ($col['precision'] ?? 10), $line);
        $line = str_replace('{scale}', (string) ($col['scale'] ?? 2), $line);

        if ($nullable) {
            $line .= '->nullable()';
        }
        if ($default !== null) {
            $line .= "->default('{$default}')";
        }
        if ($unique) {
            $line .= '->unique()';
        }

        return $line . ';';
    }

    /**
     * @param array{column?: string, references?: string, on?: string, onDelete?: string} $fk
     */
    private function buildForeignKeyLine(array $fk): string
    {
        $column = $fk['column'] ?? '';
        $references = $fk['references'] ?? 'id';
        $on = $fk['on'] ?? '';
        $onDelete = $fk['onDelete'] ?? 'cascade';

        return "\$table->foreign('{$column}')->references('{$references}')->on('{$on}')->onDelete('{$onDelete}');";
    }

    private function sanitizeName(string $name): string
    {
        $replaced = preg_replace('/[^a-z0-9_]+/', '_', $name);
        return strtolower($replaced ?? $name);
    }
}
