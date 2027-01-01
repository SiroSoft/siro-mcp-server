<?php

declare(strict_types=1);

namespace SiroSoft\McpServer\Tests\Unit\Resource;

use PHPUnit\Framework\TestCase;
use SiroSoft\McpServer\Resource\DebugResource;

final class DebugResourceTest extends TestCase
{
    private string $basePath;
    private DebugResource $resource;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/mcp-dr-' . uniqid();
        $this->resource = new DebugResource($this->basePath);
    }

    protected function tearDown(): void
    {
        $this->rmdir($this->basePath);
    }

    private function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = array_diff(scandir($dir) ?: [], ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->rmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    public function test_uri_prefix(): void
    {
        $this->assertEquals('siro://debug/', $this->resource->getUriPrefix());
    }

    public function test_lists_errors_only_when_no_traces(): void
    {
        $resources = $this->resource->listResources();
        $this->assertArrayNotHasKey('siro://debug/traces/latest', $resources);
        $this->assertArrayHasKey('siro://debug/errors/latest', $resources);
    }

    public function test_lists_traces_when_trace_dir_exists(): void
    {
        @mkdir($this->basePath . '/storage/framework/traces', 0777, true);
        $resources = $this->resource->listResources();
        $this->assertArrayHasKey('siro://debug/traces/latest', $resources);
    }

    public function test_read_unknown_uri_returns_null(): void
    {
        $this->assertNull($this->resource->readResource('siro://debug/unknown'));
    }

    public function test_read_traces_when_no_trace_dir(): void
    {
        $result = $this->resource->readResource('siro://debug/traces/latest');
        $this->assertNotNull($result);
        $this->assertStringContainsString('No trace directory', $result['text']);
    }

    public function test_read_errors_when_no_log_dir(): void
    {
        $result = $this->resource->readResource('siro://debug/errors/latest');
        $this->assertNotNull($result);
        $this->assertStringContainsString('No log directory', $result['text']);
    }

    public function test_read_latest_trace_from_file(): void
    {
        $traceDir = $this->basePath . '/storage/framework/traces';
        @mkdir($traceDir, 0777, true);
        file_put_contents($traceDir . '/trace-001.json', json_encode([
            'method' => 'GET',
            'path' => '/api/test',
            'status' => '200',
            'duration' => 0.05,
        ]));

        $result = $this->resource->readResource('siro://debug/traces/latest');
        $this->assertNotNull($result);
        $this->assertStringContainsString('GET', $result['text']);
        $this->assertStringContainsString('/api/test', $result['text']);
    }

    public function test_read_latest_error_from_log(): void
    {
        $logDir = $this->basePath . '/storage/logs';
        @mkdir($logDir, 0777, true);
        file_put_contents($logDir . '/error.log', '[2026-01-01] CRITICAL: Something broke');

        $result = $this->resource->readResource('siro://debug/errors/latest');
        $this->assertNotNull($result);
        $this->assertStringContainsString('CRITICAL', $result['text']);
    }

    public function test_read_latest_error_redacts_secrets(): void
    {
        $logDir = $this->basePath . '/storage/logs';
        @mkdir($logDir, 0777, true);
        file_put_contents(
            $logDir . '/error.log',
            "[2026-01-01] ERROR: upstream failed api_key=sk-live-abc123 token=tok-xyz\n[2026-01-01] ERROR: Authorization: Bearer bearer-secret-123\n"
        );

        $result = $this->resource->readResource('siro://debug/errors/latest');
        $this->assertNotNull($result);
        $this->assertStringNotContainsString('sk-live-abc123', $result['text']);
        $this->assertStringNotContainsString('tok-xyz', $result['text']);
        $this->assertStringNotContainsString('bearer-secret-123', $result['text']);
        $this->assertStringContainsString('[REDACTED]', $result['text']);
    }

    public function test_read_latest_trace_redacts_secrets(): void
    {
        $traceDir = $this->basePath . '/storage/framework/traces';
        @mkdir($traceDir, 0777, true);
        file_put_contents($traceDir . '/trace-001.json', json_encode([
            'method' => 'GET',
            'path' => '/api/test?api_key=sk-trace-secret',
            'status' => '500',
            'duration' => 0.05,
            'error' => ['message' => 'DB password=hunter2 failed', 'trace' => ''],
        ]));

        $result = $this->resource->readResource('siro://debug/traces/latest');
        $this->assertNotNull($result);
        $this->assertStringNotContainsString('sk-trace-secret', $result['text']);
        $this->assertStringNotContainsString('hunter2', $result['text']);
    }

    public function test_lists_traces_when_core_trace_dir_exists(): void
    {
        @mkdir($this->basePath . '/storage/logs/traces', 0777, true);
        $resources = $this->resource->listResources();
        $this->assertArrayHasKey('siro://debug/traces/latest', $resources);
    }

    public function test_read_latest_trace_from_core_partitioned_layout(): void
    {
        // Core Logger layout: storage/logs/traces/YYYY/MM/DD/<hash>/trace-*.json
        // with int status and time_ms (siro-core docs/LOGGER.md).
        $olderDir = $this->basePath . '/storage/logs/traces/2026/12/31/ab';
        $newerDir = $this->basePath . '/storage/logs/traces/2027/01/01/cd';
        @mkdir($olderDir, 0777, true);
        @mkdir($newerDir, 0777, true);

        $older = $olderDir . '/trace-old.json';
        file_put_contents($older, json_encode([
            'method' => 'GET',
            'path' => '/api/old',
            'status' => 200,
            'time_ms' => 12.5,
        ]));
        touch($older, time() - 3600);

        $newer = $newerDir . '/trace-new.json';
        file_put_contents($newer, json_encode([
            'method' => 'POST',
            'path' => '/api/orders',
            'status' => 201,
            'time_ms' => 45.32,
        ]));
        touch($newer, time());

        $result = $this->resource->readResource('siro://debug/traces/latest');
        $this->assertNotNull($result);
        $this->assertStringContainsString('trace-new.json', $result['text']);
        $this->assertStringContainsString('POST', $result['text']);
        $this->assertStringContainsString('/api/orders', $result['text']);
        $this->assertStringContainsString('Status: 201', $result['text']);
        $this->assertStringContainsString('Duration: 45.32ms', $result['text']);
        $this->assertStringNotContainsString('/api/old', $result['text']);
    }

    public function test_read_latest_trace_core_exception_is_shown_and_redacted(): void
    {
        $traceDir = $this->basePath . '/storage/logs/traces/2027/01/01/ef';
        @mkdir($traceDir, 0777, true);
        file_put_contents($traceDir . '/trace-err.json', json_encode([
            'method' => 'GET',
            'path' => '/api/fail?token=tok-core-secret',
            'status' => 500,
            'time_ms' => 3.1,
            'exception' => [
                'class' => 'RuntimeException',
                'message' => 'DB password=hunter2 failed',
            ],
        ]));

        $result = $this->resource->readResource('siro://debug/traces/latest');
        $this->assertNotNull($result);
        $this->assertStringContainsString('RuntimeException', $result['text']);
        $this->assertStringNotContainsString('tok-core-secret', $result['text']);
        $this->assertStringNotContainsString('hunter2', $result['text']);
    }

    public function test_read_latest_error_from_core_main_layout(): void
    {
        $logDir = $this->basePath . '/storage/logs/main';
        @mkdir($logDir, 0777, true);
        file_put_contents($logDir . '/error.log', "[2027-01-01] ERROR: main layout broke\n");

        $result = $this->resource->readResource('siro://debug/errors/latest');
        $this->assertNotNull($result);
        $this->assertStringContainsString('main layout broke', $result['text']);
    }

    public function test_read_latest_error_prefers_newest_daily_over_main(): void
    {
        $mainDir = $this->basePath . '/storage/logs/main';
        $dailyDir = $this->basePath . '/storage/logs/daily/2027-01';
        @mkdir($mainDir, 0777, true);
        @mkdir($dailyDir, 0777, true);

        $main = $mainDir . '/error.log';
        file_put_contents($main, "[2026-12-31] ERROR: older main error\n");
        touch($main, time() - 3600);

        $daily = $dailyDir . '/error-2027-01-01.log';
        file_put_contents($daily, "[2027-01-01] ERROR: newer daily error\n");
        touch($daily, time());

        $result = $this->resource->readResource('siro://debug/errors/latest');
        $this->assertNotNull($result);
        $this->assertStringContainsString('newer daily error', $result['text']);
        $this->assertStringNotContainsString('older main error', $result['text']);
    }
}
