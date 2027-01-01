<?php

declare(strict_types=1);

namespace SiroSoft\McpServer\Resource;

use SiroSoft\McpServer\Security\SecretRedactor;

/**
 * siro://debug/* resources — debugging and tracing.
 *
 * Reads Siro trace files from the core Logger layout:
 * storage/logs/traces/YYYY/MM/DD/<hash-prefix>/trace-*.json
 * (date + hash-prefix partitioned; see siro-core docs/LOGGER.md).
 * The pre-core flat layout storage/framework/traces/*.json is still
 * read as a fallback so older apps keep working.
 *
 * @package SiroSoft\McpServer\Resource
 */
final class DebugResource implements ResourceInterface
{
    /** Bytes read from the tail of an error log (it rotates at 50MB). */
    private const ERROR_TAIL_BYTES = 65536;

    private string $basePath;

    /** @var array<string, string> */
    private const RESOURCES = [
        'siro://debug/traces/latest' => 'Latest request trace',
        'siro://debug/errors/latest' => 'Latest application error',
    ];

    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, '\\/');
    }

    public function getUriPrefix(): string
    {
        return 'siro://debug/';
    }

    public function listResources(): array
    {
        foreach ($this->traceDirs() as $traceDir) {
            if (is_dir($traceDir)) {
                return self::RESOURCES;
            }
        }

        return [
            'siro://debug/errors/latest' => 'Latest application error',
        ];
    }

    public function readResource(string $uri): ?array
    {
        return match ($uri) {
            'siro://debug/traces/latest' => $this->getLatestTrace(),
            'siro://debug/errors/latest' => $this->getLatestError(),
            default => null,
        };
    }

    /**
     * Trace directories in priority order: core Logger layout first,
     * legacy flat layout second.
     *
     * @return list<string>
     */
    private function traceDirs(): array
    {
        return [
            $this->basePath . '/storage/logs/traces',
            $this->basePath . '/storage/framework/traces',
        ];
    }

    /**
     * Newest trace file across all trace directories, or null.
     *
     * Core partitions traces by date and hash prefix, so this walks
     * recursively but keeps only the newest candidate (bounded memory,
     * same approach as core's findRecentTraceFiles) instead of
     * materialising and sorting the whole trace tree.
     */
    private function newestTraceFile(): ?string
    {
        $newest = null;
        $newestMtime = -1;

        foreach ($this->traceDirs() as $traceDir) {
            if (!is_dir($traceDir)) {
                continue;
            }

            try {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($traceDir, \RecursiveDirectoryIterator::SKIP_DOTS)
                );
                foreach ($iterator as $entry) {
                    /** @var \SplFileInfo $entry */
                    if (!$entry->isFile() || $entry->getExtension() !== 'json') {
                        continue;
                    }
                    $mtime = $entry->getMTime();
                    if ($mtime === false) {
                        $mtime = 0;
                    }
                    $path = $entry->getPathname();
                    if ($mtime > $newestMtime || ($mtime === $newestMtime && $newest !== null && $path > $newest)) {
                        $newest = $path;
                        $newestMtime = $mtime;
                    }
                }
            } catch (\UnexpectedValueException) {
                // Unreadable subdirectory: skip it, other partitions may read.
                continue;
            }
        }

        return $newest;
    }

    /**
     * @return array{text: string}
     */
    private function getLatestTrace(): array
    {
        $text = "=== Latest Request Trace ===\n\n";

        $hasTraceDir = false;
        foreach ($this->traceDirs() as $traceDir) {
            if (is_dir($traceDir)) {
                $hasTraceDir = true;
                break;
            }
        }

        if (!$hasTraceDir) {
            $text .= "No trace directory found. Traces are stored in storage/logs/traces/.\n";
            $text .= "To enable tracing, set TRACE_ENABLED=true (production) or APP_DEBUG=true (local).\n";
            return ['text' => $text];
        }

        $latest = $this->newestTraceFile();
        if ($latest === null) {
            $text .= "No trace files found.\n";
            return ['text' => $text];
        }

        $content = file_get_contents($latest);
        if ($content === false) {
            $text .= "Error reading trace file: " . basename($latest) . "\n";
            return ['text' => $text];
        }

        $data = json_decode($content, true);
        if (!is_array($data)) {
            $text .= "Invalid trace file format.\n";
            return ['text' => $text];
        }

        /** @var array<string, mixed> $data */
        $text .= "Trace File: " . basename($latest) . "\n";

        $mtime = filemtime($latest);
        if ($mtime !== false) {
            $text .= "Time: " . date('Y-m-d H:i:s', $mtime) . "\n\n";
        } else {
            $text .= "Time: unknown\n\n";
        }

        // Format trace data. Core writes status as int and time_ms as
        // float milliseconds; the legacy flat layout used a string
        // status and duration in seconds.
        $text .= "--- Request ---\n";
        $text .= "Method: " . (is_string($data['method'] ?? null) ? $data['method'] : 'N/A') . "\n";
        $text .= "Path: " . (is_string($data['path'] ?? null) ? $data['path'] : 'N/A') . "\n";
        $status = $data['status'] ?? null;
        $text .= "Status: " . (is_numeric($status) ? (string) (int) $status : 'N/A') . "\n";

        if (isset($data['time_ms']) && is_numeric($data['time_ms'])) {
            $text .= "Duration: " . round(floatval($data['time_ms']), 2) . "ms\n";
        } elseif (isset($data['duration']) && is_numeric($data['duration'])) {
            $text .= "Duration: " . round(floatval($data['duration']) * 1000, 2) . "ms\n";
        }

        // Core records failures as exception {class, message}; the
        // legacy layout used error {message, file, line, trace}.
        $failure = null;
        if (isset($data['exception']) && is_array($data['exception'])) {
            $failure = $data['exception'];
        } elseif (isset($data['error']) && is_array($data['error'])) {
            $failure = $data['error'];
        }

        if ($failure !== null) {
            /** @var array<string, mixed> $failure */
            $text .= "\n--- Error ---\n";
            if (isset($failure['class']) && is_string($failure['class']) && $failure['class'] !== '') {
                $text .= "Class: " . $failure['class'] . "\n";
            }
            $text .= "Message: " . (is_string($failure['message'] ?? null) ? $failure['message'] : 'N/A') . "\n";
            if (isset($failure['file']) && is_string($failure['file']) && $failure['file'] !== '') {
                $text .= "File: " . $failure['file'] . "\n";
            }
            if (isset($failure['line']) && (is_string($failure['line']) || is_int($failure['line']))) {
                $text .= "Line: " . $failure['line'] . "\n";
            }
            if (isset($failure['trace']) && is_string($failure['trace']) && $failure['trace'] !== '') {
                $text .= "Stack Trace:\n" . $failure['trace'] . "\n";
            }
        }

        return ['text' => SecretRedactor::redactText($text)];
    }

    /**
     * @return array{text: string}
     */
    private function getLatestError(): array
    {
        $logDir = $this->basePath . '/storage/logs';
        $text = "=== Latest Error ===\n\n";

        if (!is_dir($logDir)) {
            $text .= "No log directory found.\n";
            return ['text' => $text];
        }

        // Core Logger layout: cumulative storage/logs/main/error.log
        // plus month-partitioned storage/logs/daily/YYYY-MM/error-*.log.
        // The legacy flat storage/logs/*.log layout is the fallback.
        $candidates = [];
        $mainError = $logDir . '/main/error.log';
        if (is_file($mainError)) {
            $candidates[] = $mainError;
        }
        $daily = glob($logDir . '/daily/*/error-*.log');
        if ($daily !== false) {
            $candidates = array_merge($candidates, $daily);
        }
        if ($candidates === []) {
            $flat = glob($logDir . '/*error*');
            if ($flat === false || $flat === []) {
                $flat = glob($logDir . '/*.log');
            }
            if ($flat !== false) {
                $candidates = array_values(array_filter($flat, 'is_file'));
            }
        }

        if ($candidates === []) {
            $text .= "No log files found.\n";
            return ['text' => $text];
        }

        $latest = $candidates[0];
        $latestMtime = -1;
        foreach ($candidates as $candidate) {
            $mtime = filemtime($candidate);
            if ($mtime === false) {
                $mtime = 0;
            }
            if ($mtime > $latestMtime) {
                $latest = $candidate;
                $latestMtime = $mtime;
            }
        }

        $content = $this->readTail($latest, self::ERROR_TAIL_BYTES);
        if ($content === null) {
            $text .= "Error reading log file.\n";
            return ['text' => $text];
        }

        // Get last 50 lines (most recent errors)
        $lines = explode("\n", $content);
        $lines = array_slice($lines, -50);
        $text .= "Log File: " . basename($latest) . "\n";
        $text .= "Last " . count($lines) . " lines:\n\n";
        $text .= implode("\n", $lines);

        // Logs and stack traces can carry credentials (tokens in URLs,
        // secrets in context dumps) — redact like the audit logger (S4).
        return ['text' => SecretRedactor::redactText($text)];
    }

    /**
     * Read at most the last $bytes of a file, or null on failure.
     * Error logs rotate at 50MB; never load one whole for 50 lines.
     */
    private function readTail(string $path, int $bytes): ?string
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }

        try {
            $size = filesize($path);
            if ($size !== false && $size > $bytes) {
                if (fseek($handle, $size - $bytes) !== 0) {
                    return null;
                }
            }
            $content = stream_get_contents($handle);
            return $content === false ? null : $content;
        } finally {
            fclose($handle);
        }
    }
}
