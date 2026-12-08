<?php

declare(strict_types=1);

namespace AdamBlansett\MigrationLockCheck\Data;

final readonly class MigrationFinding
{
    public const SEVERITY_CRITICAL = 'critical';
    public const SEVERITY_HIGH = 'high';
    public const SEVERITY_MEDIUM = 'medium';
    public const SEVERITY_LOW = 'low';

    /** @var array<string, int> */
    private const SEVERITY_RANKS = [
        self::SEVERITY_LOW => 1,
        self::SEVERITY_MEDIUM => 2,
        self::SEVERITY_HIGH => 3,
        self::SEVERITY_CRITICAL => 4,
    ];

    public function __construct(
        public string $ruleId,
        public string $severity,
        public string $file,
        public int $line,
        public string $title,
        public string $message,
        public string $snippet,
        public string $suggestion,
    ) {
    }

    public static function rankForSeverity(string $severity): int
    {
        return self::SEVERITY_RANKS[strtolower(trim($severity))] ?? 0;
    }

    public static function isValidSeverity(string $severity): bool
    {
        return isset(self::SEVERITY_RANKS[strtolower(trim($severity))]);
    }

    public function severityRank(): int
    {
        return self::rankForSeverity($this->severity);
    }

    /**
     * @return array{
     *     rule_id: string,
     *     severity: string,
     *     file: string,
     *     line: int,
     *     title: string,
     *     message: string,
     *     snippet: string,
     *     suggestion: string
     * }
     */
    public function toArray(): array
    {
        return [
            'rule_id' => $this->ruleId,
            'severity' => $this->severity,
            'file' => $this->file,
            'line' => $this->line,
            'title' => $this->title,
            'message' => $this->message,
            'snippet' => $this->snippet,
            'suggestion' => $this->suggestion,
        ];
    }
}
