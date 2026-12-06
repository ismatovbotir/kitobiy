<?php

namespace App\Support;

/**
 * Removes secrets and personal details from text that leaves the server,
 * e.g. log lines in the report for Claude: configured keys and tokens,
 * bot tokens, API keys, emails, phone numbers and key=value secrets.
 */
class Redactor
{
    /** Config keys whose values must never appear in a report. */
    public const SECRET_CONFIG_KEYS = [
        'app.key',
        'database.connections.mysql.password',
        'database.connections.mariadb.password',
        'mail.mailers.smtp.password',
        'services.telegram.token',
        'services.telegram.webhook_secret',
        'services.google_books.key',
        'services.anthropic.key',
        'services.claude_mcp.token',
        'auth.super_admin.password',
    ];

    /** @var array<string, string> */
    private const PATTERNS = [
        '/\b\d{6,12}:[A-Za-z0-9_-]{30,}\b/' => '[bot-token]',
        '/AIza[0-9A-Za-z_\-]{20,}/' => '[google-key]',
        '/sk-ant-[A-Za-z0-9_\-]+/' => '[anthropic-key]',
        '/Bearer\s+[A-Za-z0-9._\-]+/i' => 'Bearer [secret]',
        '/\b(key|token|password|secret|api_key|apikey)(["\']?\s*[=:]\s*["\']?)[^&\s"\',)]+/i' => '$1$2[secret]',
        '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/' => '[email]',
        '/\+?\b998[\d\s\-()]{9,14}\d/' => '[phone]',
        '/\+\d[\d\s\-()]{8,16}\d/' => '[phone]',
    ];

    public static function clean(string $text): string
    {
        foreach (self::SECRET_CONFIG_KEYS as $key) {
            $value = config($key);

            if (is_string($value) && strlen($value) >= 6) {
                $text = str_replace($value, '[secret]', $text);
            }
        }

        $text = preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text) ?? '';

        return str_replace(base_path().DIRECTORY_SEPARATOR, '', $text);
    }
}
