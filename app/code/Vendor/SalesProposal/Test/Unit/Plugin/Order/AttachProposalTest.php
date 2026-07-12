<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Plugin\Order;

use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\ObjectFactory;
use Magento\Framework\Api\Search\FilterGroupBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Api\Data\OrderExtension;
use Magento\Sales\Api\Data\OrderExtensionFactory;
use Magento\Sales\Api\Data\OrderExtensionInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Plugin\Order\AttachProposal;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The order -> proposal reference: present when there is a proposal, ABSENT when there is not, and — the
 * assertion this class exists for — resolved for a whole page of orders in exactly ONE query.
 *
 * The N+1 here would not be a slow page, it would be a slow page that looks fine in review: "call
 * getByOrderId() for each row" is a two-line afterGetList that passes every functional test and issues
 * 200 queries on an admin grid. Only a query count can fail it, so the query count is asserted.
 */
class AttachProposalTest extends TestCase
{
    /**
     * @var OrderRepositoryInterface&MockObject
     */
    private OrderRepositoryInterface $orderRepository;

    /**
     * @var ProposalRepositoryInterface&MockObject
     */
    private ProposalRepositoryInterface $proposalRepository;

    /**
     * The search criteria the plugin built for its batch lookup, or null when it built none.
     */
    private ?SearchCriteriaInterface $batchCriteria = null;

    /**
     * How many list queries the plugin issued against the proposal repository.
     */
    private int $proposalListQueries = 0;

    private AttachProposal $plugin;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->proposalRepository = $this->createMock(ProposalRepositoryInterface::class);

        $extensionFactory = $this->createMock(OrderExtensionFactory::class);
        $extensionFactory->method('create')->willReturnCallback(
            static fn (): OrderExtension => new OrderExtension()
        );

        $this->plugin = new AttachProposal(
            $this->proposalRepository,
            $this->searchCriteriaBuilder(),
            $extensionFactory
        );
    }

    /**
     * A negotiated order carries both halves of the reference: the id, for a caller that only needs to
     * know that it was negotiated, and the aggregate, for the one that renders the fee lines from it.
     */
    public function testAfterGetAttachesBothTheProposalIdAndTheProposal(): void
    {
        $proposal = $this->proposal(31, 500);
        $this->proposalRepository->expects(self::once())
            ->method('getByOrderId')
            ->with(500)
            ->willReturn($proposal);

        $order = $this->order(500);

        $returned = $this->plugin->afterGet($this->orderRepository, $order);

        $extensionAttributes = $returned->getExtensionAttributes();
        self::assertInstanceOf(OrderExtensionInterface::class, $extensionAttributes);
        self::assertSame(31, $extensionAttributes->getSalesProposalId());
        self::assertSame($proposal, $extensionAttributes->getSalesProposal());
    }

    /**
     * The ordinary order — nearly every order in the store — gets NEITHER attribute. Not an id of zero,
     * not an empty proposal object: absent. An invented empty value would make every consumer responsible
     * for telling "no proposal" from "a proposal with id 0", and one of them would get it wrong.
     */
    public function testAfterGetLeavesTheAttributesUnsetOnAnOrderWithNoProposal(): void
    {
        $this->proposalRepository->method('getByOrderId')->willReturn(null);

        $returned = $this->plugin->afterGet($this->orderRepository, $this->order(501));

        $extensionAttributes = $returned->getExtensionAttributes();
        if ($extensionAttributes !== null) {
            self::assertNull($extensionAttributes->getSalesProposalId(), 'An id of 0 is not "no proposal".');
            self::assertNull($extensionAttributes->getSalesProposal());
        } else {
            self::assertNull($extensionAttributes, 'An order with no proposal needs no extension object.');
        }
    }

    /**
     * Whatever another module has already put on the order's extension object survives: it is shared with
     * shipping assignments, gift messages and payment info, and creating a fresh one would throw theirs
     * away.
     */
    public function testAfterGetPreservesExtensionAttributesAnotherModuleAlreadySet(): void
    {
        $this->proposalRepository->method('getByOrderId')->willReturn($this->proposal(31, 500));

        $existing = new OrderExtension();
        $existing->setConvertingFromQuote(true);
        $order = $this->order(500, $existing);

        $extensionAttributes = $this->plugin->afterGet($this->orderRepository, $order)->getExtensionAttributes();

        self::assertSame($existing, $extensionAttributes, 'The order kept its own extension object.');
        self::assertTrue($extensionAttributes->getConvertingFromQuote(), 'Another module\'s attribute survived.');
        self::assertSame(31, $extensionAttributes->getSalesProposalId());
    }

    /**
     * THE N+1 GUARD. Fifty orders — a perfectly ordinary admin grid page — must cost ONE proposal query.
     *
     * getByOrderId() must not be called at all here: the identity map would not save the loop either,
     * because a grid looks each order up exactly once, so a per-row lookup is fifty queries however
     * cleverly they are cached.
     */
    public function testAfterGetListResolvesFiftyOrdersInExactlyOneQuery(): void
    {
        $orders = [];
        for ($orderId = 1; $orderId <= 50; $orderId++) {
            $orders[] = $this->order($orderId);
        }

        // Two of the fifty were negotiated; the other forty-eight are ordinary orders.
        $this->stubProposalList([$this->proposal(31, 7), $this->proposal(32, 42)]);
        $this->proposalRepository->expects(self::never())->method('getByOrderId');

        $this->plugin->afterGetList($this->orderRepository, $this->searchResults($orders));

        self::assertSame(1, $this->proposalListQueries, 'A page of orders must cost exactly one proposal query.');
        self::assertNotNull($this->batchCriteria);

        $filters = $this->batchCriteria->getFilterGroups()[0]->getFilters();
        self::assertCount(1, $filters);
        self::assertSame(ProposalInterface::ORDER_ID, $filters[0]->getField());
        self::assertSame('in', $filters[0]->getConditionType(), 'The whole page is resolved by one IN().');
        self::assertSame(range(1, 50), $filters[0]->getValue(), 'Every order id on the page must be asked for.');
        self::assertNull(
            $this->batchCriteria->getPageSize(),
            'No page size: naming one would expose the batch to the repository page-size cap, which would '
            . 'silently drop the proposals of the orders past it.'
        );
    }

    /**
     * And the batch has to land on the right rows: each order gets ITS proposal, the others get none.
     */
    public function testAfterGetListAttachesEachProposalToTheOrderItBelongsTo(): void
    {
        $negotiated = $this->order(7);
        $ordinary = $this->order(8);
        $alsoNegotiated = $this->order(9);

        $seven = $this->proposal(31, 7);
        $nine = $this->proposal(32, 9);
        $this->stubProposalList([$seven, $nine]);

        $page = $this->searchResults([$negotiated, $ordinary, $alsoNegotiated]);

        $this->plugin->afterGetList($this->orderRepository, $page);

        self::assertSame($seven, $negotiated->getExtensionAttributes()->getSalesProposal());
        self::assertSame(31, $negotiated->getExtensionAttributes()->getSalesProposalId());
        self::assertSame($nine, $alsoNegotiated->getExtensionAttributes()->getSalesProposal());
        self::assertNull(
            $ordinary->getExtensionAttributes()?->getSalesProposal(),
            'An order with no proposal in the batch must be left alone.'
        );
    }

    /**
     * A page of orders none of which was negotiated — the common case — still costs one query, and
     * decorates nothing.
     */
    public function testAfterGetListOfOrdinaryOrdersAttachesNothing(): void
    {
        $order = $this->order(11);
        $this->stubProposalList([]);

        $this->plugin->afterGetList($this->orderRepository, $this->searchResults([$order]));

        self::assertSame(1, $this->proposalListQueries);
        self::assertNull($order->getExtensionAttributes()?->getSalesProposal());
    }

    /**
     * An empty page asks nothing at all: no ids, no query, no `order_id IN ()`.
     */
    public function testAfterGetListOfAnEmptyPageIssuesNoQuery(): void
    {
        $this->proposalRepository->expects(self::never())->method('getList');
        $this->proposalRepository->expects(self::never())->method('getByOrderId');

        $searchResults = $this->searchResults([]);

        self::assertSame(
            $searchResults,
            $this->plugin->afterGetList($this->orderRepository, $searchResults)
        );
    }

    /**
     * Put the given proposals behind the proposal repository's getList(), counting the calls.
     *
     * @param ProposalInterface[] $proposals
     */
    private function stubProposalList(array $proposals): void
    {
        $searchResults = $this->createMock(ProposalSearchResultsInterface::class);
        $searchResults->method('getItems')->willReturn($proposals);

        $this->proposalRepository->method('getList')->willReturnCallback(
            function (SearchCriteriaInterface $searchCriteria) use ($searchResults): ProposalSearchResultsInterface {
                $this->proposalListQueries++;
                $this->batchCriteria = $searchCriteria;

                return $searchResults;
            }
        );
    }

    /**
     * A real SearchCriteriaBuilder on real builders.
     *
     * The criteria the plugin builds IS the thing under test in the N+1 assertion — one IN() over every
     * id on the page — so it must be the real object, not a mock that records the intention to build one.
     * Only the object manager behind the framework's ObjectFactory is stubbed, and all it ever does is
     * `new SearchCriteria($data)` / `new Filter($data)`: they are plain data objects.
     */
    private function searchCriteriaBuilder(): SearchCriteriaBuilder
    {
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('create')->willReturnCallback(
            /** @param array<string, mixed> $arguments */
            static fn (string $type, array $arguments = []): object => new $type($arguments['data'] ?? [])
        );

        $objectFactory = new ObjectFactory($objectManager);
        $filterBuilder = new FilterBuilder($objectFactory);

        return new SearchCriteriaBuilder(
            $objectFactory,
            new FilterGroupBuilder($objectFactory, $filterBuilder),
            $filterBuilder
        );
    }

    /**
     * @param OrderInterface[] $orders
     * @return OrderSearchResultInterface&MockObject
     */
    private function searchResults(array $orders): OrderSearchResultInterface
    {
        $searchResults = $this->createMock(OrderSearchResultInterface::class);
        $searchResults->method('getItems')->willReturn($orders);

        return $searchResults;
    }

    /**
     * An order mock that actually holds the extension attributes set on it.
     *
     * @return OrderInterface&MockObject
     */
    private function order(int $orderId, ?OrderExtensionInterface $extensionAttributes = null): OrderInterface
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getEntityId')->willReturn($orderId);
        $order->method('getExtensionAttributes')->willReturnCallback(
            static function () use (&$extensionAttributes): ?OrderExtensionInterface {
                return $extensionAttributes;
            }
        );
        $order->method('setExtensionAttributes')->willReturnCallback(
            static function (OrderExtensionInterface $set) use (&$extensionAttributes, $order): OrderInterface {
                $extensionAttributes = $set;

                return $order;
            }
        );

        return $order;
    }

    /**
     * @return ProposalInterface&MockObject
     */
    private function proposal(int $proposalId, int $orderId): ProposalInterface
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getEntityId')->willReturn($proposalId);
        $proposal->method('getOrderId')->willReturn($orderId);

        return $proposal;
    }
}
