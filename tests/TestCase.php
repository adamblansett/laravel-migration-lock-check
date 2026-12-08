<?php

declare(strict_types=1);

namespace AdamBlansett\MigrationLockCheck\Tests;

use AdamBlansett\MigrationLockCheck\MigrationLockCheckServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            MigrationLockCheckServiceProvider::class,
        ];
    }

    protected function fixturePath(string $relative = ''): string
    {
        $base = __DIR__ . DIRECTORY_SEPARATOR . 'Fixtures';
        if ($relative === '') {
            return $base;
        }

        return $base . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($relative, '/\\'));
    }
}
