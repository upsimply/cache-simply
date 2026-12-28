<?php

declare(strict_types=1);

namespace ValkeySimply;

use RuntimeException;

/**
 * Reads configuration from the environment and an optional .env file.
 *
 * Only VALKEY_SIMPLY_* variables are considered, and the REDIS_SIMPLY_* names
 * they had while the app was Redis Simply: an old name is read as the new one
 * wherever the new one is not set beside it. A variable set in the real
 * environment (PHP-FPM's `env[...]`, a container, the shell) wins over the
 * same variable in .env, the way dotenv loaders usually behave. Nothing is
 * written back into the process environment.
 *
 * The .env syntax is the common subset: `KEY=value`, optional `export `,
 * `#` comments, and single or double quotes. Double-quoted values understand
 * \n, \t, \" and \\. There is no variable interpolation.
 */
final class Env
{
    /**
     * Environment variable => config path, with the type it is read as.
     */
    public const array MAP = [
        'VALKEY_SIMPLY_TITLE' => ['title', 'string'],
        'VALKEY_SIMPLY_PANEL_URL' => ['panel_url', 'string'],
        'VALKEY_SIMPLY_SOCKET' => ['redis.socket', 'string'],
        'VALKEY_SIMPLY_HOST' => ['redis.host', 'string'],
        'VALKEY_SIMPLY_PORT' => ['redis.port', 'int'],
        'VALKEY_SIMPLY_TIMEOUT' => ['redis.timeout', 'float'],
        'VALKEY_SIMPLY_READ_TIMEOUT' => ['redis.read_timeout', 'float'],
        'VALKEY_SIMPLY_DATABASES' => ['redis.databases', 'int'],
        'VALKEY_SIMPLY_TOKEN_DIR' => ['sso.token_dir', 'string'],
        'VALKEY_SIMPLY_TOKEN_TTL' => ['sso.token_ttl', 'int'],
        'VALKEY_SIMPLY_SSO_ISSUE_URL' => ['sso.issue_url', 'string'],
        'VALKEY_SIMPLY_SSO_REQUIRE_BINDING' => ['sso.require_binding', 'bool'],
        'VALKEY_SIMPLY_SSO_MAX_ATTEMPTS' => ['sso.max_attempts', 'int'],
        'VALKEY_SIMPLY_SSO_ATTEMPT_WINDOW' => ['sso.attempt_window', 'int'],
        'VALKEY_SIMPLY_SSO_THROTTLE_DIR' => ['sso.throttle_dir', 'string'],
        'VALKEY_SIMPLY_SESSION_PATH' => ['session.save_path', 'string'],
        'VALKEY_SIMPLY_SESSION_NAME' => ['session.name', 'string'],
        'VALKEY_SIMPLY_SESSION_SECURE' => ['session.secure', 'bool'],
        'VALKEY_SIMPLY_SESSION_SLOTS' => ['session.slots', 'bool'],
        'VALKEY_SIMPLY_SESSION_IDLE_TIMEOUT' => ['session.idle_timeout', 'int'],
        'VALKEY_SIMPLY_SESSION_LIFETIME' => ['session.lifetime', 'int'],
        'VALKEY_SIMPLY_LOCK_DIR' => ['lock_dir', 'string'],
        'VALKEY_SIMPLY_STRING_PREVIEW' => ['limits.string_preview', 'int'],
        'VALKEY_SIMPLY_ITEM_PREVIEW' => ['limits.item_preview', 'int'],
        'VALKEY_SIMPLY_SCAN_PAGE' => ['limits.scan_page', 'int'],
        'VALKEY_SIMPLY_BULK_BUDGET' => ['limits.bulk_budget', 'int'],
        'VALKEY_SIMPLY_CONCURRENT_REQUESTS' => ['limits.concurrent_requests', 'int'],
        'VALKEY_SIMPLY_CONCURRENT_EXPORTS' => ['limits.concurrent_exports', 'int'],
        'VALKEY_SIMPLY_EXPORT_BUDGET' => ['limits.export_budget', 'int'],
        'VALKEY_SIMPLY_DECODE_SERIALIZED' => ['decode_serialized', 'bool'],
    ];

    /**
     * The prefix every variable carries, and the one it carried before the
     * app was renamed.
     */
    private const string PREFIX = 'VALKEY_SIMPLY_';

    private const string LEGACY_PREFIX = 'REDIS_SIMPLY_';

    /**
     * The directory holding .env, config.php and storage/: VALKEY_SIMPLY_HOME
     * when the real environment sets it, the application directory otherwise.
     * It locates .env, so .env itself cannot set it.
     *
     * An install under vendor/ is replaced wholesale on every Composer update;
     * pointing this outside it keeps the configuration and sessions.
     *
     * @param  array<string, string>|null  $environment  defaults to the real environment
     */
    public static function home(string $default, ?array $environment = null): string
    {
        $dir = trim(self::current($environment ?? self::environment())['VALKEY_SIMPLY_HOME'] ?? '');

        if ($dir === '') {
            return $default;
        }

        $real = realpath($dir);

        if ($real === false || ! is_dir($real)) {
            throw new RuntimeException("VALKEY_SIMPLY_HOME is not a directory: {$dir}");
        }

        return $real;
    }

    /**
     * The config overrides the environment describes, as a nested array.
     *
     * @param  array<string, string>|null  $environment  defaults to the real environment
     * @return array<string, mixed>
     */
    public static function overrides(?string $file, ?array $environment = null): array
    {
        $values = [
            ...self::current($file !== null && is_file($file) ? self::parse((string) file_get_contents($file)) : []),
            ...self::current($environment ?? self::environment()),
        ];

        $overrides = [];

        foreach (self::MAP as $name => [$path, $type]) {
            if (! array_key_exists($name, $values)) {
                continue;
            }

            $value = self::cast($values[$name], $type);

            // An empty variable, as .env.example ships most of them, means
            // "use the default" rather than "set this to nothing".
            if ($value === null) {
                continue;
            }

            $cursor = &$overrides;

            foreach (explode('.', $path) as $segment) {
                $cursor[$segment] ??= [];
                $cursor = &$cursor[$segment];
            }

            $cursor = $value;
            unset($cursor);
        }

        return $overrides;
    }

    /**
     * Read the variables of one source under their current names.
     *
     * A REDIS_SIMPLY_* variable stands for its VALKEY_SIMPLY_* successor
     * unless the same source sets that one too. Each source is read on its
     * own, so an old name in the real environment still wins over .env.
     *
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private static function current(array $values): array
    {
        $current = [];

        foreach ($values as $name => $value) {
            if (str_starts_with($name, self::LEGACY_PREFIX)) {
                $current[self::PREFIX.substr($name, strlen(self::LEGACY_PREFIX))] ??= $value;
            }
        }

        foreach ($values as $name => $value) {
            if (! str_starts_with($name, self::LEGACY_PREFIX)) {
                $current[$name] = $value;
            }
        }

        return $current;
    }

    /**
     * Parse .env contents into name => value.
     *
     * @return array<string, string>
     */
    public static function parse(string $contents): array
    {
        $values = [];

        foreach (preg_split('/\r?\n/', $contents) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || $line[0] === '#') {
                continue;
            }

            if (preg_match('/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $line, $match) !== 1) {
                continue;
            }

            $values[$match[1]] = self::value($match[2]);
        }

        return $values;
    }

    private static function value(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        if ($raw[0] === '"' && preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/', $raw, $match) === 1) {
            return strtr($match[1], ['\\n' => "\n", '\\t' => "\t", '\\"' => '"', '\\\\' => '\\']);
        }

        if ($raw[0] === "'" && preg_match("/^'([^']*)'/", $raw, $match) === 1) {
            return $match[1];
        }

        // Unquoted: an inline comment starts at " #".
        return trim((string) preg_replace('/\s+#.*$/', '', $raw));
    }

    private static function cast(string $value, string $type): mixed
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        return match ($type) {
            'int' => (int) $trimmed,
            'float' => (float) $trimmed,
            'bool' => in_array(strtolower($trimmed), ['1', 'true', 'yes', 'on'], true),
            default => in_array(strtolower($trimmed), ['', 'null'], true) ? null : $value,
        };
    }

    /**
     * @return array<string, string>
     */
    private static function environment(): array
    {
        $values = [];

        foreach ([...$_SERVER, ...$_ENV, ...getenv()] as $name => $value) {
            if (is_string($name) && is_string($value) && (str_starts_with($name, self::PREFIX) || str_starts_with($name, self::LEGACY_PREFIX))) {
                $values[$name] = $value;
            }
        }

        return $values;
    }
}
