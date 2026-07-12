<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Logger;

use Monolog\Formatter\FormatterInterface;

/**
 * Formats an audit record as one standalone, parseable JSON object per physical line.
 *
 * Monolog's own JsonFormatter cannot be used here: it serializes the whole record, burying the five
 * audit fields inside a "context" key, while the compliance requirement (FR-15) is that who/what/
 * when/ip/result are the top-level fields of the line. So this formatter encodes the context alone.
 *
 * This is also the module's log-injection defense: json_encode escapes newlines, so a proposal name
 * containing a forged JSON object on a second line cannot become a second audit record. Nothing else
 * escapes user input on the way to this file, and nothing else needs to.
 */
class AuditFormatter implements FormatterInterface
{
    /**
     * Encoding flags: readable URLs and non-ASCII names in the line, and a hard failure — rather than
     * a silently truncated record — if a value cannot be encoded. The observer's fail-soft catch turns
     * that failure into an operational log entry.
     */
    private const ENCODE_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * Format one record as a single line of JSON.
     *
     * @param array<string, mixed> $record A Monolog record; its 'context' is the audit record.
     * @throws \JsonException When the record cannot be encoded.
     */
    public function format(array $record): string
    {
        return json_encode($record['context'] ?? [], self::ENCODE_FLAGS) . "\n";
    }

    /**
     * Format a batch of records, one line each.
     *
     * @param array<int, array<string, mixed>> $records
     * @throws \JsonException When a record cannot be encoded.
     */
    public function formatBatch(array $records): string
    {
        return implode('', array_map([$this, 'format'], $records));
    }
}
