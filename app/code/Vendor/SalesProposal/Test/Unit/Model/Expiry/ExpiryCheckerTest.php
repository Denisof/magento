<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Expiry;

use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Expiry\ExpiryChecker;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * The predicate is one boolean expression, so the only interesting tests are its edges — and they are
 * the edges money leaks through. The boundary is inclusive (ADR-009): at exactly expires_at the offer
 * is gone, because the SQL predicate the sweep uses is <= and the two must never disagree about which
 * side of the instant a proposal is on.
 */
class ExpiryCheckerTest extends TestCase
{
    private const NOW = '2026-07-12 12:00:00';

    private ExpiryChecker $expiryChecker;

    protected function setUp(): void
    {
        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturn(self::NOW);

        $this->expiryChecker = new ExpiryChecker($dateTime);
    }

    /**
     * @dataProvider boundaryProvider
     */
    public function testIsExpired(string $status, ?string $expiresAt, bool $expected): void
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getStatus')->willReturn($status);
        $proposal->method('getExpiresAt')->willReturn($expiresAt);

        $this->assertSame($expected, $this->expiryChecker->isExpired($proposal));
    }

    /**
     * @return array<string, array{0: string, 1: string|null, 2: bool}>
     */
    public static function boundaryProvider(): array
    {
        return [
            'expires exactly now is expired (<= semantics)' => [
                ProposalInterface::STATUS_OPEN,
                self::NOW,
                true,
            ],
            'expired one second ago' => [
                ProposalInterface::STATUS_OPEN,
                '2026-07-12 11:59:59',
                true,
            ],
            'expires one second from now is still live' => [
                ProposalInterface::STATUS_OPEN,
                '2026-07-12 12:00:01',
                false,
            ],
            'no expiry date never expires' => [
                ProposalInterface::STATUS_OPEN,
                null,
                false,
            ],
            'a draft is not expiring, whatever its date says' => [
                ProposalInterface::STATUS_DRAFT,
                '2020-01-01 00:00:00',
                false,
            ],
            'an activated proposal is not expiring: the customer got there first' => [
                ProposalInterface::STATUS_ACTIVATED,
                '2020-01-01 00:00:00',
                false,
            ],
            'an ordered proposal is beyond expiry' => [
                ProposalInterface::STATUS_ORDERED,
                '2020-01-01 00:00:00',
                false,
            ],
            'a revoked proposal is already gone' => [
                ProposalInterface::STATUS_REVOKED,
                '2020-01-01 00:00:00',
                false,
            ],
            'an already-swept proposal is not expiring again' => [
                ProposalInterface::STATUS_EXPIRED,
                '2020-01-01 00:00:00',
                false,
            ],
        ];
    }

    /**
     * The predicate reads Magento's UTC clock, not the process clock: a store on UTC-5 must not keep a
     * withdrawn price purchasable for five extra hours. The clock is injected, so this test can prove
     * it is the one being consulted.
     */
    public function testTheClockIsMagentosUtcClock(): void
    {
        $dateTime = $this->createMock(DateTime::class);
        $dateTime->expects($this->once())->method('gmtDate')->willReturn('2026-07-12 12:00:00');

        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getStatus')->willReturn(ProposalInterface::STATUS_OPEN);
        $proposal->method('getExpiresAt')->willReturn('2026-07-12 11:00:00');

        $this->assertTrue((new ExpiryChecker($dateTime))->isExpired($proposal));
    }
}
