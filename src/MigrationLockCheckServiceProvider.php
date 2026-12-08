<?php

declare(strict_types=1);

namespace AdamBlansett\MigrationLockCheck;

use AdamBlansett\MigrationLockCheck\Console\Commands\CheckMigrationLocksCommand;
use AdamBlansett\MigrationLockCheck\Services\MigrationLockAnalyzer;
use AdamBlansett\MigrationLockCheck\Services\SarifFormatter;
use Illuminate\Support\ServiceProvider;

final class MigrationLockCheckServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/migration-lock-check.php', 'migration-lock-check');

        $this->app->singleton(MigrationLockAnalyzer::class, function ($app): MigrationLockAnalyzer {
            /** @var array<string, mixed> $cfg */
            $cfg = $app['config']->get('migration-lock-check', []);
            /** @var list<string> $ignoredRules */
            $ignoredRules = is_array($cfg['ignored_rules'] ?? null)
                ? array_values(array_map(static fn (mixed $rule): string => (string) $rule, $cfg['ignored_rules']))
                : [];

            return new MigrationLockAnalyzer(
                defaultDriver: (string) ($cfg['driver'] ?? 'pgsql'),
                defaultRequireLockTimeout: (bool) ($cfg['require_lock_timeout'] ?? true),
                defaultIgnoredRules: $ignoredRules,
            );
        });

        $this->app->singleton(SarifFormatter::class, static function ($app): SarifFormatter {
            return new SarifFormatter(basePath: $app->basePath());
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/migration-lock-check.php' => config_path('migration-lock-check.php'),
            ], 'migration-lock-check-config');

            $this->commands([
                CheckMigrationLocksCommand::class,
            ]);
        }
    }
}
