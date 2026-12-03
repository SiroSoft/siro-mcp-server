<?php

declare(strict_types=1);

namespace SiroSoft\McpServer\Security;

/**
 * Explicit operator approval for tools that can change project state.
 */
final class ApprovalPolicy
{
    private const TOKEN_ENV = 'SIRO_MCP_APPROVAL_TOKEN';

    /** @var array<string, true> */
    private const MUTATING_TOOLS = [
        'write_file' => true,
        'patch_file' => true,
        'scaffold_model' => true,
        'scaffold_controller' => true,
        'scaffold_migration' => true,
        'scaffold_resource' => true,
    ];

    /** @var list<string> CLI commands that mutate state and need approval. */
    private const APPROVAL_CLI_COMMANDS = [
        'migrate',
        'migrate:fresh',
        'migrate:rollback',
        'db:seed',
        // State-changing, not read-only (S7): config:clear drops the cached
        // config, env:cache rewrites the cached environment.
        'config:clear',
        'env:cache',
    ];

    /** @var list<string> Resource URIs that disclose secrets and need approval. */
    private const APPROVAL_RESOURCES = [
        'siro://app/config',
    ];

    /** @param array<string, mixed> $arguments */
    public function requiresApproval(string $toolName, array $arguments = []): bool
    {
        if (isset(self::MUTATING_TOOLS[$toolName])) {
            return true;
        }

        if ($toolName !== 'execute_cli') {
            return false;
        }

        $command = $arguments['command'] ?? '';
        if (!is_string($command)) {
            return false;
        }

        $name = preg_split('/\s+/', trim($command))[0] ?? '';

        // Every make:* command generates files — same approval bar as the
        // native scaffold_* tools (S1). A prefix match covers all 20
        // whitelisted make:* commands, present and future.
        if (str_starts_with($name, 'make:')) {
            return true;
        }

        return in_array($name, self::APPROVAL_CLI_COMMANDS, true);
    }

    /**
     * True when reading a resource discloses secrets and needs operator
     * approval (currently only siro://app/config).
     */
    public function requiresApprovalForResource(string $uri): bool
    {
        return in_array($uri, self::APPROVAL_RESOURCES, true);
    }

    /** @param array<string, mixed> $arguments */
    public function isApproved(array $arguments): bool
    {
        $configured = getenv(self::TOKEN_ENV);
        $provided = $arguments['approval_token'] ?? null;

        return is_string($configured)
            && $configured !== ''
            && is_string($provided)
            && $provided !== ''
            && hash_equals($configured, $provided);
    }

    /**
     * Remove the approval credential before handing arguments to a tool.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function stripApprovalToken(array $arguments): array
    {
        unset($arguments['approval_token']);
        /** @var array<string, mixed> $arguments */
        return $arguments;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function augmentSchema(string $toolName, array $schema): array
    {
        if (!isset(self::MUTATING_TOOLS[$toolName]) && $toolName !== 'execute_cli') {
            return $schema;
        }

        $properties = $schema['properties'] ?? [];
        if (!is_array($properties)) {
            $properties = [];
        }

        $properties['approval_token'] = [
            'type' => 'string',
            'description' => 'Operator approval token. Required for file changes, scaffolding, make:* and state-changing CLI commands.',
        ];
        $schema['properties'] = $properties;

        return $schema;
    }
}
