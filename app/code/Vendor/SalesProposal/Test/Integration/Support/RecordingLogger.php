<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Support;

use Psr\Log\AbstractLogger;

/**
 * A PSR-3 logger that keeps what it was told, for asserting on the cron's operational reporting.
 *
 * Substituted for the operational channel only — the audit channel in these tests is always the real
 * one, writing real JSON lines to the real file, because that wiring is precisely what the integration
 * tests exist to prove.
 */
class RecordingLogger extends AbstractLogger
{
    /**
     * @var array<int, array{level: mixed, message: string, context: array<string, mixed>}>
     */
    private array $records = [];

    /**
     * @inheritDoc
     *
     * @param mixed $level
     * @param string|\Stringable $message
     * @param array<string, mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [
            'level' => $level,
            'message' => (string)$message,
            'context' => $context,
        ];
    }

    /**
     * Everything this logger was told.
     *
     * @return array<int, array{level: mixed, message: string, context: array<string, mixed>}>
     */
    public function getRecords(): array
    {
        return $this->records;
    }

    /**
     * The records logged at the given level.
     *
     * @return array<int, array{level: mixed, message: string, context: array<string, mixed>}>
     */
    public function getRecordsAtLevel(string $level): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (array $record): bool => $record['level'] === $level
        ));
    }
}
