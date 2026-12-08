<?php

declare(strict_types=1);

namespace AdamBlansett\MigrationLockCheck\Services;

use AdamBlansett\MigrationLockCheck\Data\MigrationAuditReport;
use AdamBlansett\MigrationLockCheck\Data\MigrationFinding;

final class SarifFormatter
{
    public const SARIF_SCHEMA = 'https://json.schemastore.org/sarif-2.1.0.json';
    public const SARIF_VERSION = '2.1.0';
    public const TOOL_NAME = 'laravel-migration-lock-check';
    public const TOOL_INFORMATION_URI = 'https://github.com/adamblansett/laravel-migration-lock-check';

    /**
     * @var array<string, array{
     *     name: string,
     *     severity: string,
     *     level: 'error'|'warning'|'note',
     *     shortDescription: string,
     *     fullDescription: string,
     *     help: string,
     *     tags: list<string>
     * }>
     */
    private const RULE_CATALOG = [
        'LMIG-001' => [
            'name' => 'NonNullableColumnWithoutDefault',
            'severity' => MigrationFinding::SEVERITY_CRITICAL,
            'level' => 'error',
            'shortDescription' => 'Non-nullable column added without default',
            'fullDescription' => 'Adding a non-nullable column in Schema::table without ->nullable() or ->default(...) fails on populated tables or forces validation locks.',
            'help' => 'Add ->nullable() first, backfill existing rows in batched jobs, then enforce NOT NULL safely (e.g. NOT VALID check constraint in PostgreSQL) or provide ->default(...).',
            'tags' => ['database', 'migrations', 'zero-downtime', 'locking'],
        ],
        'LMIG-002' => [
            'name' => 'ColumnAlterationViaChange',
            'severity' => MigrationFinding::SEVERITY_CRITICAL,
            'level' => 'error',
            'shortDescription' => 'Column alteration via ->change() risks table rewrite lock',
            'fullDescription' => 'Calling ->change() alters an existing column in-place and can acquire an ACCESS EXCLUSIVE lock or trigger a full table rewrite.',
            'help' => 'Use expand-and-contract: add a new column with the target type, dual-write, backfill in batches, swap reads, then drop the old column later.',
            'tags' => ['database', 'migrations', 'zero-downtime', 'locking'],
        ],
        'LMIG-003' => [
            'name' => 'MissingLockTimeoutGuard',
            'severity' => MigrationFinding::SEVERITY_HIGH,
            'level' => 'error',
            'shortDescription' => 'DDL migration missing lock_timeout / statement_timeout guard',
            'fullDescription' => 'Running Schema::table or raw DDL without a lock/statement timeout guard can queue behind long queries and stall all subsequent application traffic.',
            'help' => "Set DB::statement(\"SET LOCAL lock_timeout = '2s'\"); (PostgreSQL) or DB::statement('SET SESSION lock_wait_timeout = 2'); (MySQL) before DDL statements.",
            'tags' => ['database', 'migrations', 'zero-downtime', 'timeouts'],
        ],
        'LMIG-004' => [
            'name' => 'ForeignKeyMissingIndex',
            'severity' => MigrationFinding::SEVERITY_MEDIUM,
            'level' => 'warning',
            'shortDescription' => 'Foreign key missing accompanying index',
            'fullDescription' => 'Foreign keys without an accompanying ->index() or ->unique() risk sequential scans and parent table lock contention.',
            'help' => 'Chain ->index() on the foreign key column or add $table->index(\'col\') inside the same Blueprint closure.',
            'tags' => ['database', 'migrations', 'indexing', 'performance'],
        ],
        'LMIG-005' => [
            'name' => 'EmbeddedDmlBackfillInMigration',
            'severity' => MigrationFinding::SEVERITY_HIGH,
            'level' => 'error',
            'shortDescription' => 'DML data backfill embedded inside schema migration',
            'fullDescription' => 'Executing DML backfills (DB::table()->update(), Model::chunk(), raw UPDATE/INSERT/DELETE) inside migration up() holds long transactions and row locks during deploys.',
            'help' => 'Move data backfills into an idempotent queued job or Artisan command executed outside schema migrations.',
            'tags' => ['database', 'migrations', 'zero-downtime', 'locking'],
        ],
        'LMIG-006' => [
            'name' => 'BlockingIndexCreation',
            'severity' => MigrationFinding::SEVERITY_HIGH,
            'level' => 'error',
            'shortDescription' => 'Index creation without concurrent or online algorithm',
            'fullDescription' => 'Creating indexes in PostgreSQL without CONCURRENTLY or in MySQL without ALGORITHM=INPLACE / LOCK=NONE / ->algorithm(\'inplace\') blocks concurrent writes.',
            'help' => 'Use CREATE INDEX CONCURRENTLY with public $withinTransaction = false; on PostgreSQL, or ->algorithm(\'inplace\') / ALGORITHM=INPLACE, LOCK=NONE on MySQL.',
            'tags' => ['database', 'migrations', 'zero-downtime', 'indexing'],
        ],
        'LMIG-007' => [
            'name' => 'DestructiveDropWithoutExpandContract',
            'severity' => MigrationFinding::SEVERITY_HIGH,
            'level' => 'error',
            'shortDescription' => 'Destructive drop without expand-contract annotation',
            'fullDescription' => 'Dropping columns or tables inside up() immediately breaks active application instances still selecting or writing those identifiers during rolling deployments.',
            'help' => 'Deploy application changes removing all references first, verify zero traffic, then annotate with // @expand-contract or // @migration-lock-ignore LMIG-007.',
            'tags' => ['database', 'migrations', 'zero-downtime', 'rolling-deploy'],
        ],
        'LMIG-008' => [
            'name' => 'InPlaceRenameBreaksRollingDeploy',
            'severity' => MigrationFinding::SEVERITY_HIGH,
            'level' => 'error',
            'shortDescription' => 'Column or table rename breaks rolling zero-downtime deploys',
            'fullDescription' => 'Renaming a column or table in place immediately breaks currently running pods querying the previous identifier.',
            'help' => 'Use expand-and-contract: add the new identifier, dual-write and backfill in batches, switch readers, then drop the old identifier in a follow-up release.',
            'tags' => ['database', 'migrations', 'zero-downtime', 'rolling-deploy'],
        ],
    ];

    public function __construct(
        private readonly ?string $basePath = null,
    ) {
    }

    public function toSarif(MigrationAuditReport $report): string
    {
        return json_encode(
            $this->toArray($report),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(MigrationAuditReport $report): array
    {
        $ruleIndices = $this->ruleIndexMap();

        $results = [];
        foreach ($report->findings as $finding) {
            $results[] = $this->formatResult($finding, $ruleIndices);
        }

        return [
            '$schema' => self::SARIF_SCHEMA,
            'version' => self::SARIF_VERSION,
            'runs' => [
                [
                    'tool' => [
                        'driver' => [
                            'name' => self::TOOL_NAME,
                            'informationUri' => self::TOOL_INFORMATION_URI,
                            'rules' => $this->buildRules(),
                        ],
                    ],
                    'invocations' => [
                        [
                            'executionSuccessful' => true,
                            'properties' => [
                                'driver' => $report->driver,
                                'filesScanned' => $report->filesScanned,
                                'totalFindings' => count($report->findings),
                            ],
                        ],
                    ],
                    'results' => $results,
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildRules(): array
    {
        $rules = [];

        foreach (self::RULE_CATALOG as $ruleId => $meta) {
            $rules[] = [
                'id' => $ruleId,
                'name' => $meta['name'],
                'shortDescription' => [
                    'text' => $meta['shortDescription'],
                ],
                'fullDescription' => [
                    'text' => $meta['fullDescription'],
                ],
                'helpUri' => self::TOOL_INFORMATION_URI . '#safety-rules-lmig-001--lmig-008',
                'help' => [
                    'text' => $meta['help'],
                    'markdown' => sprintf("**Safe Rewrite (%s):** %s", $ruleId, $meta['help']),
                ],
                'defaultConfiguration' => [
                    'level' => $meta['level'],
                ],
                'properties' => [
                    'tags' => $meta['tags'],
                    'precision' => 'high',
                    'severity' => $meta['severity'],
                    'problem.severity' => $meta['level'] === 'error' ? 'error' : 'warning',
                ],
            ];
        }

        return $rules;
    }

    /**
     * @param array<string, int> $ruleIndices
     * @return array<string, mixed>
     */
    private function formatResult(MigrationFinding $finding, array $ruleIndices): array
    {
        $uri = $this->normalizeUri($finding->file);
        $artifactLocation = ['uri' => $uri];
        if ($this->isRelativeUri($uri)) {
            $artifactLocation['uriBaseId'] = '%SRCROOT%';
        }

        $region = [
            'startLine' => max(1, $finding->line),
        ];
        if ($finding->snippet !== '') {
            $region['snippet'] = [
                'text' => $finding->snippet,
            ];
        }

        $messageText = $finding->suggestion !== ''
            ? $finding->message . ' Safe rewrite: ' . $finding->suggestion
            : $finding->message;

        $result = [
            'ruleId' => $finding->ruleId,
            'level' => $this->mapSeverityToSarifLevel($finding->severity),
            'message' => [
                'text' => $messageText,
            ],
            'locations' => [
                [
                    'physicalLocation' => [
                        'artifactLocation' => $artifactLocation,
                        'region' => $region,
                    ],
                ],
            ],
            'properties' => [
                'severity' => $finding->severity,
                'title' => $finding->title,
                'suggestion' => $finding->suggestion,
            ],
        ];

        if (isset($ruleIndices[$finding->ruleId])) {
            $result['ruleIndex'] = $ruleIndices[$finding->ruleId];
        }

        return $result;
    }

    /**
     * @return array<string, int>
     */
    private function ruleIndexMap(): array
    {
        $indices = [];
        $index = 0;
        foreach (array_keys(self::RULE_CATALOG) as $ruleId) {
            $indices[$ruleId] = $index++;
        }

        return $indices;
    }

    /**
     * @return 'error'|'warning'|'note'
     */
    private function mapSeverityToSarifLevel(string $severity): string
    {
        return match (strtolower(trim($severity))) {
            MigrationFinding::SEVERITY_CRITICAL, MigrationFinding::SEVERITY_HIGH => 'error',
            MigrationFinding::SEVERITY_MEDIUM => 'warning',
            default => 'note',
        };
    }

    private function normalizeUri(string $file): string
    {
        $normalized = str_replace('\\', '/', $file);

        $candidates = [];
        if ($this->basePath !== null && trim($this->basePath) !== '') {
            $candidates[] = $this->basePath;
        }
        $cwd = getcwd();
        if (is_string($cwd) && $cwd !== '') {
            $candidates[] = $cwd;
        }

        foreach ($candidates as $candidate) {
            $prefix = rtrim(str_replace('\\', '/', $candidate), '/');
            if ($prefix !== '' && str_starts_with($normalized, $prefix . '/')) {
                return substr($normalized, strlen($prefix) + 1);
            }
        }

        return $normalized;
    }

    private function isRelativeUri(string $uri): bool
    {
        if (str_starts_with($uri, '/')) {
            return false;
        }

        if (preg_match('/^[A-Za-z]:\//', $uri) === 1) {
            return false;
        }

        return !str_contains($uri, '://');
    }
}
