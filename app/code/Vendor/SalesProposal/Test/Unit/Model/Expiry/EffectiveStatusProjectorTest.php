<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Expiry;

use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Expiry\EffectiveStatusProjector;
use Vendor\SalesProposal\Model\Expiry\ExpiryChecker;
use Vendor\SalesProposal\Model\Proposal;
use Vendor\SalesProposal\Model\ResourceModel\Proposal as ProposalResource;
use Vendor\SalesProposalApi\Api\Data\FeeInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalExtension;
use Vendor\SalesProposalApi\Api\Data\ProposalExtensionFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * Two things are asserted here, and the second one is the reason the class exists.
 *
 * 1. FR-10 is delivered: an open, overdue proposal reads as expired.
 * 2. THE AGGREGATE IS NOT TOUCHED. The proposal handed to the projector comes out of the repository's
 *    request-scope identity map (ADR-005) — it is the same instance the next caller in this request
 *    will get. A projector that wrote the derived answer into the status field would mean a later
 *    save() persists 'expired' without the StateMachine: no event, no audit line, and a second writer
 *    of the status column (FR-3). So every test below re-reads getStatus() afterwards, and one test
 *    forbids setStatus() outright.
 */
class EffectiveStatusProjectorTest extends TestCase
{
    private const NOW = '2026-07-12 12:00:00';
    private const PAST = '2026-07-12 11:59:59';
    private const FUTURE = '2026-07-12 12:00:01';

    private EffectiveStatusProjector $projector;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturn(self::NOW);

        $extensionFactory = $this->createMock(ProposalExtensionFactory::class);
        $extensionFactory->method('create')->willReturnCallback(
            static fn (): ProposalExtension => new ProposalExtension()
        );

        $this->projector = new EffectiveStatusProjector(new ExpiryChecker($dateTime), $extensionFactory);
    }

    /**
     * The headline case: open, past its expiry, and the sweep has not run yet.
     *
     * The customer must be shown "expired" — and the row must still say "open", because that is what
     * the row says until the cron transitions it through the state machine.
     */
    public function testAnOpenOverdueProposalIsDerivedExpiredWhileTheStoredStatusStaysOpen(): void
    {
        $proposal = $this->proposal(ProposalInterface::STATUS_OPEN, self::PAST);

        $projected = $this->projector->project($proposal);

        $this->assertTrue($projected->getExtensionAttributes()->getIsExpired());
        $this->assertSame(
            ProposalInterface::STATUS_EXPIRED,
            $projected->getExtensionAttributes()->getEffectiveStatus()
        );

        // The data-corruption guard. If this ever fails, a read has started writing.
        $this->assertSame(
            ProposalInterface::STATUS_OPEN,
            $projected->getStatus(),
            'The read model must never mutate the stored status: the instance is identity-mapped.'
        );
        $this->assertSame(
            ProposalInterface::STATUS_OPEN,
            $proposal->getData(ProposalInterface::STATUS),
            'The status data key itself must be untouched, not merely the accessor.'
        );
        $this->assertSame($proposal, $projected, 'The projector returns the same instance it was given.');
    }

    /**
     * The projector may read the aggregate; it may not write to it. setStatus() is the one call that
     * would corrupt the identity-mapped instance, so it is forbidden by assertion, not by comment.
     */
    public function testTheProjectorNeverCallsSetStatus(): void
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getStatus')->willReturn(ProposalInterface::STATUS_OPEN);
        $proposal->method('getExpiresAt')->willReturn(self::PAST);
        $proposal->method('getExtensionAttributes')->willReturn(new ProposalExtension());
        $proposal->expects($this->never())->method('setStatus');

        $this->projector->project($proposal);
    }

    /**
     * A live proposal reports its stored status, verbatim, as the effective one.
     */
    public function testALiveProposalIsNotDerivedExpired(): void
    {
        $proposal = $this->projector->project(
            $this->proposal(ProposalInterface::STATUS_OPEN, self::FUTURE)
        );

        $this->assertFalse($proposal->getExtensionAttributes()->getIsExpired());
        $this->assertSame(
            ProposalInterface::STATUS_OPEN,
            $proposal->getExtensionAttributes()->getEffectiveStatus()
        );
        $this->assertSame(ProposalInterface::STATUS_OPEN, $proposal->getStatus());
    }

    /**
     * Expiry applies to open offers only (ADR-009). A draft with a stale date is not "expired" — it was
     * never on the table — and a proposal that has already been activated, ordered, revoked or swept is
     * past the question entirely. Reporting any of them as expired would tell the customer their live
     * order is dead.
     *
     * @dataProvider statusesUntouchedByExpiryProvider
     */
    public function testOnlyOpenProposalsAreDerivedExpired(string $status): void
    {
        $proposal = $this->projector->project($this->proposal($status, self::PAST));

        $this->assertFalse($proposal->getExtensionAttributes()->getIsExpired());
        $this->assertSame($status, $proposal->getExtensionAttributes()->getEffectiveStatus());
        $this->assertSame($status, $proposal->getStatus());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function statusesUntouchedByExpiryProvider(): array
    {
        return [
            'a draft past its expiry was never on the table' => [ProposalInterface::STATUS_DRAFT],
            'an activated proposal: the customer got there first' => [ProposalInterface::STATUS_ACTIVATED],
            'an ordered proposal is beyond expiry' => [ProposalInterface::STATUS_ORDERED],
            'a revoked proposal is already gone' => [ProposalInterface::STATUS_REVOKED],
            'an already-swept proposal is not expiring again' => [ProposalInterface::STATUS_EXPIRED],
        ];
    }

    /**
     * A proposal with no expiry date never expires, whatever the clock says.
     */
    public function testAProposalWithoutAnExpiryDateIsNeverDerivedExpired(): void
    {
        $proposal = $this->projector->project($this->proposal(ProposalInterface::STATUS_OPEN, null));

        $this->assertFalse($proposal->getExtensionAttributes()->getIsExpired());
        $this->assertSame(
            ProposalInterface::STATUS_OPEN,
            $proposal->getExtensionAttributes()->getEffectiveStatus()
        );
    }

    /**
     * Projecting a page costs nothing beyond the predicate: no queries, no writes.
     */
    public function testProjectAllProjectsEveryProposalOfAPage(): void
    {
        $overdue = $this->proposal(ProposalInterface::STATUS_OPEN, self::PAST);
        $live = $this->proposal(ProposalInterface::STATUS_OPEN, self::FUTURE);

        $projected = $this->projector->projectAll([$overdue, $live]);

        $this->assertCount(2, $projected);
        $this->assertTrue($projected[0]->getExtensionAttributes()->getIsExpired());
        $this->assertFalse($projected[1]->getExtensionAttributes()->getIsExpired());
        $this->assertSame(ProposalInterface::STATUS_OPEN, $overdue->getStatus());
    }

    /**
     * A real aggregate model on mocked framework plumbing — not a mock, because the assertion that
     * matters is about the model's own data, and a mock cannot lie about data it never had.
     */
    private function proposal(string $status, ?string $expiresAt): Proposal
    {
        $resource = $this->createMock(ProposalResource::class);
        $resource->method('getIdFieldName')->willReturn(ProposalInterface::ENTITY_ID);

        $extensionAttributesFactory = $this->createMock(ExtensionAttributesFactory::class);
        $extensionAttributesFactory->method('create')->willReturnCallback(
            static fn (): ProposalExtension => new ProposalExtension()
        );

        return new Proposal(
            $this->createMock(Context::class),
            $this->createMock(Registry::class),
            $extensionAttributesFactory,
            $this->createMock(AttributeValueFactory::class),
            new Json(),
            $this->createMock(FeeInterfaceFactory::class),
            $resource,
            null,
            [
                ProposalInterface::ENTITY_ID => 1,
                ProposalInterface::STATUS => $status,
                ProposalInterface::EXPIRES_AT => $expiresAt,
            ]
        );
    }
}
