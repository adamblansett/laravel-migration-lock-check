<?php

declare(strict_types=1);

namespace AdamBlansett\MigrationLockCheck\Data;

final readonly class MigrationAuditReport
{
    /**
     * @param list<MigrationFinding> $findings
     */
    public function __construct(
        public int $filesScanned,
        public string $driver,
        public array $findings,
    ) {
    }

    public function hasFindings(): bool
    {
        return $this->findings !== [];
    }

    /**
     * @return array{critical: int, high: int, medium: int, low: int}
     */
    public function countsBySeverity(): array
    {
        $counts = [
            MigrationFinding::SEVERITY_CRITICAL => 0,
            MigrationFinding::SEVERITY_HIGH => 0,
            MigrationFinding::SEVERITY_MEDIUM => 0,
            MigrationFinding::SEVERITY_LOW => 0,
        ];

        foreach ($this->findings as $finding) {
            $key = strtolower($finding->severity);
            if (array_key_exists($key, $counts)) {
                $counts[$key]++;
            }
        }

        return $counts;
    }

    /**
     * @return array<string, int>
     */
    public function countsByRule(): array
    {
        $counts = [];
        foreach ($this->findings as $finding) {
            $counts[$finding->ruleId] = ($counts[$finding->ruleId] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }

    public function meetsFailThreshold(?string $failOn): bool
    {
        if ($failOn === null || trim($failOn) === '') {
            return false;
        }

        $threshold = MigrationFinding::rankForSeverity($failOn);
        if ($threshold === 0) {
            return false;
        }

        foreach ($this->findings as $finding) {
            if ($finding->severityRank() >= $threshold) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{
     *     files_scanned: int,
     *     driver: string,
     *     total_findings: int,
     *     counts_by_severity: array{critical: int, high: int, medium: int, low: int},
     *     counts_by_rule: array<string, int>,
     *     findings: list<array{
     *         rule_id: string,
     *         severity: string,
     *         file: string,
     *         line: int,
     *         title: string,
     *         message: string,
     *         snippet: string,
     *         suggestion: string
     *     }>
     * }
     */
    public function toArray(): array
    {
        return [
            'files_scanned' => $this->filesScanned,
            'driver' => $this->driver,
            'total_findings' => count($this->findings),
            'counts_by_severity' => $this->countsBySeverity(),
            'counts_by_rule' => $this->countsByRule(),
            'findings' => array_map(
                static fn (MigrationFinding $finding): array => $finding->toArray(),
                $this->findings,
            ),
        ];
    }
}
