<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Materializer;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\ResourceModel\Quote\Collection as QuoteCollection;
use Magento\Quote\Model\ResourceModel\Quote\CollectionFactory as QuoteCollectionFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Materializer\CartSwitcher;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The one home of "which cart is active": the deactivate-kept move and the re-activation switch.
 *
 * The properties story 004 rests on are all here: a switch keeps the previous cart (deactivated, never
 * deleted), an already-active quote is a pure no-op (no churn, no save), and a customer with no active
 * cart is an edge, not an error.
 */
class CartSwitcherTest extends TestCase
{
    private const CUSTOMER_ID = 5;

    /**
     * @var CartRepositoryInterface&MockObject
     */
    private CartRepositoryInterface $cartRepository;

    /**
     * @var CartManagementInterface&MockObject
     */
    private CartManagementInterface $cartManagement;

    /**
     * @var QuoteCollection&MockObject
     */
    private QuoteCollection $quoteCollection;

    /**
     * @var ProposalRepositoryInterface&MockObject
     */
    private ProposalRepositoryInterface $proposalRepository;

    private CartSwitcher $switcher;

    protected function setUp(): void
    {
        $this->cartRepository = $this->createMock(CartRepositoryInterface::class);
        $this->cartManagement = $this->createMock(CartManagementInterface::class);
        $this->proposalRepository = $this->createMock(ProposalRepositoryInterface::class);

        $this->quoteCollection = $this->createMock(QuoteCollection::class);
        $this->quoteCollection->method('addFieldToFilter')->willReturnSelf();
        $this->quoteCollection->method('setOrder')->willReturnSelf();
        $this->quoteCollection->method('setPageSize')->willReturnSelf();

        $collectionFactory = $this->createMock(QuoteCollectionFactory::class);
        $collectionFactory->method('create')->willReturn($this->quoteCollection);

        $this->switcher = new CartSwitcher(
            $this->cartRepository,
            $this->cartManagement,
            $collectionFactory,
            $this->proposalRepository
        );
    }

    /**
     * The switch: the current active cart is deactivated FIRST (kept, saved — never deleted), and only
     * then is the materialized quote set active and saved. Exactly one active cart at every step.
     */
    public function testSwitchDeactivatesTheCurrentCartThenActivatesTheGivenOne(): void
    {
        $current = $this->createMock(CartInterface::class);
        $this->cartRepository->method('getActiveForCustomer')
            ->with(self::CUSTOMER_ID)
            ->willReturn($current);

        $quote = $this->createMock(CartInterface::class);
        $quote->method('getIsActive')->willReturn(false);

        $calls = [];
        $current->method('setIsActive')->willReturnCallback(
            function (bool $active) use (&$calls, $current): CartInterface {
                $calls[] = 'deactivate:' . var_export($active, true);
                return $current;
            }
        );
        $quote->method('setIsActive')->willReturnCallback(
            function (bool $active) use (&$calls, $quote): CartInterface {
                $calls[] = 'activate:' . var_export($active, true);
                return $quote;
            }
        );
        $saved = [];
        $this->cartRepository->method('save')->willReturnCallback(
            function (CartInterface $cart) use (&$saved): CartInterface {
                $saved[] = $cart;
                return $cart;
            }
        );
        $this->cartRepository->expects(self::never())->method('delete');

        $this->switcher->switchTo($quote, self::CUSTOMER_ID);

        self::assertSame(['deactivate:false', 'activate:true'], $calls);
        self::assertSame([$current, $quote], $saved, 'Both carts are saved; neither is deleted.');
    }

    /**
     * An already-active quote IS the active cart: pure no-op — nothing loaded, nothing saved, no
     * deactivation churn (story 004 edge "re-enable when already active").
     */
    public function testSwitchIsANoOpWhenTheQuoteIsAlreadyActive(): void
    {
        $quote = $this->createMock(CartInterface::class);
        $quote->method('getIsActive')->willReturn(true);

        $this->cartRepository->expects(self::never())->method('getActiveForCustomer');
        $this->cartRepository->expects(self::never())->method('save');
        $quote->expects(self::never())->method('setIsActive');

        $this->switcher->switchTo($quote, self::CUSTOMER_ID);
    }

    /**
     * No current active cart is an edge, not an error: the switch still activates the given quote.
     */
    public function testSwitchWithNoCurrentActiveCartStillActivates(): void
    {
        $this->cartRepository->method('getActiveForCustomer')
            ->willThrowException(new NoSuchEntityException(__('no active cart')));

        $quote = $this->createMock(CartInterface::class);
        $quote->method('getIsActive')->willReturn(false);
        $quote->expects(self::once())->method('setIsActive')->with(true)->willReturn($quote);
        $this->cartRepository->expects(self::once())->method('save')->with($quote)->willReturn($quote);

        $this->switcher->switchTo($quote, self::CUSTOMER_ID);
    }

    /**
     * deactivateCurrent on its own (the first-activation caller): the active cart is kept and saved
     * inactive; a missing one means there is simply nothing to do.
     */
    public function testDeactivateCurrentKeepsTheCartAndToleratesItsAbsence(): void
    {
        $current = $this->createMock(CartInterface::class);
        $this->cartRepository->method('getActiveForCustomer')->willReturn($current);
        $current->expects(self::once())->method('setIsActive')->with(false)->willReturn($current);
        $this->cartRepository->expects(self::once())->method('save')->with($current)->willReturn($current);
        $this->cartRepository->expects(self::never())->method('delete');

        $this->switcher->deactivateCurrent(self::CUSTOMER_ID);

        // And the absence case, on a fresh pair.
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->method('getActiveForCustomer')
            ->willThrowException(new NoSuchEntityException(__('no active cart')));
        $repository->expects(self::never())->method('save');

        $absent = new CartSwitcher(
            $repository,
            $this->createMock(CartManagementInterface::class),
            $this->createStub(QuoteCollectionFactory::class),
            $this->createMock(ProposalRepositoryInterface::class)
        );
        $absent->deactivateCurrent(self::CUSTOMER_ID);
    }

    /**
     * The resume rule (FR-17): "ordinary" is decided by the linkage lookup, never a status heuristic.
     * The newest kept cart that is NO proposal's materialized cart wins; a materialized candidate is
     * skipped even though it is newer.
     */
    public function testResumeSkipsMaterializedCartsAndActivatesTheNewestOrdinaryOne(): void
    {
        $this->quoteCollection->method('getAllIds')->willReturn([31, 22]);
        $this->proposalRepository->method('getByQuoteId')->willReturnMap([
            [31, $this->createMock(ProposalInterface::class)], // newest, but materialized: skipped
            [22, null],                                        // ordinary: wins
        ]);

        $ordinary = $this->createMock(CartInterface::class);
        $this->cartRepository->expects(self::once())->method('get')->with(22)->willReturn($ordinary);
        $ordinary->expects(self::once())->method('setIsActive')->with(true)->willReturn($ordinary);
        $this->cartRepository->expects(self::once())->method('save')->with($ordinary)->willReturn($ordinary);
        $this->cartManagement->expects(self::never())->method('createEmptyCartForCustomer');

        self::assertSame($ordinary, $this->switcher->resumeOrdinaryCart(self::CUSTOMER_ID));
    }

    /**
     * A candidate the collection still lists may already be gone — CleanExpiredQuotes deletes quotes
     * on a schedule (ADR-013). A vanished candidate falls through to the next one, never errors.
     */
    public function testResumeFallsThroughWhenACandidateVanishedBetweenLookupAndActivation(): void
    {
        $this->quoteCollection->method('getAllIds')->willReturn([31, 22]);
        $this->proposalRepository->method('getByQuoteId')->willReturn(null);

        $survivor = $this->createMock(CartInterface::class);
        $survivor->method('setIsActive')->willReturn($survivor);
        $this->cartRepository->method('get')->willReturnCallback(
            static function (int $id) use ($survivor): CartInterface {
                if ($id === 31) {
                    throw new NoSuchEntityException(__('gone'));
                }

                return $survivor;
            }
        );
        $this->cartRepository->expects(self::once())->method('save')->with($survivor)->willReturn($survivor);

        self::assertSame($survivor, $this->switcher->resumeOrdinaryCart(self::CUSTOMER_ID));
    }

    /**
     * No ordinary kept cart survives: resuming normal shopping must still succeed, on a fresh empty
     * cart — first purchase, or the cleanup ate everything.
     */
    public function testResumeCreatesAFreshEmptyCartWhenNothingSurvives(): void
    {
        $this->quoteCollection->method('getAllIds')->willReturn([31]);
        $this->proposalRepository->method('getByQuoteId')
            ->willReturn($this->createMock(ProposalInterface::class)); // the only candidate is materialized

        $fresh = $this->createMock(CartInterface::class);
        $this->cartManagement->expects(self::once())
            ->method('createEmptyCartForCustomer')
            ->with(self::CUSTOMER_ID)
            ->willReturn(77);
        $this->cartRepository->expects(self::once())->method('get')->with(77)->willReturn($fresh);

        self::assertSame($fresh, $this->switcher->resumeOrdinaryCart(self::CUSTOMER_ID));
    }
}
