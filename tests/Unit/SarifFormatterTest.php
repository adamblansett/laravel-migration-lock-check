<?php

declare(strict_types=1);

namespace AdamBlansett\MigrationLockCheck\Tests\Unit;

use AdamBlansett\MigrationLockCheck\Data\MigrationAuditReport;
use AdamBlansett\MigrationLockCheck\Data\MigrationFinding;
use AdamBlansett\MigrationLockCheck\Services\MigrationLockAnalyzer;
use AdamBlansett\MigrationLockCheck\Services\SarifFormatter;
use AdamBlansett\MigrationLockCheck\Tests\TestCase;

final class SarifFormatterTest extends TestCase
{
    public function test_generates_valid_sarif_210_envelope_and_all_eight_rule_definitions(): void
    {
        $formatter = new SarifFormatter();
        $report = new MigrationAuditReport(
            filesScanned: 2,
            driver: 'pgsql',
            findings: [],
        );

        $json = $formatter->toSarif($report);
        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($json, true);

        $this->assertIsArray($decoded);
        $this->assertSame(SarifFormatter::SARIF_SCHEMA, $decoded['$schema']);
        $this->assertSame('2.1.0', $decoded['version']);
        $this->assertCount(1, $decoded['runs']);

        $driver = $decoded['runs'][0]['tool']['driver'];
        $this->assertSame('laravel-migration-lock-check', $driver['name']);
        $this->assertSame('https://github.com/adamblansett/laravel-migration-lock-check', $driver['informationUri']);
        $this->assertCount(8, $driver['rules']);

        $ruleIds = array_column($driver['rules'], 'id');
        $this->assertSame([
            'LMIG-001',
            'LMIG-002',
            'LMIG-003',
            'LMIG-004',
            'LMIG-005',
            'LMIG-006',
            'LMIG-007',
            'LMIG-008',
        ], $ruleIds);

        foreach ($driver['rules'] as $rule) {
            $this->assertNotEmpty($rule['name']);
            $this->assertNotEmpty($rule['shortDescription']['text']);
            $this->assertNotEmpty($rule['fullDescription']['text']);
            $this->assertNotEmpty($rule['help']['text']);
            $this->assertContains($rule['defaultConfiguration']['level'], ['error', 'warning', 'note']);
            $this->assertContains('migrations', $rule['properties']['tags']);
        }
    }

    public function test_maps_findings_severities_locations_and_suggestions_to_sarif_results(): void
    {
        $formatter = new SarifFormatter();
        $report = new MigrationAuditReport(
            filesScanned: 1,
            driver: 'pgsql',
            findings: [
                new MigrationFinding(
                    ruleId: 'LMIG-001',
                    severity: MigrationFinding::SEVERITY_CRITICAL,
                    file: 'database/migrations/2026_01_01_000001_add_tax_code.php',
                    line: 12,
                    title: 'Non-nullable column added without default',
                    message: 'Adding non-nullable column fails on populated tables.',
                    snippet: '$table->string(\'tax_code\');',
                    suggestion: 'Add ->nullable() first.',
                ),
                new MigrationFinding(
                    ruleId: 'LMIG-004',
                    severity: MigrationFinding::SEVERITY_MEDIUM,
                    file: 'database/migrations/2026_01_01_000001_add_tax_code.php',
                    line: 18,
                    title: 'Foreign key missing index',
                    message: 'Missing accompanying index.',
                    snippet: '$table->foreignId(\'org_id\')->constrained();',
                    suggestion: 'Chain ->index().',
                ),
                new MigrationFinding(
                    ruleId: 'LMIG-003',
                    severity: MigrationFinding::SEVERITY_LOW,
                    file: 'database/migrations/2026_01_01_000001_add_tax_code.php',
                    line: 0,
                    title: 'Low severity note',
                    message: 'Informational message.',
                    snippet: '',
                    suggestion: '',
                ),
            ],
        );

        $decoded = json_decode($formatter->toSarif($report), true);
        $this->assertIsArray($decoded);

        $results = $decoded['runs'][0]['results'];
        $this->assertCount(3, $results);

        $this->assertSame('LMIG-001', $results[0]['ruleId']);
        $this->assertSame(0, $results[0]['ruleIndex']);
        $this->assertSame('error', $results[0]['level']);
        $this->assertStringContainsString('Safe rewrite: Add ->nullable() first.', $results[0]['message']['text']);
        $this->assertSame(12, $results[0]['locations'][0]['physicalLocation']['region']['startLine']);
        $this->assertSame('$table->string(\'tax_code\');', $results[0]['locations'][0]['physicalLocation']['region']['snippet']['text']);

        $this->assertSame('LMIG-004', $results[1]['ruleId']);
        $this->assertSame(3, $results[1]['ruleIndex']);
        $this->assertSame('warning', $results[1]['level']);

        $this->assertSame('note', $results[2]['level']);
        $this->assertSame(1, $results[2]['locations'][0]['physicalLocation']['region']['startLine']);
        $this->assertArrayNotHasKey('snippet', $results[2]['locations'][0]['physicalLocation']['region']);
    }

    public function test_normalizes_windows_paths_and_strips_base_path_for_relative_uris(): void
    {
        $formatter = new SarifFormatter(basePath: 'C:\\workspace\\my-laravel-app');
        $report = new MigrationAuditReport(
            filesScanned: 2,
            driver: 'pgsql',
            findings: [
                new MigrationFinding(
                    ruleId: 'LMIG-002',
                    severity: MigrationFinding::SEVERITY_CRITICAL,
                    file: 'C:\\workspace\\my-laravel-app\\database\\migrations\\2026_01_02_000000_alter_col.php',
                    line: 16,
                    title: 'Column alteration via ->change()',
                    message: 'Table rewrite risk.',
                    snippet: '$table->text(\'summary\')->change();',
                    suggestion: 'Use expand-and-contract.',
                ),
                new MigrationFinding(
                    ruleId: 'LMIG-005',
                    severity: MigrationFinding::SEVERITY_HIGH,
                    file: 'D:\\external\\migrations\\2026_01_03_000000_backfill.php',
                    line: 20,
                    title: 'DML backfill',
                    message: 'Backfill in up().',
                    snippet: 'DB::table(\'users\')->update([\'x\' => 1]);',
                    suggestion: 'Move to queued job.',
                ),
            ],
        );

        $decoded = json_decode($formatter->toSarif($report), true);
        $this->assertIsArray($decoded);

        $relativeLoc = $decoded['runs'][0]['results'][0]['locations'][0]['physicalLocation']['artifactLocation'];
        $this->assertSame('database/migrations/2026_01_02_000000_alter_col.php', $relativeLoc['uri']);
        $this->assertSame('%SRCROOT%', $relativeLoc['uriBaseId']);

        $externalLoc = $decoded['runs'][0]['results'][1]['locations'][0]['physicalLocation']['artifactLocation'];
        $this->assertSame('D:/external/migrations/2026_01_03_000000_backfill.php', $externalLoc['uri']);
        $this->assertArrayNotHasKey('uriBaseId', $externalLoc);
    }

    public function test_formats_empty_report_with_zero_results_and_invocation_metadata(): void
    {
        $formatter = new SarifFormatter();
        $report = new MigrationAuditReport(
            filesScanned: 5,
            driver: 'mysql',
            findings: [],
        );

        $decoded = json_decode($formatter->toSarif($report), true);
        $this->assertIsArray($decoded);

        $run = $decoded['runs'][0];
        $this->assertSame([], $run['results']);
        $this->assertTrue($run['invocations'][0]['executionSuccessful']);
        $this->assertSame('mysql', $run['invocations'][0]['properties']['driver']);
        $this->assertSame(5, $run['invocations'][0]['properties']['filesScanned']);
        $this->assertSame(0, $run['invocations'][0]['properties']['totalFindings']);
    }

    public function test_formats_real_analyzer_directory_report_covering_all_eight_rules(): void
    {
        $analyzer = new MigrationLockAnalyzer();
        $report = $analyzer->analyzeDirectory($this->fixturePath('unsafe'));
        $formatter = new SarifFormatter(basePath: dirname(__DIR__, 2));

        $decoded = json_decode($formatter->toSarif($report), true);
        $this->assertIsArray($decoded);

        $results = $decoded['runs'][0]['results'];
        $foundRuleIds = array_values(array_unique(array_column($results, 'ruleId')));
        sort($foundRuleIds);

        $this->assertSame([
            'LMIG-001',
            'LMIG-002',
            'LMIG-003',
            'LMIG-004',
            'LMIG-005',
            'LMIG-006',
            'LMIG-007',
            'LMIG-008',
        ], $foundRuleIds);

        foreach ($results as $result) {
            $uri = $result['locations'][0]['physicalLocation']['artifactLocation']['uri'];
            $this->assertStringStartsWith('tests/Fixtures/unsafe/', $uri);
            $this->assertStringNotContainsString('\\', $uri);
        }
    }
}
