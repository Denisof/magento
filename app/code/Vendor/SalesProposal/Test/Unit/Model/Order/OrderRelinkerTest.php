<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Order;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Sales\Api\Data\OrderInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Event\ProposalOrderedPayload;
use Vendor\SalesProposal\Model\Order\OrderRelinker;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The relinker's contract, edge by edge: the same order is SILENCE, a foreign order is a refused,
 * logged anomaly that writes nothing, and a genuine retry order moves the link with exactly one
 * dispatch whose payload names both orders — the audit line that explains the re-link.
 */
class OrderRelinkerTest extends TestCase
{
    private const PROPOSAL_ID = 42;
    private const CUSTOMER_ID = 5;
    private const QUOTE_ID = 900;
    private const OLD_ORDER_ID = 1000;
    private const NEW_ORDER_ID = 1001;
    private const NOW = '2026-07-14 15:00:00';

    /**
     * @var ProposalRepositoryInterface&MockObject
     */
    private ProposalRepositoryInterface $proposalRepository;

    /**
     * @var ManagerInterface&MockObject
     */
    private ManagerInterface $eventManager;

    /**
     * @var LoggerInterface&MockObject
     */
    private LoggerInterface $logger;

    private OrderRelinker $relinker;

    protected function setUp(): void
    {
        $this->proposalRepository = $this->createMock(ProposalRepositoryInterface::class);
        $this->eventManager = $this->createMock(ManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturn(self::NOW);

        $this->relinker = new OrderRelinker(
            $this->proposalRepository,
            $this->eventManager,
            $dateTime,
            $this->logger
        );
    }

    /**
     * The genuine retry: the link moves to the new order, is persisted BEFORE the dispatch
     * (ADR-007's ordering), and the single salesproposal_ordered payload carries both order ids —
     * one event, one audit line, the whole story.
     */
    public function testARetryOrderMovesTheLinkAndAnnouncesBothIds(): void
    {
        $proposal = $this->proposal(self::OLD_ORDER_ID);
        $proposal->expects(self::once())->method('setOrderId')->with(self::NEW_ORDER_ID);
        $this->proposalRepository->expects(self::once())->method('save')->with($proposal)->willReturn($proposal);

        $dispatched = null;
        $this->eventManager->expects(self::once())->method('dispatch')
            ->willReturnCallback(function (string $name, array $data) use (&$dispatched): void {
                self::assertSame(ProposalOrderedPayload::EVENT_NAME, $name);
                $dispatched = $data['payload'];
            });

        $this->relinker->relink($proposal, $this->order(self::NEW_ORDER_ID));

        self::assertInstanceOf(ProposalOrderedPayload::class, $dispatched);
        self::assertSame(self::NEW_ORDER_ID, $dispatched->getOrderId());
        self::assertSame(self::OLD_ORDER_ID, $dispatched->getPreviousOrderId());
        self::assertSame(self::QUOTE_ID, $dispatched->getQuoteId());
        self::assertSame(
            ['quote_id' => self::QUOTE_ID, 'order_id' => self::NEW_ORDER_ID, 'previous_order_id' => self::OLD_ORDER_ID],
            $dispatched->getEventContext(),
            'The audit line built from this context must name the dead order AND the real one.'
        );
    }

    /**
     * The at-least-once replay: the same order id means nothing changed, so NOTHING happens — no
     * save, no dispatch, and (the point of this bolt's fourth AC) no error log crying wolf.
     */
    public function testTheSameOrderIsASilentIdempotentNoOp(): void
    {
        $proposal = $this->proposal(self::OLD_ORDER_ID);
        $proposal->expects(self::never())->method('setOrderId');
        $this->proposalRepository->expects(self::never())->method('save');
        $this->eventManager->expects(self::never())->method('dispatch');
        $this->logger->expects(self::never())->method('error');

        $this->relinker->relink($proposal, $this->order(self::OLD_ORDER_ID));
    }

    /**
     * A wrong re-link rewrites financial history, so the quote linkage is re-validated HERE, not
     * trusted from the caller: an order from some other cart is refused, logged with every id an
     * operator needs, and writes nothing.
     */
    public function testAnOrderFromAForeignCartIsRefusedAndLogged(): void
    {
        $proposal = $this->proposal(self::OLD_ORDER_ID);
        $proposal->expects(self::never())->method('setOrderId');
        $this->proposalRepository->expects(self::never())->method('save');
        $this->eventManager->expects(self::never())->method('dispatch');

        $this->logger->expects(self::once())->method('error')
            ->with(
                self::stringContains('does not come from the proposal'),
                self::callback(
                    static fn (array $context): bool =>
                        $context['proposal_id'] === self::PROPOSAL_ID
                        && $context['order_id'] === self::NEW_ORDER_ID
                        && $context['order_quote_id'] === 777
                )
            );

        $this->relinker->relink($proposal, $this->order(self::NEW_ORDER_ID, 777));
    }

    /**
     * A proposal-typed mock reporting the given current order id and the fixture quote linkage.
     *
     * @return ProposalInterface&MockObject
     */
    private function proposal(int $currentOrderId): ProposalInterface
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getEntityId')->willReturn(self::PROPOSAL_ID);
        $proposal->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $proposal->method('getMaterializedQuoteId')->willReturn(self::QUOTE_ID);
        $proposal->method('getOrderId')->willReturn($currentOrderId);

        return $proposal;
    }

    /**
     * An order-typed mock with the given id, placed from the given quote.
     *
     * @return OrderInterface&MockObject
     */
    private function order(int $orderId, int $quoteId = self::QUOTE_ID): OrderInterface
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getEntityId')->willReturn($orderId);
        $order->method('getQuoteId')->willReturn($quoteId);

        return $order;
    }
}
