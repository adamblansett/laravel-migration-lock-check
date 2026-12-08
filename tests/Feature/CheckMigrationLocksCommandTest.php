<?php

declare(strict_types=1);

namespace AdamBlansett\MigrationLockCheck\Tests\Feature;

use AdamBlansett\MigrationLockCheck\Tests\TestCase;

final class CheckMigrationLocksCommandTest extends TestCase
{
    public function test_command_outputs_human_readable_table_and_exits_zero_without_fail_on(): void
    {
        $this->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('unsafe'),
            '--driver' => 'pgsql',
        ])
            ->expectsOutputToContain('Scanned 3 migration file(s) [driver: pgsql].')
            ->expectsOutputToContain('LMIG-001')
            ->expectsOutputToContain('LMIG-008')
            ->assertExitCode(0);
    }

    public function test_command_outputs_valid_json_report(): void
    {
        $exitCode = $this->withoutMockingConsoleOutput()->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('unsafe'),
            '--driver' => 'pgsql',
            '--json' => true,
        ]);

        $this->assertSame(0, $exitCode);

        $rawOutput = \Illuminate\Support\Facades\Artisan::output();
        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($rawOutput, true);

        $this->assertIsArray($decoded);
        $this->assertSame(3, $decoded['files_scanned']);
        $this->assertSame('pgsql', $decoded['driver']);
        $this->assertGreaterThanOrEqual(8, $decoded['total_findings']);
        $this->assertArrayHasKey('LMIG-001', $decoded['counts_by_rule']);
        $this->assertArrayHasKey('LMIG-008', $decoded['counts_by_rule']);
        $this->assertIsArray($decoded['findings']);
    }

    public function test_command_fail_on_exit_codes_for_critical_high_and_safe_fixtures(): void
    {
        // Unsafe fixture 1 has LMIG-001 (critical) -> fails on critical
        $this->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('unsafe/2026_01_01_000001_unsafe_add_non_nullable_and_change.php'),
            '--fail-on' => 'critical',
        ])->assertExitCode(1);

        // Unsafe fixture 3 only has high findings (LMIG-006/007/008) -> passes critical, fails high
        $this->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('unsafe/2026_01_01_000003_unsafe_index_drop_rename.php'),
            '--fail-on' => 'critical',
        ])->assertExitCode(0);

        $this->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('unsafe/2026_01_01_000003_unsafe_index_drop_rename.php'),
            '--fail-on' => 'high',
        ])->assertExitCode(1);

        // Safe zero-downtime fixtures pass even at --fail-on=low
        $this->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('safe'),
            '--fail-on' => 'low',
        ])
            ->expectsOutputToContain('No migration lock or zero-downtime safety issues detected.')
            ->assertExitCode(0);
    }

    public function test_command_rejects_invalid_fail_on_and_missing_path(): void
    {
        $this->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('safe'),
            '--fail-on' => 'blocker',
        ])->assertExitCode(1);

        $this->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('missing-dir'),
        ])->assertExitCode(1);
    }

    public function test_command_outputs_valid_sarif_report(): void
    {
        $exitCode = $this->withoutMockingConsoleOutput()->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('unsafe'),
            '--driver' => 'pgsql',
            '--sarif' => true,
        ]);

        $this->assertSame(0, $exitCode);

        $rawOutput = \Illuminate\Support\Facades\Artisan::output();
        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($rawOutput, true);

        $this->assertIsArray($decoded);
        $this->assertSame('2.1.0', $decoded['version']);
        $this->assertCount(1, $decoded['runs']);
        $this->assertCount(8, $decoded['runs'][0]['tool']['driver']['rules']);
        $this->assertSame(3, $decoded['runs'][0]['invocations'][0]['properties']['filesScanned']);
        $this->assertGreaterThanOrEqual(8, count($decoded['runs'][0]['results']));
    }

    public function test_command_sarif_respects_fail_on_exit_codes(): void
    {
        $failExitCode = $this->withoutMockingConsoleOutput()->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('unsafe'),
            '--driver' => 'pgsql',
            '--sarif' => true,
            '--fail-on' => 'critical',
        ]);

        $this->assertSame(1, $failExitCode);
        $failSarif = json_decode(\Illuminate\Support\Facades\Artisan::output(), true);
        $this->assertIsArray($failSarif);
        $this->assertSame('2.1.0', $failSarif['version']);
        $this->assertNotEmpty($failSarif['runs'][0]['results']);

        $safeExitCode = $this->withoutMockingConsoleOutput()->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('safe'),
            '--driver' => 'pgsql',
            '--sarif' => true,
            '--fail-on' => 'low',
        ]);

        $this->assertSame(0, $safeExitCode);
        $safeSarif = json_decode(\Illuminate\Support\Facades\Artisan::output(), true);
        $this->assertIsArray($safeSarif);
        $this->assertSame([], $safeSarif['runs'][0]['results']);
    }

    public function test_command_after_filters_grandfathered_migrations_and_updates_exit_codes(): void
    {
        // Only fixture 000001 has critical findings (LMIG-001/002); grandfathering it passes --fail-on=critical
        $this->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('unsafe'),
            '--after' => '2026_01_01_000001_unsafe_add_non_nullable_and_change.php',
            '--fail-on' => 'critical',
        ])
            ->expectsOutputToContain('Scanned 2 migration file(s) [driver: pgsql].')
            ->assertExitCode(0);

        // Fixtures 000002 & 000003 still contain high findings (LMIG-005..008), so --fail-on=high fails
        $this->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('unsafe'),
            '--after' => '2026_01_01_000001_unsafe_add_non_nullable_and_change.php',
            '--fail-on' => 'high',
        ])->assertExitCode(1);

        // Grandfathering through fixture 000003 leaves 0 files to scan and passes --fail-on=low
        $this->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('unsafe'),
            '--after' => '2026_01_01_000003_unsafe_index_drop_rename.php',
            '--fail-on' => 'low',
        ])
            ->expectsOutputToContain('Scanned 0 migration file(s) [driver: pgsql].')
            ->expectsOutputToContain('No migration lock or zero-downtime safety issues detected.')
            ->assertExitCode(0);
    }

    public function test_command_rejects_conflicting_json_and_sarif_flags(): void
    {
        $exitCode = $this->withoutMockingConsoleOutput()->artisan('migrate:lock-check', [
            '--path' => $this->fixturePath('safe'),
            '--json' => true,
            '--sarif' => true,
        ]);

        $this->assertSame(1, $exitCode);
        $decoded = json_decode(\Illuminate\Support\Facades\Artisan::output(), true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('error', $decoded);
    }
}
