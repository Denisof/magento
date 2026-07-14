<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Order\OrderRelinker;
use Vendor\SalesProposal\Model\Proposal\StateMachine;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposal\Observer\OrderPlacedObserver;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The observer runs on EVERY checkout in the store, so its two safety properties matter more than its
 * happy path: an ordinary order is a one-lookup no-op that never touches the state machine, and NO
 * failure — not even the expected replay of an at-least-once event delivery — is ever rethrown into a
 * completed, paid checkout. The close itself is one delegation: the machine validates, stamps
 * order_id, saves and dispatches; the observer only supplies the context.
 */
class OrderPlacedObserverTest extends TestCase
{
    private const PROPOSAL_ID = 42;
    private const CUSTOMER_ID = 5;
    private const QUOTE_ID = 900;
    private const ORDER_ID = 1000;

    /**
     * @var ProposalRepositoryInterface&MockObject
     */
    private ProposalRepositoryInterface $proposalRepository;

    /**
     * @var StateMachine&MockObject
     */
    private StateMachine $stateMachine;

    /**
     * @var LoggerInterface&MockObject
     */
    private LoggerInterface $logger;

    /**
     * @var OrderRelinker&MockObject
     */
    private OrderRelinker $orderRelinker;

    private OrderPlacedObserver $observer;

    protected function setUp(): void
    {
        $this->proposalRepository = $this->createMock(ProposalRepositoryInterface::class);
        $this->stateMachine = $this->createMock(StateMachine::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->orderRelinker = $this->createMock(OrderRelinker::class);

        $this->observer = new OrderPlacedObserver(
            $this->proposalRepository,
            $this->stateMachine,
            $this->orderRelinker,
            $this->logger
        );
    }

    /**
     * The close: the proposal behind the order's quote moves to ordered EXCLUSIVELY through the state
     * machine, attributed to the proposal's own customer, carrying the order id the machine stamps.
     */
    public function testAMaterializedQuotesOrderClosesTheProposalThroughTheStateMachine(): void
    {
        $proposal = $this->proposal();
        $this->proposalRepository->expects(self::once())
            ->method('getByQuoteId')
            ->with(self::QUOTE_ID)
            ->willReturn($proposal);

        $this->stateMachine->expects(self::once())->method('transition')
            ->with(
                $proposal,
                ProposalInterface::STATUS_ORDERED,
                self::callback(
                    static fn (TransitionContext $context): bool =>
                        $context->getActorType() === TransitionContext::ACTOR_CUSTOMER
                        && $context->getActorId() === self::CUSTOMER_ID
                        && $context->getOrderId() === self::ORDER_ID
                )
            )
            ->willReturn($proposal);

        $this->observer->execute($this->observerFor(['order' => $this->order()]));
    }

    /**
     * The fast exit: an order whose quote has no proposal — nearly every order in the store — costs one
     * repository question (request-cached, negatives included) and never touches the state machine.
     */
    public function testAnOrdinaryOrderIsANoOp(): void
    {
        $this->proposalRepository->expects(self::once())
            ->method('getByQuoteId')
            ->with(self::QUOTE_ID)
            ->willReturn(null);
        $this->stateMachine->expects(self::never())->method('transition');
        $this->logger->expects(self::never())->method('error');

        $this->observer->execute($this->observerFor(['order' => $this->order()]));
    }

    /**
     * The Multishipping shape: an `orders` array is handled order by order, and non-order entries in a
     * malformed payload are skipped rather than fatal.
     */
    public function testTheOrdersArrayShapeIsReadDefensively(): void
    {
        $proposal = $this->proposal();
        $this->proposalRepository->method('getByQuoteId')->willReturnMap([
            [self::QUOTE_ID, $proposal],
            [901, null],
        ]);
        $this->stateMachine->expects(self::once())->method('transition')->willReturn($proposal);

        $this->observer->execute($this->observerFor([
            'orders' => [$this->order(), 'not-an-order', $this->order(901, 1001)],
        ]));
    }

    /**
     * An event with neither shape — or no order at all — is tolerated silently. This observer must
     * never be the reason a checkout breaks.
     */
    public function testAMalformedPayloadIsTolerated(): void
    {
        $this->proposalRepository->expects(self::never())->method('getByQuoteId');

        $this->observer->execute($this->observerFor([]));
        $this->observer->execute($this->observerFor(['order' => 'not-an-order']));
    }

    /**
     * A genuinely failed transition (infrastructure, not replay) is LOGGED with its full context —
     * proposal, order, quote, exception — and never rethrown: the order is real and paid, and an
     * error page over a successful purchase is the one outcome this observer may not produce.
     */
    public function testAFailedTransitionIsLoggedWithContextAndNeverRethrown(): void
    {
        $proposal = $this->proposal(ProposalInterface::STATUS_ENABLED);
        $this->proposalRepository->method('getByQuoteId')->willReturn($proposal);
        $cause = new InvalidTransitionException(__('persistence refused'));
        $this->stateMachine->method('transition')->willThrowException($cause);

        $this->logger->expects(self::once())->method('error')
            ->with(
                self::stringContains('could not be closed'),
                self::callback(
                    static fn (array $context): bool =>
                        $context['proposal_id'] === self::PROPOSAL_ID
                        && $context['order_id'] === self::ORDER_ID
                        && $context['quote_id'] === self::QUOTE_ID
                        && $context['exception'] === $cause
                )
            );

        $this->observer->execute($this->observerFor(['order' => $this->order()]));
    }

    /**
     * The payment-retry window (bolt 024): an already-ordered proposal seeing an order is the
     * relinker's business — the state machine is never asked for the illegal ordered -> ordered
     * move, and nothing is logged as an error. The relinker itself decides between the silent
     * same-order no-op and the real re-link.
     */
    public function testAnAlreadyOrderedProposalIsHandedToTheRelinkerNotTheMachine(): void
    {
        $proposal = $this->proposal(ProposalInterface::STATUS_ORDERED);
        $this->proposalRepository->method('getByQuoteId')->willReturn($proposal);
        $order = $this->order();

        $this->orderRelinker->expects(self::once())->method('relink')->with($proposal, $order);
        $this->stateMachine->expects(self::never())->method('transition');
        $this->logger->expects(self::never())->method('error');

        $this->observer->execute($this->observerFor(['order' => $order]));
    }

    /**
     * And when the relinker itself fails, the same outermost rule holds: logged with context,
     * never rethrown over a successful purchase.
     */
    public function testAFailedRelinkIsLoggedWithContextAndNeverRethrown(): void
    {
        $proposal = $this->proposal(ProposalInterface::STATUS_ORDERED);
        $this->proposalRepository->method('getByQuoteId')->willReturn($proposal);
        $cause = new \RuntimeException('deadlock');
        $this->orderRelinker->method('relink')->willThrowException($cause);

        $this->logger->expects(self::once())->method('error')
            ->with(
                self::stringContains('could not be re-linked'),
                self::callback(
                    static fn (array $context): bool =>
                        $context['proposal_id'] === self::PROPOSAL_ID
                        && $context['order_id'] === self::ORDER_ID
                        && $context['exception'] === $cause
                )
            );

        $this->observer->execute($this->observerFor(['order' => $this->order()]));
    }

    /**
     * An order that carries no quote id at all (defensive: some programmatic order sources) is skipped
     * before the repository is even asked.
     */
    public function testAnOrderWithoutAQuoteIdIsSkipped(): void
    {
        $this->proposalRepository->expects(self::never())->method('getByQuoteId');
        $this->stateMachine->expects(self::never())->method('transition');

        $order = $this->createMock(Order::class);
        $order->method('getQuoteId')->willReturn(null);

        $this->observer->execute($this->observerFor(['order' => $order]));
    }

    /**
     * An Observer wrapping a real Event that carries the given data.
     *
     * @param array<string, mixed> $data
     */
    private function observerFor(array $data): Observer
    {
        return new Observer(['event' => new Event($data)]);
    }

    private function order(int $quoteId = self::QUOTE_ID, int $orderId = self::ORDER_ID): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getQuoteId')->willReturn($quoteId);
        $order->method('getEntityId')->willReturn($orderId);

        return $order;
    }

    private function proposal(string $status = ProposalInterface::STATUS_ENABLED): ProposalInterface
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getEntityId')->willReturn(self::PROPOSAL_ID);
        $proposal->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $proposal->method('getStatus')->willReturn($status);

        return $proposal;
    }
}
