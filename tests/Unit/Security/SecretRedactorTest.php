<?php

declare(strict_types=1);

namespace SiroSoft\McpServer\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use SiroSoft\McpServer\Security\SecretRedactor;

final class SecretRedactorTest extends TestCase
{
    public function test_is_sensitive_key_matches_fragments(): void
    {
        foreach (['password', 'db_password', 'token', 'auth_token', 'secret', 'jwt_secret', 'api_key', 'apikey', 'authorization', 'credential'] as $key) {
            $this->assertTrue(SecretRedactor::isSensitiveKey($key), "{$key} must be sensitive");
        }
        foreach (['name', 'debug', 'table', 'status', 'public'] as $key) {
            $this->assertFalse(SecretRedactor::isSensitiveKey($key), "{$key} must not be sensitive");
        }
    }

    public function test_is_sensitive_key_matches_any_key_suffix(): void
    {
        $this->assertTrue(SecretRedactor::isSensitiveKey('stripe_secret_key'));
        $this->assertTrue(SecretRedactor::isSensitiveKey('public_key'));
        $this->assertTrue(SecretRedactor::isSensitiveKey('appkey'));
        $this->assertTrue(SecretRedactor::isSensitiveKey('key'));
    }

    public function test_redacts_array_values_by_key(): void
    {
        $redacted = SecretRedactor::redact([
            'stripe_secret' => 'sk_live_abc',
            'openai_api_key' => 'sk-xyz',
            'name' => 'demo',
            'nested' => ['db_password' => 'hunter2', 'port' => 3306],
        ]);

        $this->assertSame('[REDACTED]', $redacted['stripe_secret']);
        $this->assertSame('[REDACTED]', $redacted['openai_api_key']);
        $this->assertSame('demo', $redacted['name']);
        $this->assertSame('[REDACTED]', $redacted['nested']['db_password']);
        $this->assertSame(3306, $redacted['nested']['port']);
    }

    public function test_redacts_key_value_pairs_in_text(): void
    {
        $text = SecretRedactor::redactText('login failed: password=hunter2 token=tok-123 user=alice');
        $this->assertStringNotContainsString('hunter2', $text);
        $this->assertStringNotContainsString('tok-123', $text);
        $this->assertStringContainsString('user=alice', $text);
        $this->assertStringContainsString('[REDACTED]', $text);
    }

    public function test_redacts_bearer_tokens(): void
    {
        $text = SecretRedactor::redactText('Authorization: Bearer abc.def.ghi');
        $this->assertStringNotContainsString('abc.def.ghi', $text);
        $this->assertStringContainsString('Bearer [REDACTED]', $text);
    }

    public function test_redacts_php_config_pairs_by_pattern(): void
    {
        $code = <<<'PHP'
<?php
return [
    'stripe_secret' => 'sk_live_abc123',
    'openai_api_key' => env('OPENAI_API_KEY', 'sk-default-secret'),
    'custom_token' => env('CUSTOM_TOKEN'),
    'app_name' => 'demo',
];
PHP;
        $redacted = SecretRedactor::redactCode($code);
        $this->assertStringNotContainsString('sk_live_abc123', $redacted);
        $this->assertStringNotContainsString('sk-default-secret', $redacted);
        $this->assertStringContainsString("'app_name' => 'demo'", $redacted);
        $this->assertStringContainsString('[REDACTED]', $redacted);
    }

    public function test_redacts_json_secret_pairs(): void
    {
        $json = '{"api_key": "sk-json-secret", "user": "alice"}';
        $redacted = SecretRedactor::redactText($json);
        $this->assertStringNotContainsString('sk-json-secret', $redacted);
        $this->assertStringContainsString('alice', $redacted);
    }
}
