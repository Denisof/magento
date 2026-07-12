<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Plugin\Repository;

use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Expiry\EffectiveStatusProjector;
use Vendor\SalesProposal\Model\Expiry\ExpiryChecker;
use Vendor\SalesProposal\Plugin\Repository\ProjectEffectiveStatus;
use Vendor\SalesProposalApi\Api\Data\ProposalExtension;
use Vendor\SalesProposalApi\Api\Data\ProposalExtensionFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalExtensionInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Derived expiry belongs to reading a proposal, not to the route that asked for it.
 *
 * The first version projected inside the query service, so the customer plane told the truth and the
 * sales-plane endpoints — which bind straight to the repository — did not: an offer whose expiry had
 * passed still reported "open" to a sales rep or an integration polling the list. Projecting on the way
 * out of the repository closes that, and closes it permanently: a route added next year cannot forget to
 * project, because there is nothing left to remember.
 */
class ProjectEffectiveStatusTest extends TestCase
{
    private const NOW = '2026-07-12 12:00:00';

    /**
     * @var ProposalRepositoryInterface&MockObject
     */
    private ProposalRepositoryInterface $repository;

    private ProjectEffectiveStatus $plugin;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(ProposalRepositoryInterface::class);

        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturn(self::NOW);

        $extensionFactory = $this->createMock(ProposalExtensionFactory::class);
        $extensionFactory->method('create')->willReturnCallback(
            static fn (): ProposalExtension => new ProposalExtension()
        );

        $this->plugin = new ProjectEffectiveStatus(
            new EffectiveStatusProjector(new ExpiryChecker($dateTime), $extensionFactory)
        );
    }

    /**
     * A single read — the sales plane's GET /V1/sales-proposals/:id among them — learns that the offer
     * is gone, while the stored status stays exactly as the state machine last left it.
     */
    public function testAReadOfAnOverdueProposalCarriesTheDerivedExpiryWithoutTouchingTheStoredStatus(): void
    {
        $proposal = $this->overdueProposal();

        $projected = $this->plugin->afterGet($this->repository, $proposal);

        self::assertTrue($projected->getExtensionAttributes()->getIsExpired());
        self::assertSame(
            ProposalInterface::STATUS_EXPIRED,
            $projected->getExtensionAttributes()->getEffectiveStatus()
        );
        self::assertSame(
            ProposalInterface::STATUS_OPEN,
            $projected->getStatus(),
            'The stored status must survive the read: writing it here would persist "expired" on the next '
            . 'save with no state machine, no event and no audit line.'
        );
    }

    /**
     * Every row of a listing, too — a grid of offers must not show "Open" beside one that has expired.
     */
    public function testEveryRowOfAListingIsProjected(): void
    {
        $searchResults = $this->createMock(ProposalSearchResultsInterface::class);
        $searchResults->method('getItems')->willReturn([$this->overdueProposal(), $this->overdueProposal()]);

        $returned = $this->plugin->afterGetList($this->repository, $searchResults);

        foreach ($returned->getItems() as $row) {
            self::assertTrue($row->getExtensionAttributes()->getIsExpired());
        }
    }

    /**
     * The guard asks this question about every ordinary cart in the shop, and the answer is almost always
     * "no proposal here". Null must stay null rather than becoming a projection of nothing.
     */
    public function testAnUnlinkedQuoteStillAnswersNull(): void
    {
        self::assertNull($this->plugin->afterGetByQuoteId($this->repository, null));
    }

    /**
     * The reverse order lookup is a read of the aggregate like any other, and it is projected like any
     * other — including its null, which the great majority of orders answer with.
     */
    public function testTheOrderLookupIsProjectedToo(): void
    {
        $projected = $this->plugin->afterGetByOrderId($this->repository, $this->overdueProposal());

        self::assertTrue($projected->getExtensionAttributes()->getIsExpired());
        self::assertNull($this->plugin->afterGetByOrderId($this->repository, null));
    }

    /**
     * A proposal that is not expired says so plainly, rather than being left with no answer at all.
     */
    public function testALiveProposalIsProjectedAsNotExpired(): void
    {
        $projected = $this->plugin->afterGet($this->repository, $this->proposal(
            ProposalInterface::STATUS_OPEN,
            '2027-01-01 00:00:00'
        ));

        self::assertFalse($projected->getExtensionAttributes()->getIsExpired());
        self::assertSame(
            ProposalInterface::STATUS_OPEN,
            $projected->getExtensionAttributes()->getEffectiveStatus()
        );
    }

    /**
     * An open proposal whose expiry passed an hour ago, with the sweep not yet run.
     *
     * @return ProposalInterface&MockObject
     */
    private function overdueProposal(): ProposalInterface
    {
        return $this->proposal(ProposalInterface::STATUS_OPEN, '2026-07-12 11:00:00');
    }

    /**
     * A proposal mock that actually holds the extension attributes set on it.
     *
     * @return ProposalInterface&MockObject
     */
    private function proposal(string $status, ?string $expiresAt): ProposalInterface
    {
        $extension = null;

        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getStatus')->willReturn($status);
        $proposal->method('getExpiresAt')->willReturn($expiresAt);
        $proposal->method('getExtensionAttributes')->willReturnCallback(
            static function () use (&$extension): ?ProposalExtensionInterface {
                return $extension;
            }
        );
        $proposal->method('setExtensionAttributes')->willReturnCallback(
            static function (ProposalExtensionInterface $set) use (&$extension, $proposal): ProposalInterface {
                $extension = $set;

                return $proposal;
            }
        );

        return $proposal;
    }
}
