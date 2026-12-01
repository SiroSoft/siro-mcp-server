<?php

declare(strict_types=1);

namespace SiroSoft\McpServer\Tool;

use SiroSoft\McpServer\Security\PathValidator;

/**
 * scaffold_model — Generate a model class.
 *
 * @package SiroSoft\McpServer\Tool
 */
final class ScaffoldModel implements ToolInterface
{
    private PathValidator $pathValidator;
    private string $basePath;

    /** Identifier regex: [A-Za-z_][A-Za-z0-9_]* — enforced before any value is interpolated into generated PHP. */
    private const IDENTIFIER_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /** @var list<string> Allowlisted cast types for generated models. */
    private const CAST_TYPES = [
        'int', 'integer', 'float', 'double', 'string', 'bool', 'boolean',
        'array', 'object', 'collection', 'datetime', 'date', 'timestamp',
        'decimal', 'json', 'encrypted', 'hashed',
    ];

    /** @var list<string> Allowlisted relation types. */
    private const RELATION_TYPES = ['hasMany', 'belongsTo', 'belongsToMany', 'hasOne'];

    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, '\\/');
        $this->pathValidator = new PathValidator($this->basePath);
    }

    public function getName(): string
    {
        return 'scaffold_model';
    }

    public function getDescription(): string
    {
        return 'Generate a Siro model class with table, fillable, casts, and optional relations.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => [
                    'type' => 'string',
                    'description' => 'Model name (e.g. Product, User)',
                ],
                'table' => [
                    'type' => 'string',
                    'description' => 'Table name (auto-derived from name if not provided)',
                ],
                'fillable' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Fillable columns',
                ],
                'casts' => [
                    'type' => 'object',
                    'description' => 'Cast definitions (e.g. {"price": "float", "is_active": "bool"})',
                ],
                'relations' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'type' => ['type' => 'string', 'enum' => ['hasMany', 'belongsTo', 'belongsToMany', 'hasOne']],
                            'target' => ['type' => 'string', 'description' => 'Related model class'],
                            'method' => ['type' => 'string', 'description' => 'Relation method name (auto from target if not set)'],
                        ],
                    ],
                    'description' => 'Model relations',
                ],
                'soft_deletes' => [
                    'type' => 'boolean',
                    'description' => 'Enable soft deletes',
                    'default' => false,
                ],
            ],
            'required' => ['name'],
        ];
    }

    public function execute(array $arguments): string
    {
        $name = $arguments['name'] ?? '';
        if (!is_string($name) || trim($name) === '') {
            return 'Error: name parameter is required.';
        }

        $name = $this->studly(trim($name));
        $tableRaw = $arguments['table'] ?? null;
        $table = is_string($tableRaw) ? $tableRaw : $this->tableize($name);
        /** @var array<int, string> $fillable */
        $fillable = is_array($arguments['fillable'] ?? null) ? $arguments['fillable'] : [];
        /** @var array<string, string> $casts */
        $casts = is_array($arguments['casts'] ?? null) ? $arguments['casts'] : [];
        /** @var array<int, array{type?: string, target?: string, method?: string}> $relations */
        $relations = is_array($arguments['relations'] ?? null) ? $arguments['relations'] : [];
        $softDeletes = is_bool($arguments['soft_deletes'] ?? null) ? $arguments['soft_deletes'] : false;

        $validationError = $this->validateInputs($name, $table, $fillable, $casts, $relations);
        if ($validationError !== null) {
            return $validationError;
        }

        $path = $this->basePath . '/app/Models/' . $name . '.php';

        // Validate the destination before creating any directory (S11).
        try {
            $this->pathValidator->resolve('app/Models/' . $name . '.php');
        } catch (\RuntimeException $e) {
            return "Error: {$e->getMessage()}";
        }

        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }

        $content = $this->generateModel($name, $table, $fillable, $casts, $relations, $softDeletes);

        $bytesWritten = @file_put_contents($path, $content);
        if ($bytesWritten === false) {
            return "Error: Failed to write model file.";
        }

        return "OK: Generated app/Models/{$name}.php ({$bytesWritten} bytes)";
    }

    /**
     * Validate every value that will be interpolated into generated PHP:
     * class/table/column identifiers must match the identifier regex,
     * cast types and relation types must be allowlisted.
     *
     * @param array<int, mixed> $fillable
     * @param array<string, mixed> $casts
     * @param array<int, array{type?: string, target?: string, method?: string}> $relations
     */
    private function validateInputs(string $name, string $table, array $fillable, array $casts, array $relations): ?string
    {
        if (!preg_match(self::IDENTIFIER_PATTERN, $name)) {
            return "Error: Invalid model name '{$name}'. Use letters, digits and underscores, starting with a letter or underscore.";
        }
        if (!preg_match(self::IDENTIFIER_PATTERN, $table)) {
            return "Error: Invalid table name '{$table}'. Use letters, digits and underscores, starting with a letter or underscore.";
        }

        foreach ($fillable as $column) {
            if (!is_string($column) || !preg_match(self::IDENTIFIER_PATTERN, $column)) {
                $shown = is_string($column) ? $column : gettype($column);
                return "Error: Invalid fillable column '{$shown}'. Use letters, digits and underscores, starting with a letter or underscore.";
            }
        }

        foreach ($casts as $key => $type) {
            if (!preg_match(self::IDENTIFIER_PATTERN, $key)) {
                return "Error: Invalid cast key '{$key}'. Use letters, digits and underscores, starting with a letter or underscore.";
            }
            if (!is_string($type)) {
                return 'Error: Cast type must be a string.';
            }
            // Allow "decimal:2" style precision suffixes.
            $baseType = explode(':', $type)[0];
            if (!in_array(strtolower($baseType), self::CAST_TYPES, true)) {
                return "Error: Unknown cast type '{$type}'. Allowed: " . implode(', ', self::CAST_TYPES) . '.';
            }
        }

        foreach ($relations as $rel) {
            $relType = $rel['type'] ?? 'hasMany';
            if (!in_array($relType, self::RELATION_TYPES, true)) {
                return "Error: Unknown relation type '{$relType}'. Allowed: " . implode(', ', self::RELATION_TYPES) . '.';
            }
            $relTarget = $rel['target'] ?? 'RelatedModel';
            $targetClass = basename(str_replace('\\', '/', $relTarget));
            if (!preg_match(self::IDENTIFIER_PATTERN, $targetClass)) {
                return "Error: Invalid relation target '{$relTarget}'. Use a valid class name.";
            }
            $relMethod = $rel['method'] ?? lcfirst($targetClass);
            if (!preg_match(self::IDENTIFIER_PATTERN, $relMethod)) {
                return "Error: Invalid relation method '{$relMethod}'. Use letters, digits and underscores, starting with a letter or underscore.";
            }
        }

        return null;
    }

    /**
     * @param array<int, string> $fillable
     * @param array<string, string> $casts
     * @param array<int, array{type?: string, target?: string, method?: string}> $relations
     */
    private function generateModel(string $name, string $table, array $fillable, array $casts, array $relations, bool $softDeletes): string
    {
        $fillableStr = $fillable !== [] ? "\n        '" . implode("',\n        '", $fillable) . "',\n    " : '';
        $castsStr = '';
        $uses = ['Siro\\Core\\Model'];
        $traits = '';

        if ($softDeletes) {
            $uses[] = 'Siro\\Core\\DB\\SoftDeletes';
            $traits = "\n    use SoftDeletes;\n";
        }

        foreach ($casts as $key => $type) {
            $castsStr .= "\n        '{$key}' => '{$type}',";
        }

        $relationsStr = '';
        foreach ($relations as $rel) {
            $relType = $rel['type'] ?? 'hasMany';
            $relTarget = $rel['target'] ?? 'RelatedModel';
            $relMethod = $rel['method'] ?? lcfirst(basename(str_replace('\\', '/', $relTarget)));

            $relationsStr .= <<<PHP


    public function {$relMethod}(): \\Siro\\Core\\DB\\Relations\\{$this->studly($relType)}
    {
        return \$this->{$relType}({$relTarget}::class);
    }
PHP;
        }

        $usesStr = implode(";\nuse ", $uses);

        return <<<PHP
<?php

declare(strict_types=1);

namespace App\Models;

use {$usesStr};

final class {$name} extends Model
{{$traits}
    protected string \$table = '{$table}';

    /** @var array<int, string> */
    protected array \$fillable = [{$fillableStr}];

    /** @var array<string, string> */
    protected array \$casts = [{$castsStr}
    ];

    /** @var array<int, string> */
    protected array \$hidden = [];{$relationsStr}
}
PHP;
    }

    private function studly(string $value): string
    {
        return str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $value)));
    }

    private function tableize(string $value): string
    {
        $replaced = preg_replace('/(?<!^)[A-Z]/', '_$0', $value);
        return strtolower($replaced ?? $value) . 's';
    }
}
