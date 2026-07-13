<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Materializer;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Actor\ActorResolver;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Model\Materializer\ActivationPreflight;
use Vendor\SalesProposal\Model\Materializer\CartSwitcher;
use Vendor\SalesProposal\Model\Materializer\ProposalMaterializer;
use Vendor\SalesProposal\Model\Materializer\QuoteBuilder;
use Vendor\SalesProposal\Model\Materializer\TotalVerifier;
use Vendor\SalesProposal\Model\Proposal\StateMachine;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposal\Model\ProposalRepository;
use Vendor\SalesProposal\Model\ResourceModel\Proposal as ProposalResource;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * The coordinator owns the ORDER and the TRANSACTION. What is asserted here is that the pre-flight
 * happens outside the transaction, the build/link/verify/transition happen inside it in that order, a
 * commit closes a success and a rollback closes any failure — and that a rollback restores the identity
 * map so a stale link cannot survive it.
 */
class ProposalMaterializerTest extends TestCase
{
    private const PROPOSAL_ID = 42;
    private const QUOTE_ID = 900;
    private const CUSTOMER_ID = 5;
    private const OLD_QUOTE_ID = 700;

    /**
     * @var ProposalRepository&MockObject
     */
    private ProposalRepository $proposalRepository;

    /**
     * @var ActivationPreflight&MockObject
     */
    private ActivationPreflight $preflight;

    /**
     * @var QuoteBuilder&MockObject
     */
    private QuoteBuilder $quoteBuilder;

    /**
     * @var TotalVerifier&MockObject
     */
    private TotalVerifier $totalVerifier;

    /**
     * @var StateMachine&MockObject
     */
    private StateMachine $stateMachine;

    /**
     * @var AdapterInterface&MockObject
     */
    private AdapterInterface $connection;

    /**
     * @var CartSwitcher&MockObject
     */
    private CartSwitcher $cartSwitcher;

    /**
     * @var CartRepositoryInterface&MockObject
     */
    private CartRepositoryInterface $cartRepository;

    /**
     * @var Quote&MockObject
     */
    private Quote $quote;

    /**
     * @var ProposalInterface&MockObject
     */
    private ProposalInterface $proposal;

    /**
     * The stored status the proposal mock reports; re-enable tests flip it to enabled.
     */
    private string $proposalStatus = ProposalInterface::STATUS_OPEN;

    /**
     * The linkage the proposal mock reports; re-enable tests point it at an existing quote.
     */
    private ?int $linkedQuoteId = null;

    /**
     * The call sequence, appended to by the collaborator stubs, for the ordering assertions.
     *
     * @var string[]
     */
    private array $calls = [];

    /**
     * The status the state machine was asked to transition to, captured by the recording stub.
     */
    private ?string $transitionTarget = null;

    /**
     * What the locking read answers: the customer's currently enabled proposal id, or null.
     */
    private ?int $enabledIdForUpdate = null;

    /**
     * Additional proposals the repository stub can serve, keyed by id (the demotion target).
     *
     * @var array<int, ProposalInterface>
     */
    private array $otherProposals = [];

    /**
     * Every transition the machine stub recorded: [proposal id, target, context].
     *
     * @var array<int, array{int, string, TransitionContext}>
     */
    private array $transitions = [];

    /**
     * @var ProposalResource&MockObject
     */
    private ProposalResource $proposalResource;

    private ProposalMaterializer $materializer;

    protected function setUp(): void
    {
        $this->proposalRepository = $this->createMock(ProposalRepository::class);
        $this->preflight = $this->createMock(ActivationPreflight::class);
        $this->quoteBuilder = $this->createMock(QuoteBuilder::class);
        $this->totalVerifier = $this->createMock(TotalVerifier::class);
        $this->stateMachine = $this->createMock(StateMachine::class);
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->cartSwitcher = $this->createMock(CartSwitcher::class);
        $this->cartRepository = $this->createMock(CartRepositoryInterface::class);

        $actorResolver = $this->createMock(ActorResolver::class);
        $actorResolver->method('resolve')->willReturn(TransitionContext::customer(self::CUSTOMER_ID));

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($this->connection);

        $this->quote = $this->createMock(Quote::class);
        $this->quote->method('getId')->willReturn(self::QUOTE_ID);

        $this->proposal = $this->createMock(ProposalInterface::class);
        $this->proposal->method('getEntityId')->willReturn(self::PROPOSAL_ID);
        $this->proposal->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $this->proposal->method('getStatus')->willReturnCallback(fn (): string => $this->proposalStatus);
        $this->proposal->method('getMaterializedQuoteId')->willReturnCallback(fn (): ?int => $this->linkedQuoteId);
        $this->proposalRepository->method('get')->willReturnCallback(
            function (int $id): ProposalInterface {
                if ($id === self::PROPOSAL_ID) {
                    return $this->proposal;
                }
                if (isset($this->otherProposals[$id])) {
                    return $this->otherProposals[$id];
                }

                throw new NoSuchEntityException(__('no proposal %1', $id));
            }
        );

        $this->recordOrder();

        $this->proposalResource = $this->createMock(ProposalResource::class);
        $this->proposalResource->method('getEnabledIdForUpdate')
            ->willReturnCallback(fn (): ?int => $this->enabledIdForUpdate);

        $this->materializer = new ProposalMaterializer(
            $this->proposalRepository,
            $this->preflight,
            $this->quoteBuilder,
            $this->totalVerifier,
            $this->stateMachine,
            $actorResolver,
            $resourceConnection,
            $this->cartSwitcher,
            $this->cartRepository,
            $this->proposalResource,
            $this->createMock(LoggerInterface::class)
        );
    }

    /**
     * The happy path: pre-flight OUTSIDE the transaction, then build -> link -> verify -> transition
     * INSIDE it, closed by exactly one commit and no rollback. The proposal is linked to the built quote,
     * and the transition targets ACTIVATED.
     */
    public function testHappyPathRunsTheSequenceInOrderInsideOneTransaction(): void
    {
        $this->proposal->expects(self::once())->method('setMaterializedQuoteId')->with(self::QUOTE_ID);

        $result = $this->materializer->materialize(self::PROPOSAL_ID);

        self::assertSame($this->quote, $result);
        self::assertSame(
            [
                'preflight',
                'begin',
                'build',
                'save',
                'verify',
                'persist-quote',
                'transition:42:enabled',
                'transition',
                'commit',
            ],
            $this->calls,
            'The verified fee-inclusive totals are persisted before the transition, inside the transaction.'
        );
        self::assertSame(
            ProposalInterface::STATUS_ENABLED,
            $this->transitionTarget,
            'The status must be written only via a transition to enabled.'
        );
    }

    /**
     * A pre-flight refusal must leave zero trace: the transaction is never even opened, and the typed
     * refusal propagates unchanged.
     */
    public function testAPreflightRefusalNeverOpensTheTransaction(): void
    {
        $this->preflight->method('assertCanMaterialize')
            ->willThrowException(new InvalidTransitionException(__('not open')));

        $this->connection->expects(self::never())->method('beginTransaction');
        $this->connection->expects(self::never())->method('rollBack');

        $this->expectException(InvalidTransitionException::class);
        $this->materializer->materialize(self::PROPOSAL_ID);
    }

    /**
     * A post-flight mismatch aborts everything: rollBack, never commit; the in-memory link is nulled and
     * the identity map invalidated so a same-request re-read cannot see a link the DB no longer has; and
     * the caller gets the typed total_mismatch validation error unchanged.
     */
    public function testAVerificationMismatchRollsBackAndInvalidatesTheIdentityMap(): void
    {
        $this->quoteBuilder->method('buildFor')->willReturn($this->quote);
        $this->proposalRepository->method('save')->willReturnArgument(0);
        $this->linkedQuoteId = self::QUOTE_ID;
        $mismatch = new ProposalValidationException(__('drift'), ErrorCode::TOTAL_MISMATCH);
        $this->totalVerifier->method('verify')->willThrowException($mismatch);

        $linkArgs = [];
        $this->proposal->method('setMaterializedQuoteId')->willReturnCallback(
            function (?int $value) use (&$linkArgs): ProposalInterface {
                $linkArgs[] = $value;
                return $this->proposal;
            }
        );

        $this->connection->expects(self::once())->method('rollBack');
        $this->connection->expects(self::never())->method('commit');
        $this->proposalRepository->expects(self::once())->method('invalidate')->with(self::QUOTE_ID);
        $this->stateMachine->expects(self::never())->method('transition');

        try {
            $this->materializer->materialize(self::PROPOSAL_ID);
            self::fail('A verification mismatch must abort the activation.');
        } catch (ProposalValidationException $e) {
            self::assertSame($mismatch, $e, 'A typed domain exception must propagate unchanged.');
        }

        self::assertSame(
            [self::QUOTE_ID, null],
            $linkArgs,
            'The link is set then nulled on rollback, so no stale link survives.'
        );
    }

    /**
     * An unexpected failure inside the transaction (a deadlock, a framework error) rolls back and is
     * wrapped as a typed domain exception with a machine code, the original cause always chained, so the
     * caller never receives a leaked, unmapped framework exception.
     */
    public function testAnUnexpectedFailureIsRolledBackAndWrappedWithTheCauseChained(): void
    {
        $this->quoteBuilder->method('buildFor')->willReturn($this->quote);
        $this->proposalRepository->method('save')->willReturnArgument(0);
        $cause = new \RuntimeException('deadlock found when trying to get lock');
        $this->totalVerifier->method('verify')->willThrowException($cause);

        $this->connection->expects(self::once())->method('rollBack');

        try {
            $this->materializer->materialize(self::PROPOSAL_ID);
            self::fail('An unexpected failure must surface as a domain exception.');
        } catch (ProposalValidationException $e) {
            self::assertSame(ErrorCode::MATERIALIZATION_FAILED, $e->getErrorCode());
            self::assertSame($cause, $e->getPrevious(), 'The original cause must be chained.');
        }
    }

    /**
     * A NoSuchEntityException raised inside the transaction is part of the contract's vocabulary and
     * passes through untouched, not wrapped.
     */
    public function testNoSuchEntityPassesThroughUnwrapped(): void
    {
        $missing = new NoSuchEntityException(__('no such product'));
        $this->quoteBuilder->method('buildFor')->willThrowException($missing);

        $this->connection->expects(self::once())->method('rollBack');

        $this->expectExceptionObject($missing);
        $this->materializer->materialize(self::PROPOSAL_ID);
    }

    /**
     * Re-enable, cart still there (story 004): the existing materialized quote is switched back to
     * active inside a transaction — and NOTHING else happens. No preflight, no rebuild, no
     * verification, no state-machine call: nothing about the aggregate changed, so no event may
     * pretend it did (ADR-008).
     */
    public function testReEnableSwitchesTheExistingCartAndTouchesNothingElse(): void
    {
        $this->proposalStatus = ProposalInterface::STATUS_ENABLED;
        $this->linkedQuoteId = self::QUOTE_ID;
        $this->cartRepository->method('get')->with(self::QUOTE_ID)->willReturn($this->quote);

        $this->cartSwitcher->expects(self::once())->method('switchTo')
            ->with($this->quote, self::CUSTOMER_ID)
            ->willReturnCallback(function (): void {
                $this->calls[] = 'switch';
            });

        $this->preflight->expects(self::never())->method('assertCanMaterialize');
        $this->preflight->expects(self::never())->method('assertCanRematerialize');
        $this->quoteBuilder->expects(self::never())->method('buildFor');
        $this->totalVerifier->expects(self::never())->method('verify');
        $this->stateMachine->expects(self::never())->method('transition');
        $this->proposal->expects(self::never())->method('setMaterializedQuoteId');

        $result = $this->materializer->materialize(self::PROPOSAL_ID);

        self::assertSame($this->quote, $result);
        self::assertSame(['begin', 'switch', 'commit'], $this->calls);
    }

    /**
     * Re-enable, cart gone (story 004 corrected AC, ADR-013): a fresh quote is re-materialized through
     * the reduced preflight (gates 3-5), relinked and re-verified — still with NO transition and no
     * activation event, because the proposal is already enabled.
     */
    public function testReEnableWithAGoneCartRematerializesWithoutATransition(): void
    {
        $this->proposalStatus = ProposalInterface::STATUS_ENABLED;
        $this->linkedQuoteId = self::OLD_QUOTE_ID;
        $this->cartRepository->method('get')->with(self::OLD_QUOTE_ID)
            ->willThrowException(new NoSuchEntityException(__('cleaned by cron')));

        $this->preflight->expects(self::once())->method('assertCanRematerialize')
            ->willReturnCallback(function (): void {
                $this->calls[] = 'rematerialize-preflight';
            });
        $this->preflight->expects(self::never())->method('assertCanMaterialize');
        $this->stateMachine->expects(self::never())->method('transition');
        $this->cartSwitcher->expects(self::never())->method('switchTo');
        $this->proposal->expects(self::once())->method('setMaterializedQuoteId')->with(self::QUOTE_ID);

        $result = $this->materializer->materialize(self::PROPOSAL_ID);

        self::assertSame($this->quote, $result);
        self::assertSame(
            ['rematerialize-preflight', 'begin', 'build', 'save', 'verify', 'persist-quote', 'commit'],
            $this->calls,
            'The re-materialization is the first activation minus the transition.'
        );
    }

    /**
     * A failed re-materialization restores the ORIGINAL (dangling) linkage in memory — not null —
     * because the rolled-back database row still holds it; and the new quote id is invalidated from
     * the identity map so a same-request re-read cannot see a link the DB never committed.
     */
    public function testAFailedRematerializationRestoresTheOriginalLinkage(): void
    {
        $this->proposalStatus = ProposalInterface::STATUS_ENABLED;
        $this->linkedQuoteId = self::OLD_QUOTE_ID;
        $this->cartRepository->method('get')->with(self::OLD_QUOTE_ID)
            ->willThrowException(new NoSuchEntityException(__('cleaned by cron')));
        $this->proposalRepository->method('save')->willReturnArgument(0);

        $mismatch = new ProposalValidationException(__('drift'), ErrorCode::TOTAL_MISMATCH);
        $this->totalVerifier->method('verify')->willThrowException($mismatch);

        $linkArgs = [];
        $this->proposal->method('setMaterializedQuoteId')->willReturnCallback(
            function (?int $value) use (&$linkArgs): ProposalInterface {
                $linkArgs[] = $value;
                $this->linkedQuoteId = $value;
                return $this->proposal;
            }
        );

        $this->connection->expects(self::once())->method('rollBack');
        $this->connection->expects(self::never())->method('commit');
        $this->proposalRepository->expects(self::once())->method('invalidate')->with(self::QUOTE_ID);
        $this->stateMachine->expects(self::never())->method('transition');

        try {
            $this->materializer->materialize(self::PROPOSAL_ID);
            self::fail('A verification mismatch must abort the re-materialization.');
        } catch (ProposalValidationException $e) {
            self::assertSame($mismatch, $e);
        }

        self::assertSame(
            [self::QUOTE_ID, self::OLD_QUOTE_ID],
            $linkArgs,
            'The linkage is restored to its pre-attempt value, matching the rolled-back row.'
        );
    }

    /**
     * Teach the collaborator stubs to record the order in which they are called.
     */
    private function recordOrder(): void
    {
        $this->preflight->method('assertCanMaterialize')
            ->willReturnCallback(function (): void {
                $this->calls[] = 'preflight';
            });
        $this->connection->method('beginTransaction')
            ->willReturnCallback(function (): void {
                $this->calls[] = 'begin';
            });
        $this->quoteBuilder->method('buildFor')
            ->willReturnCallback(function (): Quote {
                $this->calls[] = 'build';
                return $this->quote;
            });
        $this->proposalRepository->method('save')
            ->willReturnCallback(function (ProposalInterface $p): ProposalInterface {
                $this->calls[] = 'save';
                return $p;
            });
        $this->totalVerifier->method('verify')
            ->willReturnCallback(function (): void {
                $this->calls[] = 'verify';
            });
        $this->cartRepository->method('save')
            ->willReturnCallback(function (): void {
                $this->calls[] = 'persist-quote';
            });
        $this->stateMachine->method('transition')
            ->willReturnCallback(
                function (ProposalInterface $p, string $target, TransitionContext $context): ProposalInterface {
                    $this->calls[] = 'transition:' . (int)$p->getEntityId() . ':' . $target;
                    $this->calls[] = 'transition';
                    $this->transitionTarget = $target;
                    $this->transitions[] = [(int)$p->getEntityId(), $target, $context];
                    return $this->proposal;
                }
            );
        $this->connection->method('commit')
            ->willReturnCallback(function (): void {
                $this->calls[] = 'commit';
            });
    }

    /**
     * Re-enable (revision 2): an accepted proposal's switch-back now ENDS in the real
     * accepted -> enabled transition, inside one transaction with the cart move — no rebuild, no
     * verification, but no longer status-silent either.
     */
    public function testReEnableOfAnAcceptedProposalSwitchesAndTransitions(): void
    {
        $this->proposalStatus = ProposalInterface::STATUS_ACCEPTED;
        $this->linkedQuoteId = self::OLD_QUOTE_ID;
        $kept = $this->createMock(Quote::class);
        $kept->method('getId')->willReturn(self::OLD_QUOTE_ID);
        $this->cartRepository->method('get')->with(self::OLD_QUOTE_ID)->willReturn($kept);

        $switched = [];
        $this->cartSwitcher->method('switchTo')->willReturnCallback(
            function (Quote $quote, int $customerId) use (&$switched): void {
                $switched[] = [(int)$quote->getId(), $customerId];
                $this->calls[] = 'switch';
            }
        );
        $this->quoteBuilder->expects(self::never())->method('buildFor');
        $this->totalVerifier->expects(self::never())->method('verify');

        $this->materializer->materialize(self::PROPOSAL_ID);

        self::assertSame([[self::OLD_QUOTE_ID, self::CUSTOMER_ID]], $switched);
        self::assertContains('begin', $this->calls);
        self::assertContains('commit', $this->calls);
        self::assertLessThan(
            array_search('transition', $this->calls, true),
            array_search('switch', $this->calls, true),
            'The cart switch happens before the transition, both inside the transaction.'
        );
        self::assertSame(ProposalInterface::STATUS_ENABLED, $this->transitionTarget);
    }

    /**
     * The single-enabled invariant (revision 2): any enable demotes the customer's other enabled
     * proposal FIRST, inside the same transaction, with the auto-demotion facts on the context —
     * and the demotion target is found through the LOCKING read.
     */
    public function testEnableDemotesTheOtherEnabledProposalFirst(): void
    {
        $other = $this->createMock(ProposalInterface::class);
        $other->method('getEntityId')->willReturn(77);
        $other->method('getStatus')->willReturn(ProposalInterface::STATUS_ENABLED);
        $this->otherProposals[77] = $other;
        $this->enabledIdForUpdate = 77;

        $this->materializer->materialize(self::PROPOSAL_ID);

        self::assertCount(2, $this->transitions, 'Demotion plus enablement: exactly two transitions.');

        [$demotedId, $demotedTarget, $demotedContext] = $this->transitions[0];
        self::assertSame(77, $demotedId);
        self::assertSame(ProposalInterface::STATUS_ACCEPTED, $demotedTarget);
        self::assertTrue($demotedContext->isAutoDemoted());
        self::assertSame(self::PROPOSAL_ID, $demotedContext->getSupersededByProposalId());

        [$enabledId, $enabledTarget] = $this->transitions[1];
        self::assertSame(self::PROPOSAL_ID, $enabledId);
        self::assertSame(ProposalInterface::STATUS_ENABLED, $enabledTarget);

        self::assertLessThan(
            array_search('transition:77:accepted', $this->calls, true),
            array_search('begin', $this->calls, true),
            'The demotion happens inside the transaction, never before it opens.'
        );
    }
}
