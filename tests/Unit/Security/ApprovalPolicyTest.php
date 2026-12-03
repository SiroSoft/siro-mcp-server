<?php

declare(strict_types=1);

namespace SiroSoft\McpServer\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use SiroSoft\McpServer\Security\ApprovalPolicy;

final class ApprovalPolicyTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('SIRO_MCP_APPROVAL_TOKEN');
    }

    public function test_mutating_tools_require_approval(): void
    {
        $policy = new ApprovalPolicy();
        $this->assertTrue($policy->requiresApproval('write_file'));
        $this->assertTrue($policy->requiresApproval('scaffold_resource'));
        $this->assertTrue($policy->requiresApproval('execute_cli', ['command' => 'migrate']));
        $this->assertFalse($policy->requiresApproval('route:list'));
    }

    public function test_all_make_commands_require_approval(): void
    {
        $policy = new ApprovalPolicy();
        $makeCommands = [
            'make:model', 'make:controller', 'make:migration', 'make:crud',
            'make:service', 'make:repository', 'make:middleware', 'make:request',
            'make:rule', 'make:seeder', 'make:factory', 'make:test', 'make:job',
            'make:mail', 'make:event', 'make:listener', 'make:observer',
            'make:auth', 'make:resource', 'make:openapi',
        ];

        $this->assertCount(20, $makeCommands);
        foreach ($makeCommands as $command) {
            $this->assertTrue(
                $policy->requiresApproval('execute_cli', ['command' => $command . ' Foo']),
                "{$command} must require approval"
            );
        }
    }

    public function test_state_changing_cli_commands_require_approval(): void
    {
        $policy = new ApprovalPolicy();
        $this->assertTrue($policy->requiresApproval('execute_cli', ['command' => 'config:clear']));
        $this->assertTrue($policy->requiresApproval('execute_cli', ['command' => 'env:cache']));
        $this->assertTrue($policy->requiresApproval('execute_cli', ['command' => 'migrate:fresh', 'force' => true]));
        $this->assertTrue($policy->requiresApproval('execute_cli', ['command' => 'db:seed']));
    }

    public function test_read_only_cli_commands_do_not_require_approval(): void
    {
        $policy = new ApprovalPolicy();
        foreach (['route:list', 'doctor', 'migrate:status', 'route:search', 'db:show'] as $command) {
            $this->assertFalse(
                $policy->requiresApproval('execute_cli', ['command' => $command]),
                "{$command} must not require approval"
            );
        }
    }

    public function test_config_resource_requires_approval(): void
    {
        $policy = new ApprovalPolicy();
        $this->assertTrue($policy->requiresApprovalForResource('siro://app/config'));
        $this->assertFalse($policy->requiresApprovalForResource('siro://app/routes'));
        $this->assertFalse($policy->requiresApprovalForResource('siro://docs/database'));
    }

    public function test_token_must_match_operator_environment(): void
    {
        putenv('SIRO_MCP_APPROVAL_TOKEN=operator-secret');
        $policy = new ApprovalPolicy();

        $this->assertTrue($policy->isApproved(['approval_token' => 'operator-secret']));
        $this->assertFalse($policy->isApproved(['approval_token' => 'wrong']));
        $this->assertSame([], $policy->stripApprovalToken(['approval_token' => 'operator-secret']));
    }
}
