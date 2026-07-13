<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Test\Unit\ViewModel;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalExtensionInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalHyva\ViewModel\StatusPresenter;

/**
 * The presenter is the single place the storefront decides what status a customer sees, and it must
 * decide it from effective_status/is_expired only — never the stored status column (ADR-009, FR-10) —
 * and hand back complete, purge-safe badge class strings.
 */
class StatusPresenterTest extends TestCase
{
    private TimezoneInterface&MockObject $timezone;

    private StatusPresenter $presenter;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->timezone = $this->createMock(TimezoneInterface::class);
        $this->presenter = new StatusPresenter($this->timezone);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function statusProvider(): array
    {
        return [
            'draft' => ['draft', 'Draft', 'bg-gray-100 text-gray-800'],
            'open' => ['open', 'Open', 'bg-green-100 text-green-800'],
            'enabled' => ['enabled', 'In your cart', 'bg-blue-100 text-blue-800'],
            'accepted' => ['accepted', 'Accepted', 'bg-sky-100 text-sky-800'],
            'ordered' => ['ordered', 'Ordered', 'bg-indigo-100 text-indigo-800'],
            'revoked' => ['revoked', 'Revoked', 'bg-yellow-100 text-yellow-800'],
            'expired' => ['expired', 'Expired', 'bg-red-100 text-red-800'],
        ];
    }

    /**
     * @dataProvider statusProvider
     * @param string $effectiveStatus
     * @param string $expectedLabel
     * @param string $expectedColorClasses
     * @return void
     */
    public function testLabelAndBadgeMapFromEffectiveStatus(
        string $effectiveStatus,
        string $expectedLabel,
        string $expectedColorClasses
    ): void {
        $proposal = $this->proposalWithExtension($effectiveStatus, false);

        self::assertSame($expectedLabel, (string) $this->presenter->getLabel($proposal));

        $badge = $this->presenter->getBadgeClasses($proposal);
        self::assertStringContainsString($expectedColorClasses, $badge);
        self::assertStringContainsString('rounded-full', $badge);
    }

    /**
     * An unrecognised status must degrade to a safe label and the default badge, never throw.
     *
     * @return void
     */
    public function testUnknownStatusFallsBackSafely(): void
    {
        $proposal = $this->proposalWithExtension('something-new', false);

        self::assertSame('Unknown', (string) $this->presenter->getLabel($proposal));
        self::assertStringContainsString('bg-gray-100 text-gray-800', $this->presenter->getBadgeClasses($proposal));
    }

    /**
     * A missing extension object must not fatal; it reads as unknown and not expired.
     *
     * @return void
     */
    public function testMissingExtensionIsUnknownAndNotExpired(): void
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getExtensionAttributes')->willReturn(null);
        $proposal->expects(self::never())->method('getStatus');

        self::assertSame('', $this->presenter->getEffectiveStatus($proposal));
        self::assertSame('Unknown', (string) $this->presenter->getLabel($proposal));
        self::assertFalse($this->presenter->isExpired($proposal));
    }

    /**
     * A proposal expired in fact reads "Expired" from effective_status while its stored status still says
     * 'open'; the presenter must never consult getStatus().
     *
     * @return void
     */
    public function testDerivedExpiredRendersExpiredWithoutReadingStoredStatus(): void
    {
        $proposal = $this->proposalWithExtension(ProposalInterface::STATUS_EXPIRED, true);
        $proposal->expects(self::never())->method('getStatus');

        self::assertTrue($this->presenter->isExpired($proposal));
        self::assertSame('Expired', (string) $this->presenter->getLabel($proposal));
        self::assertStringContainsString('bg-red-100 text-red-800', $this->presenter->getBadgeClasses($proposal));
    }

    /**
     * @return void
     */
    public function testFormattedExpiryIsNullWhenProposalNeverExpires(): void
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getExpiresAt')->willReturn(null);

        self::assertNull($this->presenter->getFormattedExpiry($proposal));
    }

    /**
     * @return void
     */
    public function testFormattedExpiryConvertsUtcInstantThroughTimezone(): void
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getExpiresAt')->willReturn('2026-07-20 09:30:00');

        $this->timezone->expects(self::once())
            ->method('formatDateTime')
            ->with(
                self::callback(
                    static fn ($date): bool => $date instanceof \DateTimeInterface
                        && $date->format('Y-m-d H:i:s') === '2026-07-20 09:30:00'
                )
            )
            ->willReturn('Jul 20, 2026, 11:30 AM');

        self::assertSame('Jul 20, 2026, 11:30 AM', $this->presenter->getFormattedExpiry($proposal));
    }

    /**
     * @param string $effectiveStatus
     * @param bool $isExpired
     * @return ProposalInterface&MockObject
     */
    private function proposalWithExtension(string $effectiveStatus, bool $isExpired): ProposalInterface&MockObject
    {
        $extension = $this->createMock(ProposalExtensionInterface::class);
        $extension->method('getEffectiveStatus')->willReturn($effectiveStatus);
        $extension->method('getIsExpired')->willReturn($isExpired);

        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getExtensionAttributes')->willReturn($extension);

        return $proposal;
    }
}
