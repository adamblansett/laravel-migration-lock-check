<?php

declare(strict_types=1);

namespace AdamBlansett\MigrationLockCheck\Console\Commands;

use AdamBlansett\MigrationLockCheck\Data\MigrationFinding;
use AdamBlansett\MigrationLockCheck\Services\MigrationLockAnalyzer;
use AdamBlansett\MigrationLockCheck\Services\SarifFormatter;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class CheckMigrationLocksCommand extends Command
{
    protected $signature = 'migrate:lock-check
        {--path= : Path to a migration file or directory (defaults to database/migrations)}
        {--driver= : Target database driver (pgsql or mysql)}
        {--after= : Only analyze migration filenames lexically after this filename (e.g. 2026_01_01_000000_foo.php)}
        {--json : Output the audit report as JSON}
        {--sarif : Output the audit report as SARIF 2.1.0 JSON}
        {--fail-on= : Exit with status 1 if any finding meets or exceeds severity (critical, high, medium, low)}';

    protected $description = 'Analyze Laravel migrations for production table locks, rewrites, and zero-downtime hazards.';

    public function handle(MigrationLockAnalyzer $analyzer, SarifFormatter $sarifFormatter): int
    {
        $pathOption = $this->option('path');
        $rawPath = is_string($pathOption) && trim($pathOption) !== ''
            ? trim($pathOption)
            : database_path('migrations');

        $resolvedPath = $this->resolvePath($rawPath);

        $driverOption = $this->option('driver');
        $driver = is_string($driverOption) && trim($driverOption) !== ''
            ? strtolower(trim($driverOption))
            : (string) config('migration-lock-check.driver', 'pgsql');

        $afterOption = $this->option('after');
        $after = is_string($afterOption) && trim($afterOption) !== ''
            ? trim($afterOption)
            : null;

        $failOnOption = $this->option('fail-on');
        $failOn = is_string($failOnOption) && trim($failOnOption) !== ''
            ? strtolower(trim($failOnOption))
            : null;

        $asJson = (bool) $this->option('json');
        $asSarif = (bool) $this->option('sarif');
        $machineOutput = $asJson || $asSarif;

        if ($asJson && $asSarif) {
            return $this->outputError('Options --json and --sarif cannot be used together.', true);
        }

        if ($failOn !== null && !MigrationFinding::isValidSeverity($failOn)) {
            return $this->outputError(
                "Invalid --fail-on severity \"{$failOn}\". Expected one of: critical, high, medium, low.",
                $machineOutput,
            );
        }

        if ($resolvedPath === null) {
            return $this->outputError("Migration path does not exist: {$rawPath}", $machineOutput);
        }

        try {
            $report = $analyzer->analyzePath(
                path: $resolvedPath,
                driver: $driver,
                requireLockTimeout: (bool) config('migration-lock-check.require_lock_timeout', true),
                ignoredRules: $this->configuredIgnoredRules(),
                after: $after,
            );
        } catch (InvalidArgumentException $e) {
            return $this->outputError($e->getMessage(), $machineOutput);
        }

        if ($asSarif) {
            $this->line($sarifFormatter->toSarif($report));
        } elseif ($asJson) {
            $this->line((string) json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info(sprintf(
                'Scanned %d migration file(s) [driver: %s].',
                $report->filesScanned,
                $report->driver,
            ));

            if (!$report->hasFindings()) {
                $this->info('No migration lock or zero-downtime safety issues detected.');
            } else {
                $counts = $report->countsBySeverity();
                $this->warn(sprintf(
                    'Found %d issue(s) — Critical: %d | High: %d | Medium: %d | Low: %d',
                    count($report->findings),
                    $counts[MigrationFinding::SEVERITY_CRITICAL],
                    $counts[MigrationFinding::SEVERITY_HIGH],
                    $counts[MigrationFinding::SEVERITY_MEDIUM],
                    $counts[MigrationFinding::SEVERITY_LOW],
                ));

                $rows = array_map(
                    static fn (MigrationFinding $finding): array => [
                        $finding->ruleId,
                        strtoupper($finding->severity),
                        basename($finding->file),
                        (string) $finding->line,
                        $finding->title,
                        $finding->suggestion,
                    ],
                    $report->findings,
                );

                $this->table(
                    ['Rule', 'Severity', 'File', 'Line', 'Title', 'Safe Rewrite'],
                    $rows,
                );
            }
        }

        return $report->meetsFailThreshold($failOn) ? self::FAILURE : self::SUCCESS;
    }

    private function resolvePath(string $path): ?string
    {
        if (file_exists($path)) {
            return $path;
        }

        $baseCandidate = base_path($path);
        if (file_exists($baseCandidate)) {
            return $baseCandidate;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function configuredIgnoredRules(): array
    {
        $configured = config('migration-lock-check.ignored_rules', []);
        if (!is_array($configured)) {
            return [];
        }

        return array_values(array_map(static fn (mixed $rule): string => (string) $rule, $configured));
    }

    private function outputError(string $message, bool $asJson): int
    {
        if ($asJson) {
            $this->line((string) json_encode([
                'error' => $message,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
