<?php

declare(strict_types=1);

namespace SiroSoft\McpServer\Security;

/**
 * Shared secret redaction for audit logs, config dumps, traces and error output.
 *
 * Redaction is pattern-based (sensitive key names), never an allowlist of
 * specific keys: any value stored under a key containing a sensitive
 * fragment (password, token, secret, api key, …) is replaced with
 * `[REDACTED]`, whatever the key is called.
 *
 * @package SiroSoft\McpServer\Security
 */
final class SecretRedactor
{
    /** @var list<string> Key fragments that mark a value as secret. */
    private const SENSITIVE_FRAGMENTS = [
        'password',
        'passwd',
        'token',
        'secret',
        'api_key',
        'apikey',
        'api-key',
        'private_key',
        'privatekey',
        'access_key',
        'accesskey',
        'authorization',
        'credential',
        'app_key',
        'jwt',
        'encryption',
        'signing',
        'bearer',
    ];

    /**
     * True when a (lowercased) key name marks its value as secret.
     *
     * Any key ending in "key" (api_key, public_key, appKey, …) is treated
     * as secret-bearing: over-redacting a harmless "key" is far cheaper
     * than leaking a live credential under an unfamiliar name.
     */
    public static function isSensitiveKey(string $key): bool
    {
        if ($key === '') {
            return false;
        }

        foreach (self::SENSITIVE_FRAGMENTS as $fragment) {
            if (str_contains($key, $fragment)) {
                return true;
            }
        }

        $normalized = str_replace(['_', '-'], '', $key);
        return str_ends_with($normalized, 'key');
    }

    /**
     * Recursively redact an arbitrary value: array values under sensitive
     * keys become '[REDACTED]', strings are scrubbed of `key=value` /
     * `key: value` / `"key": "value"` secret pairs.
     */
    public static function redact(mixed $value): mixed
    {
        if (is_array($value)) {
            $redacted = [];
            foreach ($value as $key => $item) {
                $keyString = is_string($key) ? strtolower($key) : '';
                $redacted[$key] = self::isSensitiveKey($keyString) ? '[REDACTED]' : self::redact($item);
            }

            return $redacted;
        }

        if (!is_string($value)) {
            return $value;
        }

        return self::redactText($value);
    }

    /**
     * Scrub secret pairs out of free text (log lines, traces, JSON blobs).
     */
    public static function redactText(string $text): string
    {
        // Authorization: Bearer <token> FIRST: the generic key=value pass
        // below would otherwise eat "Authorization: Bearer" and leave the
        // token itself exposed.
        $text = (string) preg_replace(
            '/(?i)(authorization\s*:\s*bearer\s+)[^\s,;]+/',
            '$1[REDACTED]',
            $text
        );

        // JSON-style: "some_secret": "value" / 'some_secret': 'value'
        $text = (string) preg_replace_callback(
            '/([\'"])([^\'"]*(?:password|passwd|token|secret|api[_-]?key|private[_-]?key|access[_-]?key|authorization|credential|app[_-]?key|jwt)[^\'"]*)\1(\s*:\s*)([\'"])[^\'"]*\4/i',
            static fn(array $m): string => $m[1] . $m[2] . $m[1] . $m[3] . $m[4] . '[REDACTED]' . $m[4],
            $text
        );

        // key=value / key: value pairs (env lines, log context, query strings).
        // The (?!bearer\b) guard keeps "Authorization: Bearer <token>"
        // for the dedicated Bearer pass above (it runs first).
        $text = (string) preg_replace(
            '/(?i)(password|passwd|token|secret|api[_-]?key|private[_-]?key|access[_-]?key|authorization|credential|app[_-]?key|jwt)\s*([:=])\s*(?!bearer\b)[^\s,;\'"]+/',
            '$1$2[REDACTED]',
            $text
        );

        return $text;
    }

    /**
     * Scrub secrets out of PHP source (config files, generated code).
     *
     * In addition to the free-text patterns, handles the two forms secrets
     * take in Siro config files:
     *   'SOME_SECRET' => 'literal-value'
     *   env('SOME_SECRET', 'literal-default')
     */
    public static function redactCode(string $code): string
    {
        $code = self::redactText($code);

        // 'KEY' => 'value' pairs where KEY looks secret.
        $code = (string) preg_replace_callback(
            '/([\'"])([^\'"]+)\1(\s*=>\s*)([\'"])[^\'"]*\4/',
            static function (array $m): string {
                if (!self::isSensitiveKey(strtolower($m[2]))) {
                    return $m[0];
                }

                return $m[1] . $m[2] . $m[1] . $m[3] . $m[4] . '[REDACTED]' . $m[4];
            },
            $code
        );

        // env('KEY', 'default') — redact a literal default under a secret key.
        $code = (string) preg_replace_callback(
            '/\benv\(\s*([\'"])([^\'"]+)\1\s*,\s*([\'"])[^\'"]*\3\s*\)/',
            static function (array $m): string {
                if (!self::isSensitiveKey(strtolower($m[2]))) {
                    return $m[0];
                }

                return "env({$m[1]}{$m[2]}{$m[1]}, {$m[3]}[REDACTED]{$m[3]})";
            },
            $code
        );

        return $code;
    }
}
