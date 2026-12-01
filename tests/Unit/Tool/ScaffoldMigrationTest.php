<?php

declare(strict_types=1);

namespace SiroSoft\McpServer\Tests\Unit\Tool;

use PHPUnit\Framework\TestCase;
use SiroSoft\McpServer\Tool\ScaffoldMigration;

final class ScaffoldMigrationTest extends TestCase
{
    private string $basePath;
    private ScaffoldMigration $scaffold;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/mcp-mig-' . uniqid();
        @mkdir($this->basePath . '/database/migrations', 0777, true);
        $this->scaffold = new ScaffoldMigration($this->basePath);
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

    public function test_generates_create_migration(): void
    {
        $result = $this->scaffold->execute([
            'name' => 'create_users_table',
            'table' => 'users',
            'action' => 'create',
            'columns' => [
                ['name' => 'email', 'type' => 'string', 'unique' => true],
                ['name' => 'age', 'type' => 'integer', 'nullable' => true],
            ],
            'timestamps' => true,
        ]);

        $this->assertStringContainsString('database/migrations/', $result);
        $this->assertStringContainsString('OK', $result);

        // Find the generated file
        $files = glob($this->basePath . '/database/migrations/*.php');
        $this->assertNotEmpty($files);

        $content = file_get_contents($files[0]);
        $this->assertStringContainsString("Schema::create('users'", $content ?: '');
        $this->assertStringContainsString("string('email')", $content ?: '');
        $this->assertStringContainsString("->unique()", $content ?: '');
        $this->assertStringContainsString("integer('age')", $content ?: '');
        $this->assertStringContainsString("->nullable()", $content ?: '');
        $this->assertStringContainsString("timestamps()", $content ?: '');
    }

    public function test_generates_alter_migration(): void
    {
        $result = $this->scaffold->execute([
            'name' => 'add_phone_to_users',
            'table' => 'users',
            'action' => 'alter',
            'columns' => [
                ['name' => 'phone', 'type' => 'string', 'nullable' => true],
            ],
        ]);

        $this->assertStringContainsString('OK', $result);

        $files = glob($this->basePath . '/database/migrations/*.php');
        $this->assertNotEmpty($files);

        $content = file_get_contents($files[0]);
        $this->assertStringContainsString("Schema::table('users'", $content ?: '');
    }

    public function test_generates_drop_migration(): void
    {
        $result = $this->scaffold->execute([
            'name' => 'drop_users_table',
            'table' => 'users',
            'action' => 'drop',
        ]);

        $this->assertStringContainsString('OK', $result);

        $files = glob($this->basePath . '/database/migrations/*.php');
        $this->assertNotEmpty($files);

        $content = file_get_contents($files[0]);
        $this->assertStringContainsString("Schema::dropIfExists('users')", $content ?: '');
    }

    public function test_generates_bigint_and_datetime_columns_with_real_blueprint_methods(): void
    {
        $result = $this->scaffold->execute([
            'name' => 'create_orders_table',
            'table' => 'orders',
            'action' => 'create',
            'columns' => [
                ['name' => 'user_id', 'type' => 'bigint'],
                ['name' => 'placed_at', 'type' => 'datetime'],
            ],
            'timestamps' => false,
        ]);

        $this->assertStringContainsString('OK', $result);

        $files = glob($this->basePath . '/database/migrations/*.php');
        $this->assertNotEmpty($files);

        $content = file_get_contents($files[0]) ?: '';
        // C1: core 1.6.2 Blueprint defines bigint()/datetime() — bigInteger/
        // dateTime do not exist and would fatal the generated migration.
        $this->assertStringContainsString("->bigint('user_id');", $content);
        $this->assertStringContainsString("->datetime('placed_at');", $content);
        $this->assertStringNotContainsString('bigInteger', $content);
        $this->assertStringNotContainsString('dateTime', $content);
        // Every generated column line must be a complete statement.
        $this->assertStringNotContainsString(")\n            \$table", $content);
    }

    public function test_rejects_invalid_column_name(): void
    {
        $result = $this->scaffold->execute([
            'name' => 'create_evil_table',
            'table' => 'evil',
            'action' => 'create',
            'columns' => [
                ['name' => "x'); phpinfo(); //", 'type' => 'string'],
            ],
        ]);

        $this->assertStringContainsString('Error', $result);
        $this->assertStringContainsString('Invalid column name', $result);
        $this->assertSame([], glob($this->basePath . '/database/migrations/*.php') ?: []);
    }

    public function test_rejects_unknown_column_type(): void
    {
        $result = $this->scaffold->execute([
            'name' => 'create_evil_table',
            'table' => 'evil',
            'action' => 'create',
            'columns' => [
                ['name' => 'x', 'type' => 'uuid'],
            ],
        ]);

        $this->assertStringContainsString('Error', $result);
        $this->assertStringContainsString('Unknown column type', $result);
    }

    public function test_rejects_invalid_table_name(): void
    {
        $result = $this->scaffold->execute([
            'name' => 'create_evil_table',
            'table' => "users'); evil(); //",
            'action' => 'create',
            'columns' => [],
        ]);

        $this->assertStringContainsString('Error', $result);
        $this->assertStringContainsString('Invalid table name', $result);
    }
}
