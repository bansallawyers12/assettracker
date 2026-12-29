<?php

use Tests\TestCase;

uses(TestCase::class);

it('requires PHP 8.5 while remaining open to 8.6', function () {
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);

    expect($composer['require']['php'])->toBe('^8.5')
        ->and(PHP_VERSION_ID)->toBeGreaterThanOrEqual(80500);
});

it('loads database config without PHP 8.5 PDO constant deprecations', function () {
    $deprecations = [];

    set_error_handler(function (int $severity, string $message) use (&$deprecations): bool {
        if ($severity === E_DEPRECATED) {
            $deprecations[] = $message;
        }

        return false;
    });

    try {
        $config = require config_path('database.php');
    } finally {
        restore_error_handler();
    }

    $databaseConfig = (string) file_get_contents(config_path('database.php'));

    expect($deprecations)->toBeEmpty()
        ->and($databaseConfig)->toContain('use Pdo\\Mysql;')
        ->and($databaseConfig)->toContain('Mysql::ATTR_SSL_CA')
        ->and($config['connections']['mysql'])->toHaveKey('options')
        ->and($config['connections']['mariadb'])->toHaveKey('options');
});

it('invokes private methods without the deprecated Reflection setAccessible API', function () {
    $method = new ReflectionMethod(PhpCompatibilityReflectionTarget::class, 'answer');

    expect($method->invoke(new PhpCompatibilityReflectionTarget))->toBe(42);
});

it('sets session cookie defaults that stay compatible with PHP 8.6', function () {
    $sessionConfig = (string) file_get_contents(config_path('session.php'));

    expect($sessionConfig)->toContain("'http_only' => env('SESSION_HTTP_ONLY', true)")
        ->and($sessionConfig)->toContain("'same_site' => env('SESSION_SAME_SITE', 'lax')")
        ->and(config('session.http_only'))->toBeTrue()
        ->and(config('session.same_site'))->toBeIn(['lax', 'strict', 'none']);
});

class PhpCompatibilityReflectionTarget
{
    private function answer(): int
    {
        return 42;
    }
}
