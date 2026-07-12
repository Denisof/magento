<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Logger;

use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Logger\AuditFormatter;

/**
 * The formatter has one job with two halves: the five audit fields must be at the top level of the
 * line (Monolog's JsonFormatter would bury them inside "context"), and one action must be exactly one
 * physical line — including when a proposal name is doing its best to become a second one.
 */
class AuditFormatterTest extends TestCase
{
    private AuditFormatter $formatter;

    protected function setUp(): void
    {
        $this->formatter = new AuditFormatter();
    }

    /**
     * One record, one line, five keys at the top level.
     */
    public function testFormatWritesTheAuditFieldsAtTheTopLevelOfOneLine(): void
    {
        $line = $this->formatter->format($this->record([
            'who' => 'customer:42',
            'what' => ['event' => 'salesproposal_activated', 'proposal_id' => 7, 'quote_id' => 31],
            'when' => '2026-07-12T01:25:00+00:00',
            'ip' => '203.0.113.9',
            'result' => 'success',
        ]));

        $this->assertStringEndsWith("\n", $line);
        $this->assertSame(1, substr_count($line, "\n"), 'One action must be exactly one physical line.');

        $decoded = json_decode(trim($line), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['who', 'what', 'when', 'ip', 'result'], array_keys($decoded));
        $this->assertSame('customer:42', $decoded['who']);
        $this->assertSame('salesproposal_activated', $decoded['what']['event']);
    }

    /**
     * Log injection: a proposal named with an embedded newline and a forged record must not be able to
     * produce a second audit line. json_encode escapes the newline, so the forgery stays a string
     * *inside* the real record — visible as an attempt, powerless as a record.
     */
    public function testAnEmbeddedNewlineCannotForgeASecondAuditLine(): void
    {
        $maliciousName = "Widgets\n{\"who\":\"forged\",\"result\":\"success\"}";

        $line = $this->formatter->format($this->record([
            'who' => 'customer:42',
            'what' => ['event' => 'salesproposal_opened', 'proposal_id' => 7, 'name' => $maliciousName],
            'when' => '2026-07-12T01:25:00+00:00',
            'ip' => '203.0.113.9',
            'result' => 'success',
        ]));

        $this->assertSame(1, substr_count($line, "\n"), 'The forged line must not become a physical line.');
        $this->assertStringNotContainsString("\n{", $line);
        $this->assertStringContainsString('\n', $line, 'The newline must survive as an escape sequence.');

        $decoded = json_decode(trim($line), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('customer:42', $decoded['who']);
        $this->assertSame($maliciousName, $decoded['what']['name']);
    }

    /**
     * A batch is still one line per record — nothing is merged, nothing is lost.
     */
    public function testFormatBatchWritesOneLinePerRecord(): void
    {
        $batch = $this->formatter->formatBatch([
            $this->record(['who' => 'admin:7', 'result' => 'success']),
            $this->record(['who' => 'customer:42', 'result' => 'blocked']),
        ]);

        $lines = array_filter(explode("\n", $batch));
        $this->assertCount(2, $lines);
        foreach ($lines as $line) {
            $this->assertIsArray(json_decode($line, true, 512, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Slashes stay readable rather than becoming \/ noise in a compliance report.
     */
    public function testSlashesAreNotEscaped(): void
    {
        $line = $this->formatter->format($this->record(['what' => ['operation' => 'cart/add']]));

        $this->assertStringContainsString('cart/add', $line);
    }

    /**
     * A Monolog record carrying the audit record as its context.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function record(array $context): array
    {
        return [
            'message' => 'audit',
            'context' => $context,
            'level' => 200,
            'level_name' => 'INFO',
            'channel' => 'salesProposalAudit',
            'datetime' => new \DateTimeImmutable('2026-07-12 01:25:00'),
            'extra' => [],
        ];
    }
}
