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
     * Encoding flags: readable URLs and non-ASCII names in the line.
     *
     * JSON_INVALID_UTF8_SUBSTITUTE, deliberately, rather than JSON_THROW_ON_ERROR. A value that cannot
     * be encoded — malformed UTF-8 arriving through some future free-text field — must degrade that one
     * field, not destroy the record. Throwing here would hand the observer's fail-soft catch an entire
     * missing audit line, which is an evasion primitive: send bytes that will not encode, and your
     * action goes unrecorded. A record with one mangled field still says who did what, when, and from
     * where; no record says nothing at all.
     *
     * Control characters, including newlines, are always escaped by json_encode, and U+2028/U+2029 stay
     * escaped because JSON_UNESCAPED_LINE_TERMINATORS is not set — so no value can forge a second line.
     */
    private const ENCODE_FLAGS = JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /**
     * Format one record as a single line of JSON.
     *
     * @param array<string, mixed> $record A Monolog record; its 'context' is the audit record.
     */
    public function format(array $record): string
    {
        $line = json_encode($record['context'] ?? [], self::ENCODE_FLAGS);

        // json_encode can still return false for a value no flag can rescue (a resource, a recursive
        // structure). Even then the line must exist: an unparseable marker is discoverable, a missing
        // line is not.
        if ($line === false) {
            $line = '{"result":"audit_encoding_failed"}';
        }

        return $line . "\n";
    }

    /**
     * Format a batch of records, one line each.
     *
     * @param array<int, array<string, mixed>> $records
     */
    public function formatBatch(array $records): string
    {
        return implode('', array_map([$this, 'format'], $records));
    }
}
