<?php

declare(strict_types=1);

namespace SiroSoft\McpServer\Security;

/**
 * Path traversal protection.
 *
 * Ensures all file operations are restricted to the project directory.
 *
 * @package SiroSoft\McpServer\Security
 */
final class PathValidator
{
    private string $projectRoot;

    /**
     * Path segments that are never writable/readable through MCP tools,
     * even though they sit inside the project root (S2): environment
     * files, the git directory, and vendored dependencies.
     */
    private const DENIED_SEGMENTS = ['.git'];

    public function __construct(string $projectRoot)
    {
        $resolvedRoot = realpath($projectRoot);
        $this->projectRoot = rtrim(str_replace('\\', '/', $resolvedRoot !== false ? $resolvedRoot : $projectRoot), '/');
    }

    /**
     * Validate and resolve a user-supplied path.
     *
     * @throws \RuntimeException if path is outside project root
     */
    public function resolve(string $userPath): string
    {
        // Normalize separators
        $userPath = str_replace('\\', '/', $userPath);

        // Remove any leading slashes
        $userPath = ltrim($userPath, '/');

        // Block path traversal patterns
        if (str_contains($userPath, '..')) {
            throw new \RuntimeException('Path traversal detected: ".." is not allowed');
        }

        // Sensitive paths inside the project root are off-limits (S2):
        // environment files (.env, .env.local, …), anything under .git/,
        // and anything under vendor/.
        $segments = explode('/', $userPath);
        foreach ($segments as $index => $segment) {
            if (in_array($segment, self::DENIED_SEGMENTS, true)) {
                throw new \RuntimeException("Access denied: '{$segment}' paths are not accessible via MCP");
            }
            if (str_starts_with($segment, '.env')) {
                throw new \RuntimeException("Access denied: '.env' files are not accessible via MCP");
            }
            if ($index === 0 && $segment === 'vendor') {
                throw new \RuntimeException("Access denied: 'vendor/' paths are not accessible via MCP");
            }
        }

        // Resolve to absolute path
        $fullPath = $this->projectRoot . '/' . $userPath;
        $realPath = realpath($fullPath);

        if ($realPath === false) {
            // Path doesn't exist yet (e.g. for write operations)
            // Still verify the parent directory is within project
            $dirName = dirname($fullPath);
            $realDir = realpath($dirName);
            if ($realDir === false || !$this->isWithinRoot($realDir)) {
                throw new \RuntimeException('Path traversal detected: parent directory outside project');
            }
            return str_replace('\\', '/', $fullPath);
        }

        $realPath = str_replace('\\', '/', $realPath);
        if (!$this->isWithinRoot($realPath)) {
            throw new \RuntimeException('Path traversal detected: resolved path outside project');
        }

        return $realPath;
    }

    private function isWithinRoot(string $path): bool
    {
        $root = str_replace('\\', '/', $this->projectRoot);
        $candidate = str_replace('\\', '/', $path);

        if (DIRECTORY_SEPARATOR === '\\') {
            $root = strtolower($root);
            $candidate = strtolower($candidate);
        }

        return $candidate === $root || str_starts_with($candidate, $root . '/');
    }

    /**
     * Quickly check if a path is within the project.
     */
    public function isWithinProject(string $path): bool
    {
        try {
            $this->resolve($path);
            return true;
        } catch (\RuntimeException) {
            return false;
        }
    }
}
