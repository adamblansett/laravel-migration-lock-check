<?php

declare(strict_types=1);

namespace AdamBlansett\MigrationLockCheck\Services;

use AdamBlansett\MigrationLockCheck\Data\MigrationAuditReport;
use AdamBlansett\MigrationLockCheck\Data\MigrationFinding;
use InvalidArgumentException;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class MigrationLockAnalyzer
{
    public const SUPPORTED_DRIVERS = ['pgsql', 'mysql'];

    /** @var list<string> */
    private const COLUMN_METHODS = [
        'biginteger',
        'binary',
        'boolean',
        'char',
        'date',
        'datetime',
        'datetimetz',
        'decimal',
        'double',
        'enum',
        'float',
        'foreignid',
        'foreignidfor',
        'foreignulid',
        'foreignuuid',
        'geography',
        'geometry',
        'integer',
        'ipaddress',
        'json',
        'jsonb',
        'longtext',
        'macaddress',
        'mediuminteger',
        'mediumtext',
        'morphs',
        'smallinteger',
        'set',
        'string',
        'text',
        'time',
        'timetz',
        'timestamp',
        'timestamptz',
        'tinyinteger',
        'tinytext',
        'ulid',
        'unsignedbiginteger',
        'unsignedinteger',
        'unsignedmediuminteger',
        'unsignedsmallinteger',
        'unsignedtinyinteger',
        'uuid',
        'vector',
        'year',
    ];

    /** @var list<string> */
    private const CONTROL_KEYWORDS = [
        'if',
        'elseif',
        'else',
        'try',
        'catch',
        'finally',
        'for',
        'foreach',
        'while',
        'switch',
    ];

    /**
     * @param list<string> $defaultIgnoredRules
     */
    public function __construct(
        private readonly string $defaultDriver = 'pgsql',
        private readonly bool $defaultRequireLockTimeout = true,
        private readonly array $defaultIgnoredRules = [],
    ) {
        $this->assertValidDriver($this->defaultDriver);
    }

    /**
     * @param list<string>|null $ignoredRules
     */
    public function analyzeDirectory(
        string $directory,
        ?string $driver = null,
        ?bool $requireLockTimeout = null,
        ?array $ignoredRules = null,
        ?string $after = null,
    ): MigrationAuditReport {
        if (!is_dir($directory)) {
            throw new InvalidArgumentException("Migration directory does not exist: {$directory}");
        }

        return $this->analyzePath(
            path: $directory,
            driver: $driver,
            requireLockTimeout: $requireLockTimeout,
            ignoredRules: $ignoredRules,
            after: $after,
        );
    }

    /**
     * @param list<string>|null $ignoredRules
     */
    public function analyzePath(
        string $path,
        ?string $driver = null,
        ?bool $requireLockTimeout = null,
        ?array $ignoredRules = null,
        ?string $after = null,
    ): MigrationAuditReport {
        $resolvedDriver = $this->normalizeDriver($driver ?? $this->defaultDriver);
        $resolvedRequireTimeout = $requireLockTimeout ?? $this->defaultRequireLockTimeout;
        $resolvedIgnored = $this->normalizeIgnoredRules($ignoredRules ?? $this->defaultIgnoredRules);

        if (!file_exists($path)) {
            throw new InvalidArgumentException("Migration path does not exist: {$path}");
        }

        $files = $this->collectPhpFiles($path, $after);
        $findings = [];

        foreach ($files as $file) {
            $fileFindings = $this->analyzeFile(
                filePath: $file,
                driver: $resolvedDriver,
                requireLockTimeout: $resolvedRequireTimeout,
                ignoredRules: $resolvedIgnored,
            );
            foreach ($fileFindings as $finding) {
                $findings[] = $finding;
            }
        }

        usort(
            $findings,
            static fn (MigrationFinding $a, MigrationFinding $b): int => [$a->file, $a->line, $a->ruleId]
                <=> [$b->file, $b->line, $b->ruleId],
        );

        return new MigrationAuditReport(
            filesScanned: count($files),
            driver: $resolvedDriver,
            findings: $findings,
        );
    }

    /**
     * @param list<string>|null $ignoredRules
     * @return list<MigrationFinding>
     */
    public function analyzeFile(
        string $filePath,
        ?string $driver = null,
        ?bool $requireLockTimeout = null,
        ?array $ignoredRules = null,
    ): array {
        if (!is_file($filePath)) {
            throw new InvalidArgumentException("Migration file does not exist: {$filePath}");
        }

        $source = file_get_contents($filePath);
        if ($source === false) {
            throw new InvalidArgumentException("Unable to read migration file: {$filePath}");
        }

        return $this->analyzeSource(
            source: $source,
            filePath: $filePath,
            driver: $driver,
            requireLockTimeout: $requireLockTimeout,
            ignoredRules: $ignoredRules,
        );
    }

    /**
     * @param list<string>|null $ignoredRules
     * @return list<MigrationFinding>
     */
    public function analyzeSource(
        string $source,
        string $filePath = 'migration.php',
        ?string $driver = null,
        ?bool $requireLockTimeout = null,
        ?array $ignoredRules = null,
    ): array {
        $resolvedDriver = $this->normalizeDriver($driver ?? $this->defaultDriver);
        $resolvedRequireTimeout = $requireLockTimeout ?? $this->defaultRequireLockTimeout;
        $resolvedIgnored = $this->normalizeIgnoredRules($ignoredRules ?? $this->defaultIgnoredRules);

        $tokens = PhpToken::tokenize($source);
        $lines = preg_split("/\r\n|\n|\r/", $source) ?: [];
        $commentsByLine = $this->extractCommentsByLine($tokens);
        $upTokens = $this->extractUpMethodTokens($tokens) ?? $tokens;

        $state = [
            'file' => $filePath,
            'driver' => $resolvedDriver,
            'lines' => $lines,
            'comments' => $commentsByLine,
            'has_timeout_guard' => false,
            'ddl_statements' => [],
            'findings' => [],
        ];

        $statements = $this->splitStatements($upTokens);
        $this->processStatements($statements, $state);

        if ($resolvedRequireTimeout && !$state['has_timeout_guard'] && $state['ddl_statements'] !== []) {
            $firstDdl = $state['ddl_statements'][0];
            $state['findings'][] = $this->buildTimeoutFinding(
                file: $filePath,
                driver: $resolvedDriver,
                line: $firstDdl['line'],
                snippet: $firstDdl['snippet'],
            );
        }

        $filtered = [];
        foreach ($state['findings'] as $finding) {
            if (in_array($finding->ruleId, $resolvedIgnored, true)) {
                continue;
            }
            if ($this->isSuppressedByComment($finding->ruleId, $finding->line, $commentsByLine)) {
                continue;
            }
            $filtered[] = $finding;
        }

        usort(
            $filtered,
            static fn (MigrationFinding $a, MigrationFinding $b): int => [$a->line, $a->ruleId]
                <=> [$b->line, $b->ruleId],
        );

        return $filtered;
    }

    /**
     * @param list<list<PhpToken>> $statements
     * @param array<string, mixed> $state
     */
    private function processStatements(array $statements, array &$state): void
    {
        foreach ($statements as $statement) {
            $code = $this->stripTrivia($statement);
            if ($code === []) {
                continue;
            }

            if ($this->isControlBlock($code)) {
                $bodyTokens = $this->extractFirstBraceBlock($statement);
                if ($bodyTokens !== null) {
                    $this->processStatements($this->splitStatements($bodyTokens), $state);
                }
                continue;
            }

            $schemaCall = $this->matchSchemaClosureCall($code);
            if ($schemaCall !== null) {
                $line = $code[0]->line;
                if ($schemaCall['mode'] === 'table') {
                    $state['ddl_statements'][] = [
                        'line' => $line,
                        'snippet' => $this->lineSnippet($state['lines'], $line),
                    ];
                }

                $innerStatements = $this->splitStatements($schemaCall['body_tokens']);
                $this->analyzeBlueprintBlock(
                    mode: $schemaCall['mode'],
                    blueprintVar: $schemaCall['blueprint_var'],
                    statements: $innerStatements,
                    state: $state,
                );
                continue;
            }

            $transactionBody = $this->matchTransactionClosure($code);
            if ($transactionBody !== null) {
                $this->processStatements($this->splitStatements($transactionBody), $state);
                continue;
            }

            $this->analyzeGeneralStatement($code, $state);
        }
    }

    /**
     * @param list<list<PhpToken>> $statements
     * @param array<string, mixed> $state
     */
    private function analyzeBlueprintBlock(
        string $mode,
        string $blueprintVar,
        array $statements,
        array &$state,
    ): void {
        /** @var array<string, bool> $indexedColumns */
        $indexedColumns = [];
        /** @var list<array{column: string, line: int}> $foreignKeys */
        $foreignKeys = [];

        foreach ($statements as $statement) {
            $code = $this->stripTrivia($statement);
            if ($code === []) {
                continue;
            }

            if ($this->isControlBlock($code)) {
                $bodyTokens = $this->extractFirstBraceBlock($statement);
                if ($bodyTokens !== null) {
                    $this->analyzeBlueprintBlock($mode, $blueprintVar, $this->splitStatements($bodyTokens), $state);
                }
                continue;
            }

            $chain = $this->parseBlueprintChain($code, $blueprintVar);
            if ($chain === []) {
                $this->analyzeGeneralStatement($code, $state);
                continue;
            }

            $callNames = array_map(static fn (array $call): string => $call['name'], $chain);
            $firstCall = $chain[0];
            $statementLine = $firstCall['line'];
            $snippet = $this->lineSnippet($state['lines'], $statementLine);

            // Track standalone indexes ($table->index('col'), $table->unique('col'), $table->primary('col'))
            if (in_array($firstCall['name'], ['index', 'unique', 'primary'], true)) {
                foreach ($this->extractColumnNamesFromArg($firstCall['args'][0] ?? []) as $col) {
                    $indexedColumns[$col] = true;
                }

                if (
                    $state['driver'] === 'mysql'
                    && $mode === 'table'
                    && in_array($firstCall['name'], ['index', 'unique'], true)
                    && !$this->hasOnlineMysqlAlgorithm($chain)
                ) {
                    $state['findings'][] = new MigrationFinding(
                        ruleId: 'LMIG-006',
                        severity: MigrationFinding::SEVERITY_HIGH,
                        file: $state['file'],
                        line: $statementLine,
                        title: 'Table index creation without MySQL online algorithm',
                        message: "Adding index via \$table->{$firstCall['original']}() on an existing table in MySQL without ->algorithm('inplace') risks table copy locks.",
                        snippet: $snippet,
                        suggestion: "Chain ->algorithm('inplace') on the index definition or run an explicit ALTER TABLE ... ALGORITHM=INPLACE, LOCK=NONE statement.",
                    );
                }
            }

            // Track chained ->index() / ->unique() / ->primary() on column definitions
            $hasChainedIndex = $this->chainHasAny($callNames, ['index', 'unique', 'primary']);
            if ($hasChainedIndex) {
                $colName = $this->resolveBlueprintColumnName($firstCall);
                if ($colName !== null) {
                    $indexedColumns[$colName] = true;
                }
            }

            // Track foreign key definitions for LMIG-004
            if ($firstCall['name'] === 'foreign') {
                foreach ($this->extractColumnNamesFromArg($firstCall['args'][0] ?? []) as $col) {
                    $foreignKeys[] = ['column' => $col, 'line' => $statementLine];
                }
            } elseif (
                in_array($firstCall['name'], ['foreignid', 'foreignuuid', 'foreignulid', 'foreignidfor'], true)
                && in_array('constrained', $callNames, true)
                && !$hasChainedIndex
            ) {
                $colName = $this->resolveBlueprintColumnName($firstCall);
                if ($colName !== null) {
                    $foreignKeys[] = ['column' => $colName, 'line' => $statementLine];
                }
            }

            // LMIG-002: ->change() column alteration
            if (in_array('change', $callNames, true)) {
                $changeCall = $this->findCall($chain, 'change');
                $changeLine = $changeCall['line'] ?? $statementLine;
                $state['findings'][] = new MigrationFinding(
                    ruleId: 'LMIG-002',
                    severity: MigrationFinding::SEVERITY_CRITICAL,
                    file: $state['file'],
                    line: $changeLine,
                    title: 'Column alteration via ->change() risks table rewrite lock',
                    message: 'Calling ->change() alters an existing column in-place and can acquire an ACCESS EXCLUSIVE lock / full table rewrite.',
                    snippet: $this->lineSnippet($state['lines'], $changeLine),
                    suggestion: 'Use expand-and-contract: add a new column with the target type, dual-write, backfill in batches, swap reads, then drop the old column later.',
                );
            }

            // LMIG-001: Non-nullable column added in Schema::table without default
            if (
                $mode === 'table'
                && in_array($firstCall['name'], self::COLUMN_METHODS, true)
                && !in_array('change', $callNames, true)
                && !$this->isNullableChain($chain)
                && !$this->chainHasAny($callNames, ['default', 'usecurrent', 'usecurrentonupdate', 'storedas', 'virtualas'])
            ) {
                $state['findings'][] = new MigrationFinding(
                    ruleId: 'LMIG-001',
                    severity: MigrationFinding::SEVERITY_CRITICAL,
                    file: $state['file'],
                    line: $statementLine,
                    title: 'Non-nullable column added without default',
                    message: "Adding non-nullable column via \$table->{$firstCall['original']}() on an existing table without ->nullable() or ->default(...) fails on populated tables or forces validation locks.",
                    snippet: $snippet,
                    suggestion: 'Add ->nullable() first, backfill existing rows in batched jobs, then enforce NOT NULL safely (e.g. NOT VALID check constraint in PostgreSQL) or provide ->default(...).',
                );
            }

            // LMIG-007: Destructive dropColumn / dropConstrainedForeignId
            if ($this->chainHasAny($callNames, ['dropcolumn', 'dropconstrainedforeignid'])) {
                $dropCall = $this->findCall($chain, 'dropcolumn') ?? $this->findCall($chain, 'dropconstrainedforeignid');
                $dropLine = $dropCall['line'] ?? $statementLine;
                $state['findings'][] = new MigrationFinding(
                    ruleId: 'LMIG-007',
                    severity: MigrationFinding::SEVERITY_HIGH,
                    file: $state['file'],
                    line: $dropLine,
                    title: 'Destructive column drop without expand-contract annotation',
                    message: 'Dropping a column immediately breaks active application instances still selecting or writing that column during rolling deploys.',
                    snippet: $this->lineSnippet($state['lines'], $dropLine),
                    suggestion: 'Remove all application references first (expand-contract), deploy, verify zero usage, then annotate with // @expand-contract or // @migration-lock-ignore LMIG-007.',
                );
            }

            // LMIG-008: renameColumn / rename
            if ($this->chainHasAny($callNames, ['renamecolumn', 'rename'])) {
                $renameCall = $this->findCall($chain, 'renamecolumn') ?? $this->findCall($chain, 'rename');
                $renameLine = $renameCall['line'] ?? $statementLine;
                $state['findings'][] = new MigrationFinding(
                    ruleId: 'LMIG-008',
                    severity: MigrationFinding::SEVERITY_HIGH,
                    file: $state['file'],
                    line: $renameLine,
                    title: 'Column or table rename breaks rolling zero-downtime deploys',
                    message: 'Renaming a column or table in place immediately breaks currently running pods querying the previous identifier.',
                    snippet: $this->lineSnippet($state['lines'], $renameLine),
                    suggestion: 'Add the new column, dual-write & backfill in batches, deploy readers to the new column, then drop the old column in a follow-up release.',
                );
            }
        }

        // Emit LMIG-004 for any foreign key lacking an index in this table closure
        foreach ($foreignKeys as $fk) {
            if (!isset($indexedColumns[$fk['column']])) {
                $state['findings'][] = new MigrationFinding(
                    ruleId: 'LMIG-004',
                    severity: MigrationFinding::SEVERITY_MEDIUM,
                    file: $state['file'],
                    line: $fk['line'],
                    title: 'Foreign key missing accompanying index',
                    message: "Foreign key on '{$fk['column']}' has no accompanying ->index() or ->unique(), risking sequential scans and parent lock contention.",
                    snippet: $this->lineSnippet($state['lines'], $fk['line']),
                    suggestion: "Add ->index() to the column (or \$table->index('{$fk['column']}')) so parent updates/deletes do not scan the child table.",
                );
            }
        }
    }

    /**
     * @param list<PhpToken> $code
     * @param array<string, mixed> $state
     */
    private function analyzeGeneralStatement(array $code, array &$state): void
    {
        $line = $code[0]->line;
        $snippet = $this->lineSnippet($state['lines'], $line);
        $rawSql = $this->extractDbStatementSql($code);

        if ($rawSql !== null) {
            if ($this->sqlConfiguresTimeoutGuard($rawSql)) {
                $state['has_timeout_guard'] = true;

                return;
            }

            if ($this->sqlIsDdl($rawSql)) {
                $state['ddl_statements'][] = [
                    'line' => $line,
                    'snippet' => $snippet,
                ];
            }

            // LMIG-005: Raw DML inside DB::statement / DB::unprepared
            if (preg_match('/^\s*(?:UPDATE|INSERT\s+INTO|DELETE\s+FROM|MERGE\s+INTO)\b/i', $rawSql) === 1) {
                $state['findings'][] = new MigrationFinding(
                    ruleId: 'LMIG-005',
                    severity: MigrationFinding::SEVERITY_HIGH,
                    file: $state['file'],
                    line: $line,
                    title: 'DML data backfill embedded inside schema migration',
                    message: 'Executing raw DML (UPDATE/INSERT/DELETE) inside migration up() holds long transactions and row locks during deploys.',
                    snippet: $snippet,
                    suggestion: 'Move data backfills into a separate chunked queued job or Artisan command executed outside the schema migration.',
                );
            }

            // LMIG-006: Raw CREATE INDEX without CONCURRENTLY (pgsql) or LOCK=NONE/ALGORITHM=INPLACE (mysql)
            $this->checkRawCreateIndex($rawSql, $line, $snippet, $state);

            // LMIG-007: Raw DROP TABLE / DROP COLUMN
            if (preg_match('/\b(?:DROP\s+TABLE|ALTER\s+TABLE\b.*\bDROP\s+COLUMN)\b/is', $rawSql) === 1) {
                $state['findings'][] = new MigrationFinding(
                    ruleId: 'LMIG-007',
                    severity: MigrationFinding::SEVERITY_HIGH,
                    file: $state['file'],
                    line: $line,
                    title: 'Destructive DROP statement without expand-contract annotation',
                    message: 'Raw DROP TABLE / DROP COLUMN breaks active application code during rolling deploys.',
                    snippet: $snippet,
                    suggestion: 'Ensure code no longer references the dropped object, then annotate with // @expand-contract or // @migration-lock-ignore LMIG-007.',
                );
            }

            // LMIG-008: Raw RENAME TABLE / RENAME COLUMN
            if (preg_match('/\bRENAME\s+(?:TABLE|COLUMN)\b/i', $rawSql) === 1) {
                $state['findings'][] = new MigrationFinding(
                    ruleId: 'LMIG-008',
                    severity: MigrationFinding::SEVERITY_HIGH,
                    file: $state['file'],
                    line: $line,
                    title: 'Raw RENAME breaks rolling zero-downtime deploys',
                    message: 'Renaming tables or columns in place breaks running application instances referencing the previous name.',
                    snippet: $snippet,
                    suggestion: 'Use an expand-and-contract rollout instead of an in-place RENAME.',
                );
            }

            return;
        }

        // LMIG-005: Fluent DB::table(...)->update/insert/delete/chunk or Model::chunk/update
        if ($this->isFluentDmlBackfill($code)) {
            $state['findings'][] = new MigrationFinding(
                ruleId: 'LMIG-005',
                severity: MigrationFinding::SEVERITY_HIGH,
                file: $state['file'],
                line: $line,
                title: 'DML data backfill embedded inside schema migration',
                message: 'Embedding DB::table()->update() or chunked model backfills inside migration up() couples deployment timeouts and locks to table size.',
                snippet: $snippet,
                suggestion: 'Extract the backfill into an idempotent queued job or Artisan command run independently from schema migrations.',
            );
        }

        // LMIG-007: Schema::drop / Schema::dropIfExists
        if ($this->isSchemaMethodCall($code, ['drop', 'dropifexists'])) {
            $state['ddl_statements'][] = [
                'line' => $line,
                'snippet' => $snippet,
            ];
            $state['findings'][] = new MigrationFinding(
                ruleId: 'LMIG-007',
                severity: MigrationFinding::SEVERITY_HIGH,
                file: $state['file'],
                line: $line,
                title: 'Destructive Schema::drop/dropIfExists without expand-contract annotation',
                message: 'Dropping a table inside up() breaks active application instances if any query still hits that table during deployment.',
                snippet: $snippet,
                suggestion: 'Verify zero live traffic to the table first, then annotate the statement with // @expand-contract or // @migration-lock-ignore LMIG-007.',
            );
        }

        // LMIG-008: Schema::rename
        if ($this->isSchemaMethodCall($code, ['rename'])) {
            $state['ddl_statements'][] = [
                'line' => $line,
                'snippet' => $snippet,
            ];
            $state['findings'][] = new MigrationFinding(
                ruleId: 'LMIG-008',
                severity: MigrationFinding::SEVERITY_HIGH,
                file: $state['file'],
                line: $line,
                title: 'Schema::rename breaks rolling zero-downtime deploys',
                message: 'Renaming a table in place immediately fails queries from running pods expecting the old table name.',
                snippet: $snippet,
                suggestion: 'Create the new table, dual-write and backfill asynchronously, switch reads, then drop the old table in a later release.',
            );
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private function checkRawCreateIndex(string $sql, int $line, string $snippet, array &$state): void
    {
        $isCreateIndex = preg_match('/\bCREATE\s+(?:UNIQUE\s+)?INDEX\b/i', $sql) === 1;
        $isMysqlAlterAddIndex = $state['driver'] === 'mysql'
            && preg_match('/\bALTER\s+TABLE\b.*\bADD\s+(?:UNIQUE\s+)?INDEX\b/is', $sql) === 1;

        if (!$isCreateIndex && !$isMysqlAlterAddIndex) {
            return;
        }

        if ($state['driver'] === 'pgsql') {
            if (preg_match('/\bCONCURRENTLY\b/i', $sql) !== 1) {
                $state['findings'][] = new MigrationFinding(
                    ruleId: 'LMIG-006',
                    severity: MigrationFinding::SEVERITY_HIGH,
                    file: $state['file'],
                    line: $line,
                    title: 'Raw CREATE INDEX in PostgreSQL without CONCURRENTLY',
                    message: 'CREATE INDEX without CONCURRENTLY acquires a SHARE lock blocking all INSERT/UPDATE/DELETE writes for the entire index build.',
                    snippet: $snippet,
                    suggestion: 'Use CREATE INDEX CONCURRENTLY (with public $withinTransaction = false; on the migration class).',
                );
            }

            return;
        }

        if (preg_match('/\b(?:ALGORITHM\s*=\s*INPLACE|LOCK\s*=\s*NONE)\b/i', $sql) !== 1) {
            $state['findings'][] = new MigrationFinding(
                ruleId: 'LMIG-006',
                severity: MigrationFinding::SEVERITY_HIGH,
                file: $state['file'],
                line: $line,
                title: 'Raw index DDL in MySQL without ALGORITHM=INPLACE / LOCK=NONE',
                message: 'Index creation without ALGORITHM=INPLACE, LOCK=NONE may block concurrent DML writes in MySQL.',
                snippet: $snippet,
                suggestion: 'Append ALGORITHM=INPLACE, LOCK=NONE (or use Blueprint ->algorithm(\'inplace\')).',
            );
        }
    }

    private function buildTimeoutFinding(string $file, string $driver, int $line, string $snippet): MigrationFinding
    {
        $suggestion = $driver === 'mysql'
            ? "Add DB::statement('SET SESSION lock_wait_timeout = 2'); before DDL so lock acquisition fails fast instead of stalling traffic."
            : "Add DB::statement(\"SET LOCAL lock_timeout = '2s'\"); (and/or statement_timeout) before DDL so blocked migrations fail fast instead of queueing queries.";

        return new MigrationFinding(
            ruleId: 'LMIG-003',
            severity: MigrationFinding::SEVERITY_HIGH,
            file: $file,
            line: $line,
            title: 'DDL migration missing lock_timeout / statement_timeout guard',
            message: 'Running Schema::table or raw DDL without a lock/statement timeout guard can queue behind long queries and stall all subsequent application traffic.',
            snippet: $snippet,
            suggestion: $suggestion,
        );
    }

    /**
     * @param list<PhpToken> $tokens
     * @return list<PhpToken>|null
     */
    private function extractUpMethodTokens(array $tokens): ?array
    {
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if ($tokens[$i]->id !== T_FUNCTION) {
                continue;
            }

            $nameIdx = $this->nextNonTriviaIndex($tokens, $i + 1);
            if ($nameIdx === null || strtolower($tokens[$nameIdx]->text) !== 'up') {
                continue;
            }

            $parenIdx = $this->nextNonTriviaIndex($tokens, $nameIdx + 1);
            if ($parenIdx === null || $tokens[$parenIdx]->text !== '(') {
                continue;
            }

            $closeParen = $this->findMatchingDelimiter($tokens, $parenIdx, '(', ')');
            if ($closeParen === null) {
                continue;
            }

            // Scan to opening '{' (skipping optional return type `: void`)
            $braceIdx = null;
            for ($j = $closeParen + 1; $j < $count; $j++) {
                if ($tokens[$j]->isIgnorable()) {
                    continue;
                }
                if ($tokens[$j]->text === '{') {
                    $braceIdx = $j;
                    break;
                }
                if ($tokens[$j]->text === ';') {
                    break;
                }
            }

            if ($braceIdx === null) {
                continue;
            }

            $closeBrace = $this->findMatchingDelimiter($tokens, $braceIdx, '{', '}');
            if ($closeBrace === null) {
                return null;
            }

            return array_slice($tokens, $braceIdx + 1, $closeBrace - $braceIdx - 1);
        }

        return null;
    }

    /**
     * @param list<PhpToken> $tokens
     * @return list<list<PhpToken>>
     */
    private function splitStatements(array $tokens): array
    {
        $statements = [];
        $current = [];
        $parenDepth = 0;
        $bracketDepth = 0;
        $braceDepth = 0;
        $startsWithControl = false;

        foreach ($tokens as $token) {
            if ($current === [] && $token->isIgnorable()) {
                continue;
            }

            if ($current === [] && !$token->isIgnorable()) {
                $startsWithControl = in_array(strtolower($token->text), self::CONTROL_KEYWORDS, true);
            }

            $current[] = $token;
            $text = $token->text;

            if ($text === '(') {
                $parenDepth++;
            } elseif ($text === ')') {
                $parenDepth = max(0, $parenDepth - 1);
            } elseif ($text === '[') {
                $bracketDepth++;
            } elseif ($text === ']') {
                $bracketDepth = max(0, $bracketDepth - 1);
            } elseif ($text === '{' || $token->id === T_CURLY_OPEN || $token->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $braceDepth++;
            } elseif ($text === '}') {
                $braceDepth = max(0, $braceDepth - 1);
                if ($startsWithControl && $parenDepth === 0 && $bracketDepth === 0 && $braceDepth === 0) {
                    $statements[] = $current;
                    $current = [];
                    $startsWithControl = false;
                }
            } elseif ($text === ';' && $parenDepth === 0 && $bracketDepth === 0 && $braceDepth === 0) {
                $statements[] = $current;
                $current = [];
                $startsWithControl = false;
            }
        }

        if ($this->stripTrivia($current) !== []) {
            $statements[] = $current;
        }

        return $statements;
    }

    /**
     * @param list<PhpToken> $tokens
     * @return list<PhpToken>
     */
    private function stripTrivia(array $tokens): array
    {
        $filtered = [];
        foreach ($tokens as $token) {
            if (!$token->isIgnorable()) {
                $filtered[] = $token;
            }
        }

        return $filtered;
    }

    /**
     * @param list<PhpToken> $code
     */
    private function isControlBlock(array $code): bool
    {
        return $code !== [] && in_array(strtolower($code[0]->text), self::CONTROL_KEYWORDS, true);
    }

    /**
     * @param list<PhpToken> $tokens
     * @return list<PhpToken>|null
     */
    private function extractFirstBraceBlock(array $tokens): ?array
    {
        $parenDepth = 0;
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $text = $tokens[$i]->text;
            if ($text === '(') {
                $parenDepth++;
            } elseif ($text === ')') {
                $parenDepth = max(0, $parenDepth - 1);
            } elseif ($text === '{' && $parenDepth === 0) {
                $close = $this->findMatchingDelimiter($tokens, $i, '{', '}');
                if ($close === null) {
                    return null;
                }

                return array_slice($tokens, $i + 1, $close - $i - 1);
            }
        }

        return null;
    }

    /**
     * @param list<PhpToken> $code
     * @return array{mode: 'table'|'create', blueprint_var: string, body_tokens: list<PhpToken>}|null
     */
    private function matchSchemaClosureCall(array $code): ?array
    {
        if (count($code) < 5) {
            return null;
        }

        if (strtolower($code[0]->text) !== 'schema' || $code[1]->text !== '::') {
            return null;
        }

        // Support Schema::table(...) / Schema::create(...) / Schema::connection(...)->table(...)
        $methodIdx = null;
        $mode = null;
        $parenDepth = 0;
        $count = count($code);

        for ($i = 2; $i < $count; $i++) {
            $t = $code[$i]->text;
            if ($t === '(') {
                $parenDepth++;
                continue;
            }
            if ($t === ')') {
                $parenDepth = max(0, $parenDepth - 1);
                continue;
            }
            if ($parenDepth === 0 && in_array(strtolower($t), ['table', 'create'], true)) {
                if (isset($code[$i + 1]) && $code[$i + 1]->text === '(') {
                    $methodIdx = $i;
                    $mode = strtolower($t) === 'create' ? 'create' : 'table';
                    break;
                }
            }
        }

        if ($methodIdx === null || $mode === null) {
            return null;
        }

        $openCall = $methodIdx + 1;
        $closeCall = $this->findMatchingDelimiter($code, $openCall, '(', ')');
        if ($closeCall === null) {
            return null;
        }

        for ($i = $openCall + 1; $i < $closeCall; $i++) {
            if ($code[$i]->id !== T_FUNCTION) {
                continue;
            }

            $openFnParen = $i + 1;
            if (!isset($code[$openFnParen]) || $code[$openFnParen]->text !== '(') {
                continue;
            }

            $closeFnParen = $this->findMatchingDelimiter($code, $openFnParen, '(', ')');
            if ($closeFnParen === null) {
                continue;
            }

            $blueprintVar = '$table';
            for ($p = $openFnParen + 1; $p < $closeFnParen; $p++) {
                if ($code[$p]->id === T_VARIABLE) {
                    $blueprintVar = $code[$p]->text;
                    break;
                }
            }

            $braceIdx = null;
            for ($b = $closeFnParen + 1; $b < $closeCall; $b++) {
                if ($code[$b]->text === '{') {
                    $braceIdx = $b;
                    break;
                }
            }

            if ($braceIdx === null) {
                return null;
            }

            $closeBrace = $this->findMatchingDelimiter($code, $braceIdx, '{', '}');
            if ($closeBrace === null) {
                return null;
            }

            return [
                'mode' => $mode,
                'blueprint_var' => $blueprintVar,
                'body_tokens' => array_slice($code, $braceIdx + 1, $closeBrace - $braceIdx - 1),
            ];
        }

        return null;
    }

    /**
     * @param list<PhpToken> $code
     * @return list<PhpToken>|null
     */
    private function matchTransactionClosure(array $code): ?array
    {
        if (count($code) < 6) {
            return null;
        }

        if (strtolower($code[0]->text) !== 'db' || $code[1]->text !== '::') {
            return null;
        }

        if (strtolower($code[2]->text) !== 'transaction' || $code[3]->text !== '(') {
            return null;
        }

        $closeCall = $this->findMatchingDelimiter($code, 3, '(', ')');
        if ($closeCall === null) {
            return null;
        }

        for ($i = 4; $i < $closeCall; $i++) {
            if ($code[$i]->id !== T_FUNCTION) {
                continue;
            }
            $openFn = $i + 1;
            if (!isset($code[$openFn]) || $code[$openFn]->text !== '(') {
                continue;
            }
            $closeFn = $this->findMatchingDelimiter($code, $openFn, '(', ')');
            if ($closeFn === null) {
                continue;
            }
            for ($b = $closeFn + 1; $b < $closeCall; $b++) {
                if ($code[$b]->text === '{') {
                    $closeBrace = $this->findMatchingDelimiter($code, $b, '{', '}');
                    if ($closeBrace !== null) {
                        return array_slice($code, $b + 1, $closeBrace - $b - 1);
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param list<PhpToken> $code
     * @return list<array{name: string, original: string, line: int, args: list<list<PhpToken>>}>
     */
    private function parseBlueprintChain(array $code, string $blueprintVar): array
    {
        if (count($code) < 4 || $code[0]->text !== $blueprintVar || $code[1]->text !== '->') {
            return [];
        }

        $chain = [];
        $count = count($code);
        $i = 1;

        while ($i + 2 < $count && $code[$i]->text === '->') {
            $methodToken = $code[$i + 1];
            $openParen = $i + 2;

            if ($code[$openParen]->text !== '(') {
                break;
            }

            $closeParen = $this->findMatchingDelimiter($code, $openParen, '(', ')');
            if ($closeParen === null) {
                break;
            }

            $innerArgsTokens = array_slice($code, $openParen + 1, $closeParen - $openParen - 1);
            $chain[] = [
                'name' => strtolower($methodToken->text),
                'original' => $methodToken->text,
                'line' => $methodToken->line,
                'args' => $this->splitArguments($innerArgsTokens),
            ];

            $i = $closeParen + 1;
        }

        return $chain;
    }

    /**
     * @param list<PhpToken> $tokens
     * @return list<list<PhpToken>>
     */
    private function splitArguments(array $tokens): array
    {
        if ($tokens === []) {
            return [];
        }

        $args = [];
        $current = [];
        $parenDepth = 0;
        $bracketDepth = 0;
        $braceDepth = 0;

        foreach ($tokens as $token) {
            $text = $token->text;
            if ($text === '(') {
                $parenDepth++;
            } elseif ($text === ')') {
                $parenDepth = max(0, $parenDepth - 1);
            } elseif ($text === '[') {
                $bracketDepth++;
            } elseif ($text === ']') {
                $bracketDepth = max(0, $bracketDepth - 1);
            } elseif ($text === '{') {
                $braceDepth++;
            } elseif ($text === '}') {
                $braceDepth = max(0, $braceDepth - 1);
            } elseif ($text === ',' && $parenDepth === 0 && $bracketDepth === 0 && $braceDepth === 0) {
                $args[] = $current;
                $current = [];
                continue;
            }

            $current[] = $token;
        }

        if ($current !== []) {
            $args[] = $current;
        }

        return $args;
    }

    /**
     * @param list<array{name: string, original: string, line: int, args: list<list<PhpToken>>}> $chain
     */
    private function isNullableChain(array $chain): bool
    {
        $nullableCall = $this->findCall($chain, 'nullable');
        if ($nullableCall === null) {
            return false;
        }

        $firstArg = $nullableCall['args'][0] ?? [];
        if ($firstArg === []) {
            return true;
        }

        return strtolower($firstArg[0]->text) !== 'false';
    }

    /**
     * @param list<array{name: string, original: string, line: int, args: list<list<PhpToken>>}> $chain
     */
    private function hasOnlineMysqlAlgorithm(array $chain): bool
    {
        $algoCall = $this->findCall($chain, 'algorithm');
        if ($algoCall === null) {
            return false;
        }

        $firstArg = $algoCall['args'][0] ?? [];
        $value = $this->extractStringLiteralFromTokens($firstArg);

        return $value !== null && in_array(strtolower($value), ['inplace', 'instant'], true);
    }

    /**
     * @param list<array{name: string, original: string, line: int, args: list<list<PhpToken>>}> $chain
     * @return array{name: string, original: string, line: int, args: list<list<PhpToken>>}|null
     */
    private function findCall(array $chain, string $name): ?array
    {
        foreach ($chain as $call) {
            if ($call['name'] === $name) {
                return $call;
            }
        }

        return null;
    }

    /**
     * @param list<string> $callNames
     * @param list<string> $targets
     */
    private function chainHasAny(array $callNames, array $targets): bool
    {
        foreach ($targets as $target) {
            if (in_array($target, $callNames, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{name: string, original: string, line: int, args: list<list<PhpToken>>} $firstCall
     */
    private function resolveBlueprintColumnName(array $firstCall): ?string
    {
        if ($firstCall['name'] === 'foreignidfor') {
            $secondArg = $firstCall['args'][1] ?? [];
            $explicit = $this->extractStringLiteralFromTokens($secondArg);
            if ($explicit !== null) {
                return $explicit;
            }

            $firstArg = $firstCall['args'][0] ?? [];
            foreach ($firstArg as $token) {
                if ($token->id === T_STRING) {
                    $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $token->text));

                    return $snake . '_id';
                }
            }

            return null;
        }

        $firstArg = $firstCall['args'][0] ?? [];

        return $this->extractStringLiteralFromTokens($firstArg);
    }

    /**
     * @param list<PhpToken> $argTokens
     * @return list<string>
     */
    private function extractColumnNamesFromArg(array $argTokens): array
    {
        $names = [];
        foreach ($argTokens as $token) {
            if ($token->id === T_CONSTANT_ENCAPSED_STRING) {
                $names[] = $this->unquoteStringToken($token->text);
            }
        }

        return $names;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function extractStringLiteralFromTokens(array $tokens): ?string
    {
        foreach ($tokens as $token) {
            if ($token->id === T_CONSTANT_ENCAPSED_STRING) {
                return $this->unquoteStringToken($token->text);
            }
        }

        return null;
    }

    /**
     * @param list<PhpToken> $code
     */
    private function extractDbStatementSql(array $code): ?string
    {
        $count = count($code);
        for ($i = 0; $i + 3 < $count; $i++) {
            if (strtolower($code[$i]->text) !== 'db' || $code[$i + 1]->text !== '::') {
                continue;
            }

            $method = strtolower($code[$i + 2]->text);
            if (!in_array($method, ['statement', 'unprepared'], true)) {
                continue;
            }

            if ($code[$i + 3]->text !== '(') {
                continue;
            }

            $close = $this->findMatchingDelimiter($code, $i + 3, '(', ')');
            if ($close === null) {
                continue;
            }

            $sqlParts = [];
            for ($j = $i + 4; $j < $close; $j++) {
                $t = $code[$j];
                if ($t->id === T_CONSTANT_ENCAPSED_STRING) {
                    $sqlParts[] = $this->unquoteStringToken($t->text);
                } elseif ($t->id === T_ENCAPSED_AND_WHITESPACE) {
                    $sqlParts[] = $t->text;
                }
            }

            if ($sqlParts !== []) {
                return implode(' ', $sqlParts);
            }
        }

        return null;
    }

    private function sqlConfiguresTimeoutGuard(string $sql): bool
    {
        return preg_match(
            '/\b(?:lock_timeout|statement_timeout|lock_wait_timeout|max_execution_time)\b/i',
            $sql,
        ) === 1;
    }

    private function sqlIsDdl(string $sql): bool
    {
        return preg_match(
            '/\b(?:ALTER|CREATE|DROP|TRUNCATE|REINDEX|CLUSTER|RENAME)\b/i',
            $sql,
        ) === 1;
    }

    /**
     * @param list<PhpToken> $code
     */
    private function isFluentDmlBackfill(array $code): bool
    {
        $count = count($code);

        // DB::table(...)->update|insert|upsert|delete|chunk|chunkById|lazy(...)
        // DB::update|insert|delete(...)
        for ($i = 0; $i + 2 < $count; $i++) {
            if (strtolower($code[$i]->text) === 'db' && $code[$i + 1]->text === '::') {
                $method = strtolower($code[$i + 2]->text);
                if (in_array($method, ['update', 'insert', 'delete'], true)) {
                    return true;
                }
                if ($method === 'table') {
                    for ($j = $i + 3; $j + 1 < $count; $j++) {
                        if ($code[$j]->text === '->') {
                            $chained = strtolower($code[$j + 1]->text);
                            if (in_array($chained, ['update', 'insert', 'upsert', 'delete', 'chunk', 'chunkbyid', 'lazy', 'lazybyid'], true)) {
                                return true;
                            }
                        }
                    }
                }
            }

            // Eloquent Model::chunk / Model::chunkById / Model::lazy / Model::where()->update()
            if ($code[$i]->id === T_STRING && $code[$i + 1]->text === '::') {
                $className = strtolower($code[$i]->text);
                if ($className === 'schema' || $className === 'db') {
                    continue;
                }

                $staticMethod = strtolower($code[$i + 2]->text);
                if (in_array($staticMethod, ['chunk', 'chunkbyid', 'lazy', 'lazybyid'], true)) {
                    return true;
                }

                if (in_array($staticMethod, ['query', 'where', 'wherein', 'wherenull'], true)) {
                    for ($j = $i + 3; $j + 1 < $count; $j++) {
                        if ($code[$j]->text === '->') {
                            $chained = strtolower($code[$j + 1]->text);
                            if (in_array($chained, ['update', 'delete', 'chunk', 'chunkbyid', 'lazy', 'lazybyid'], true)) {
                                return true;
                            }
                        }
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param list<PhpToken> $code
     * @param list<string> $targetMethods
     */
    private function isSchemaMethodCall(array $code, array $targetMethods): bool
    {
        if (count($code) < 4 || strtolower($code[0]->text) !== 'schema' || $code[1]->text !== '::') {
            return false;
        }

        $parenDepth = 0;
        $count = count($code);
        for ($i = 2; $i + 1 < $count; $i++) {
            $t = $code[$i]->text;
            if ($t === '(') {
                $parenDepth++;
                continue;
            }
            if ($t === ')') {
                $parenDepth = max(0, $parenDepth - 1);
                continue;
            }
            if ($parenDepth === 0 && in_array(strtolower($t), $targetMethods, true) && $code[$i + 1]->text === '(') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<PhpToken> $tokens
     * @return array<int, list<string>>
     */
    private function extractCommentsByLine(array $tokens): array
    {
        $comments = [];
        foreach ($tokens as $token) {
            if ($token->id !== T_COMMENT && $token->id !== T_DOC_COMMENT) {
                continue;
            }

            $lines = preg_split("/\r\n|\n|\r/", $token->text) ?: [$token->text];
            foreach ($lines as $offset => $text) {
                $lineNum = $token->line + $offset;
                $comments[$lineNum][] = $text;
            }
        }

        return $comments;
    }

    /**
     * @param array<int, list<string>> $commentsByLine
     */
    private function isSuppressedByComment(string $ruleId, int $line, array $commentsByLine): bool
    {
        $candidateLines = [$line, $line - 1, $line - 2, $line - 3];

        foreach ($candidateLines as $candidate) {
            if ($candidate < 1 || !isset($commentsByLine[$candidate])) {
                continue;
            }

            foreach ($commentsByLine[$candidate] as $comment) {
                if (
                    $ruleId === 'LMIG-007'
                    && preg_match('/@(?:safe-drop|expand-contract)\b/i', $comment) === 1
                ) {
                    return true;
                }

                if (preg_match('/@migration-lock-ignore(?:\s+([^\r\n*]+))?/i', $comment, $matches) === 1) {
                    $spec = trim($matches[1] ?? '');
                    if ($spec === '' || preg_match_all('/LMIG-\d{3}/i', $spec, $ruleMatches) === 0) {
                        return true;
                    }

                    $ignored = array_map('strtoupper', $ruleMatches[0]);
                    if (in_array(strtoupper($ruleId), $ignored, true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function nextNonTriviaIndex(array $tokens, int $start): ?int
    {
        $count = count($tokens);
        for ($i = $start; $i < $count; $i++) {
            if (!$tokens[$i]->isIgnorable()) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function findMatchingDelimiter(array $tokens, int $openIndex, string $openChar, string $closeChar): ?int
    {
        $depth = 0;
        $count = count($tokens);

        for ($i = $openIndex; $i < $count; $i++) {
            $t = $tokens[$i]->text;
            $id = $tokens[$i]->id;

            if ($t === $openChar || ($openChar === '{' && ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES))) {
                $depth++;
            } elseif ($t === $closeChar) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    private function unquoteStringToken(string $raw): string
    {
        if (strlen($raw) < 2) {
            return $raw;
        }

        $quote = $raw[0];
        $inner = substr($raw, 1, -1);

        if ($quote === "'") {
            return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
        }

        return stripcslashes($inner);
    }

    /**
     * @param list<string> $lines
     */
    private function lineSnippet(array $lines, int $line): string
    {
        $text = $lines[$line - 1] ?? '';

        return trim($text);
    }

    /**
     * @return list<string>
     */
    private function collectPhpFiles(string $path, ?string $after = null): array
    {
        if (is_file($path)) {
            $files = [$path];
        } else {
            $files = [];
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            );

            /** @var SplFileInfo $item */
            foreach ($iterator as $item) {
                if ($item->isFile() && strtolower($item->getExtension()) === 'php') {
                    $files[] = $item->getPathname();
                }
            }

            sort($files);
        }

        if ($after !== null && trim($after) !== '') {
            $threshold = basename(str_replace('\\', '/', trim($after)));
            $files = array_values(array_filter(
                $files,
                static fn (string $file): bool => strcmp(basename($file), $threshold) > 0,
            ));
        }

        return $files;
    }

    private function normalizeDriver(string $driver): string
    {
        $normalized = strtolower(trim($driver));
        $this->assertValidDriver($normalized);

        return $normalized;
    }

    private function assertValidDriver(string $driver): void
    {
        if (!in_array(strtolower(trim($driver)), self::SUPPORTED_DRIVERS, true)) {
            throw new InvalidArgumentException(
                sprintf('Unsupported driver "%s". Supported drivers: %s.', $driver, implode(', ', self::SUPPORTED_DRIVERS)),
            );
        }
    }

    /**
     * @param list<string> $rules
     * @return list<string>
     */
    private function normalizeIgnoredRules(array $rules): array
    {
        $normalized = [];
        foreach ($rules as $rule) {
            $trimmed = strtoupper(trim((string) $rule));
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }

        return array_values(array_unique($normalized));
    }
}
