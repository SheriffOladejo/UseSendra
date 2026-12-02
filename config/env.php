<?php

declare(strict_types=1);

/**
 * Read an environment variable (Dotenv-loaded $_ENV or getenv).
 * Returns '' when unset — never invents credential defaults.
 */
function sendra_env(string $key): string
{
    $v = $_ENV[$key] ?? getenv($key);
    if ($v === false || $v === null) {
        return '';
    }

    return trim((string) $v);
}

/**
 * Require a non-empty environment variable or fail fast.
 */
function sendra_env_required(string $key): string
{
    $v = sendra_env($key);
    if ($v === '') {
        throw new RuntimeException("Missing required environment variable: {$key}");
    }

    return $v;
}
