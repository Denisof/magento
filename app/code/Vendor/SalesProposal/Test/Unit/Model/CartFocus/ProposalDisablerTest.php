<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\CartFocus;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Actor\ActorResolver;
use Vendor\SalesProposal\Model\CartFocus\ProposalDisabler;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Model\Materializer\CartSwitcher;
use Vendor\SalesProposal\Model\Proposal\StateMachine;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposal\Model\ProposalRepository;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\ProposalStateConflictException;

/**
 * The disable coordinator owns ORDER and TRANSACTION: transition -> park -> restore inside one
 * boundary, a rollback on any throw, and the never-cartless promise that boundary exists for.
 */
class ProposalDisablerTest extends TestCase
{
    private const PROPOSAL_ID = 42;
    private const CUSTOMER_ID = 5;
    private const KEPT_QUOTE_ID = 700;

    /**
     * @var StateMachine&MockObject
     */
    private StateMachine $stateMachine;

    /**
     * @var CartSwitcher&MockObject
     */
    private CartSwitcher $cartSwitcher;

    /**
     * @var CartRepositoryInterface&MockObject
     */
    private CartRepositoryInterface $cartRepository;

    /**
     * @var AdapterInterface&MockObject
     */
    private AdapterInterface $connection;

    /**
     * @var ProposalRepository&MockObject
     */
    private ProposalRepository $proposalRepository;

    /**
     * @var ProposalInterface&MockObject
     */
    private ProposalInterface $proposal;

    /**
     * The call sequence, appended to by the collaborator stubs, for the ordering assertions.
     *
     * @var string[]
     */
    private array $calls = [];

    /**
     * When set, the resume stub throws it — the injected failure of the rollback test.
     */
    private ?\Throwable $resumeFailure = null;

    private ProposalDisabler $disabler;

    protected function setUp(): void
    {
        $this->stateMachine = $this->createMock(StateMachine::class);
        $this->cartSwitcher = $this->createMock(CartSwitcher::class);
        $this->cartRepository = $this->createMock(CartRepositoryInterface::class);
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->proposalRepository = $this->createMock(ProposalRepository::class);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($this->connection);

        $actorResolver = $this->createMock(ActorResolver::class);
        $actorResolver->method('resolve')->willReturn(TransitionContext::customer(self::CUSTOMER_ID));

        $this->proposal = $this->createMock(ProposalInterface::class);
        $this->proposal->method('getEntityId')->willReturn(self::PROPOSAL_ID);
        $this->proposal->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $this->proposal->method('getMaterializedQuoteId')->willReturn(self::KEPT_QUOTE_ID);

        $this->connection->method('beginTransaction')->willReturnCallback(function (): void {
            $this->calls[] = 'begin';
        });
        $this->connection->method('commit')->willReturnCallback(function (): void {
            $this->calls[] = 'commit';
        });
        $this->connection->method('rollBack')->willReturnCallback(function (): void {
            $this->calls[] = 'rollback';
        });
        $this->stateMachine->method('transition')->willReturnCallback(
            function (ProposalInterface $p, string $target, TransitionContext $context): ProposalInterface {
                $this->calls[] = 'transition:' . $target . ':auto=' . var_export($context->isAutoDemoted(), true);
                return $p;
            }
        );
        $this->cartSwitcher->method('resumeOrdinaryCart')->willReturnCallback(
            function (int $customerId): Quote {
                if ($this->resumeFailure !== null) {
                    throw $this->resumeFailure;
                }
                $this->calls[] = 'resume:' . $customerId;
                return $this->createMock(Quote::class);
            }
        );

        $this->disabler = new ProposalDisabler(
            $this->stateMachine,
            $this->cartSwitcher,
            $this->cartRepository,
            $resourceConnection,
            $actorResolver,
            $this->proposalRepository,
            $this->createMock(LoggerInterface::class)
        );
    }

    /**
     * The happy path: transition (explicit, never auto-demoted) -> park the kept cart (deactivated,
     * saved, NEVER deleted) -> restore an ordinary cart, all inside one committed transaction.
     */
    public function testDisableTransitionsParksAndRestoresInsideOneTransaction(): void
    {
        $kept = $this->createMock(Quote::class);
        $kept->method('getIsActive')->willReturn(true);
        $this->cartRepository->method('get')->with(self::KEPT_QUOTE_ID)->willReturn($kept);
        $kept->expects(self::once())->method('setIsActive')->with(false)->willReturnSelf();
        $this->cartRepository->expects(self::once())->method('save')->with($kept)->willReturnCallback(
            function (Quote $quote): Quote {
                $this->calls[] = 'park';
                return $quote;
            }
        );
        $this->cartRepository->expects(self::never())->method('delete');

        $result = $this->disabler->disable($this->proposal);

        self::assertSame($this->proposal, $result);
        self::assertSame(
            ['begin', 'transition:accepted:auto=false', 'park', 'resume:' . self::CUSTOMER_ID, 'commit'],
            $this->calls
        );
    }

    /**
     * A vanished kept cart (CleanExpiredQuotes — ADR-013) is not an error on disable: nothing to
     * park, and the restore still runs.
     */
    public function testDisableToleratesAVanishedKeptCart(): void
    {
        $this->cartRepository->method('get')->willThrowException(new NoSuchEntityException(__('gone')));
        $this->cartRepository->expects(self::never())->method('save');

        $this->disabler->disable($this->proposal);

        self::assertSame(
            ['begin', 'transition:accepted:auto=false', 'resume:' . self::CUSTOMER_ID, 'commit'],
            $this->calls
        );
    }

    /**
     * Never cartless: any failure rolls the whole boundary back — the demotion included — and the
     * identity map is purged so memory cannot report a disable that did not happen (ADR-005). The
     * unexpected cause is wrapped as a coded conflict, chained.
     */
    public function testAFailedRestoreRollsEverythingBackAndPurgesTheIdentityMap(): void
    {
        $kept = $this->createMock(Quote::class);
        $kept->method('getIsActive')->willReturn(true);
        $kept->method('setIsActive')->willReturnSelf();
        $this->cartRepository->method('get')->willReturn($kept);
        $this->cartRepository->method('save')->willReturnArgument(0);

        $boom = new \RuntimeException('deadlock');
        $this->resumeFailure = $boom;
        $this->connection->expects(self::once())->method('rollBack');
        $this->connection->expects(self::never())->method('commit');
        $this->proposalRepository->expects(self::once())->method('invalidate')->with(self::KEPT_QUOTE_ID);

        try {
            $this->disabler->disable($this->proposal);
            self::fail('A failed restore must surface as a domain exception.');
        } catch (ProposalStateConflictException $e) {
            self::assertSame(ErrorCode::DISABLE_FAILED, $e->getErrorCode());
            self::assertSame($boom, $e->getPrevious(), 'The cause must be chained, never swallowed.');
        }
    }
}
