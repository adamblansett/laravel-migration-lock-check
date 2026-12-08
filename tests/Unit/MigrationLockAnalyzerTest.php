<?php

declare(strict_types=1);

namespace AdamBlansett\MigrationLockCheck\Tests\Unit;

use AdamBlansett\MigrationLockCheck\Data\MigrationAuditReport;
use AdamBlansett\MigrationLockCheck\Data\MigrationFinding;
use AdamBlansett\MigrationLockCheck\Services\MigrationLockAnalyzer;
use AdamBlansett\MigrationLockCheck\Tests\TestCase;
use InvalidArgumentException;

final class MigrationLockAnalyzerTest extends TestCase
{
    public function test_detects_non_nullable_column_change_and_missing_timeout_guard(): void
    {
        $analyzer = new MigrationLockAnalyzer();
        $findings = $analyzer->analyzeFile(
            $this->fixturePath('unsafe/2026_01_01_000001_unsafe_add_non_nullable_and_change.php'),
        );

        $ruleIds = array_map(static fn (MigrationFinding $f): string => $f->ruleId, $findings);

        $this->assertContains('LMIG-001', $ruleIds);
        $this->assertContains('LMIG-002', $ruleIds);
        $this->assertContains('LMIG-003', $ruleIds);

        // Multi-line ->nullable() on `notes` must not trigger a second LMIG-001
        $lmig001 = array_values(array_filter(
            $findings,
            static fn (MigrationFinding $f): bool => $f->ruleId === 'LMIG-001',
        ));
        $this->assertCount(1, $lmig001);
        $this->assertSame(MigrationFinding::SEVERITY_CRITICAL, $lmig001[0]->severity);
        $this->assertStringContainsString('tax_code', $lmig001[0]->snippet);
        $this->assertStringContainsString('->nullable()', $lmig001[0]->suggestion);
    }

    public function test_detects_unindexed_foreign_keys_and_embedded_dml_backfills(): void
    {
        $analyzer = new MigrationLockAnalyzer();
        $findings = $analyzer->analyzeFile(
            $this->fixturePath('unsafe/2026_01_01_000002_unsafe_fk_and_backfill.php'),
        );

        $lmig004 = array_values(array_filter(
            $findings,
            static fn (MigrationFinding $f): bool => $f->ruleId === 'LMIG-004',
        ));
        $lmig005 = array_values(array_filter(
            $findings,
            static fn (MigrationFinding $f): bool => $f->ruleId === 'LMIG-005',
        ));
        $lmig003 = array_values(array_filter(
            $findings,
            static fn (MigrationFinding $f): bool => $f->ruleId === 'LMIG-003',
        ));

        // Has SET LOCAL lock_timeout = '2s', so LMIG-003 must not fire
        $this->assertCount(0, $lmig003);
        // Both organization_id (constrained without index) and owner_id (foreign without index)
        $this->assertCount(2, $lmig004);
        // Both DB::table()->update() and Order::chunk()
        $this->assertCount(2, $lmig005);
    }

    public function test_recognizes_explicit_index_declared_after_foreign_key(): void
    {
        $source = <<<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memberships', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->foreign('user_id')->references('id')->on('users');
            $table->index('user_id');
        });
    }
};
PHP;

        $analyzer = new MigrationLockAnalyzer();
        $findings = $analyzer->analyzeSource($source);

        $this->assertSame([], $findings);
    }

    public function test_detects_blocking_create_index_destructive_drops_and_renames(): void
    {
        $analyzer = new MigrationLockAnalyzer();
        $findings = $analyzer->analyzeFile(
            $this->fixturePath('unsafe/2026_01_01_000003_unsafe_index_drop_rename.php'),
        );

        $ruleIds = array_map(static fn (MigrationFinding $f): string => $f->ruleId, $findings);

        $this->assertContains('LMIG-006', $ruleIds);
        $this->assertContains('LMIG-007', $ruleIds);
        $this->assertContains('LMIG-008', $ruleIds);
        $this->assertNotContains('LMIG-003', $ruleIds);

        // Expect 2 LMIG-007 (dropColumn + Schema::dropIfExists) and 2 LMIG-008 (renameColumn + Schema::rename)
        $counts = array_count_values($ruleIds);
        $this->assertSame(1, $counts['LMIG-006']);
        $this->assertSame(2, $counts['LMIG-007']);
        $this->assertSame(2, $counts['LMIG-008']);
    }

    public function test_safe_zero_downtime_migration_has_zero_findings(): void
    {
        $analyzer = new MigrationLockAnalyzer();
        $report = $analyzer->analyzePath($this->fixturePath('safe'));

        $this->assertSame(2, $report->filesScanned);
        $this->assertSame([], $report->findings);
        $this->assertFalse($report->hasFindings());
        $this->assertFalse($report->meetsFailThreshold('low'));
    }

    public function test_expand_contract_annotation_suppresses_destructive_drop(): void
    {
        $analyzer = new MigrationLockAnalyzer();
        $findings = $analyzer->analyzeFile(
            $this->fixturePath('safe/2026_01_02_000002_safe_annotated_drop.php'),
        );

        $this->assertSame([], $findings);
    }

    public function test_mysql_driver_checks_online_algorithms_and_lock_wait_timeout(): void
    {
        $analyzer = new MigrationLockAnalyzer(defaultDriver: 'mysql');
        $findings = $analyzer->analyzeFile(
            $this->fixturePath('mysql/2026_01_03_000001_mysql_lock_patterns.php'),
            driver: 'mysql',
        );

        $ruleIds = array_map(static fn (MigrationFinding $f): string => $f->ruleId, $findings);

        $this->assertNotContains('LMIG-003', $ruleIds);
        $this->assertSame(['LMIG-006', 'LMIG-006'], $ruleIds);

        $safeMysql = <<<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET SESSION lock_wait_timeout = 2');

        Schema::table('payments', function (Blueprint $table): void {
            $table->index('reference_id')->algorithm('inplace');
        });

        DB::statement('CREATE INDEX idx_payments_status ON payments (status) ALGORITHM=INPLACE LOCK=NONE');
    }
};
PHP;

        $this->assertSame([], $analyzer->analyzeSource($safeMysql, driver: 'mysql'));
    }

    public function test_ignored_rules_and_disable_lock_timeout_options_filter_findings(): void
    {
        $analyzer = new MigrationLockAnalyzer();
        $findings = $analyzer->analyzeFile(
            filePath: $this->fixturePath('unsafe/2026_01_01_000001_unsafe_add_non_nullable_and_change.php'),
            requireLockTimeout: false,
            ignoredRules: ['LMIG-002'],
        );

        $ruleIds = array_map(static fn (MigrationFinding $f): string => $f->ruleId, $findings);

        $this->assertSame(['LMIG-001'], $ruleIds);
    }

    public function test_ignores_comments_and_handles_report_severity_thresholds(): void
    {
        $source = <<<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Schema::table('users', fn ($table) => $table->dropColumn('x'));
        /* DB::statement('CREATE INDEX idx_bad ON users (email)'); */
    }
};
PHP;

        $analyzer = new MigrationLockAnalyzer();
        $this->assertSame([], $analyzer->analyzeSource($source));

        $report = new MigrationAuditReport(
            filesScanned: 1,
            driver: 'pgsql',
            findings: [
                new MigrationFinding(
                    ruleId: 'LMIG-004',
                    severity: MigrationFinding::SEVERITY_MEDIUM,
                    file: 'test.php',
                    line: 10,
                    title: 'FK missing index',
                    message: 'Missing index',
                    snippet: '$table->foreignId("a")->constrained();',
                    suggestion: 'Add ->index()',
                ),
            ],
        );

        $this->assertFalse($report->meetsFailThreshold(null));
        $this->assertFalse($report->meetsFailThreshold('critical'));
        $this->assertFalse($report->meetsFailThreshold('high'));
        $this->assertTrue($report->meetsFailThreshold('medium'));
        $this->assertTrue($report->meetsFailThreshold('low'));
    }

    public function test_throws_on_invalid_driver_or_missing_path(): void
    {
        $analyzer = new MigrationLockAnalyzer();

        $this->expectException(InvalidArgumentException::class);
        $analyzer->analyzePath($this->fixturePath('does-not-exist'));
    }

    public function test_analyze_directory_scans_directory_and_rejects_non_directory(): void
    {
        $analyzer = new MigrationLockAnalyzer();
        $report = $analyzer->analyzeDirectory($this->fixturePath('unsafe'));

        $this->assertSame(3, $report->filesScanned);
        $this->assertTrue($report->hasFindings());

        $this->expectException(InvalidArgumentException::class);
        $analyzer->analyzeDirectory(
            $this->fixturePath('unsafe/2026_01_01_000001_unsafe_add_non_nullable_and_change.php'),
        );
    }

    public function test_after_filter_excludes_legacy_migrations_lexically(): void
    {
        $analyzer = new MigrationLockAnalyzer();

        $afterFirst = $analyzer->analyzeDirectory(
            directory: $this->fixturePath('unsafe'),
            after: '2026_01_01_000001_unsafe_add_non_nullable_and_change.php',
        );
        $this->assertSame(2, $afterFirst->filesScanned);
        $ruleIdsAfterFirst = array_values(array_unique(array_map(
            static fn (MigrationFinding $f): string => $f->ruleId,
            $afterFirst->findings,
        )));
        $this->assertNotContains('LMIG-001', $ruleIdsAfterFirst);
        $this->assertNotContains('LMIG-002', $ruleIdsAfterFirst);
        $this->assertContains('LMIG-004', $ruleIdsAfterFirst);
        $this->assertContains('LMIG-008', $ruleIdsAfterFirst);

        $afterAll = $analyzer->analyzeDirectory(
            directory: $this->fixturePath('unsafe'),
            after: '2026_01_01_000003_unsafe_index_drop_rename.php',
        );
        $this->assertSame(0, $afterAll->filesScanned);
        $this->assertSame([], $afterAll->findings);
    }

    public function test_after_filter_normalizes_path_input_and_ignores_blank_cutoff(): void
    {
        $analyzer = new MigrationLockAnalyzer();

        $withPathCutoff = $analyzer->analyzePath(
            path: $this->fixturePath('unsafe'),
            after: 'database/migrations/2026_01_01_000002_unsafe_fk_and_backfill.php',
        );
        $this->assertSame(1, $withPathCutoff->filesScanned);
        $files = array_values(array_unique(array_map(
            static fn (MigrationFinding $f): string => basename($f->file),
            $withPathCutoff->findings,
        )));
        $this->assertSame(['2026_01_01_000003_unsafe_index_drop_rename.php'], $files);

        $withBlankCutoff = $analyzer->analyzePath(
            path: $this->fixturePath('unsafe'),
            after: '   ',
        );
        $this->assertSame(3, $withBlankCutoff->filesScanned);
    }
}
