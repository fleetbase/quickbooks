<?php

/*
 * Laravel's global helpers, for PHPStan only: it reads this file and never runs it.
 *
 * The package depends on the Illuminate components and not on laravel/framework, which is
 * where `config()`, `app()` and `session()` are defined, so a plain `composer install` has
 * no declaration of them. A Fleetbase instance always has laravel/framework installed.
 */

/**
 * @param array<string, mixed>|string|null $key
 */
function config(array|string|null $key = null, mixed $default = null): mixed
{
    return null;
}

/**
 * @param array<string, mixed> $parameters
 */
function app(?string $abstract = null, array $parameters = []): mixed
{
    return null;
}

/**
 * @param array<string, mixed>|string|null $key
 */
function session(array|string|null $key = null, mixed $default = null): mixed
{
    return null;
}
