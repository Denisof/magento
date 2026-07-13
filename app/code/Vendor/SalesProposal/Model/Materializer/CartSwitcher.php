<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Materializer;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\ResourceModel\Quote\CollectionFactory as QuoteCollectionFactory;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The one home of "which cart is the customer's active cart" (story 004).
 *
 * Two callers, one implementation: the first activation deactivates the current cart before a fresh
 * quote is built (QuoteBuilder delegates here), and the re-enable switches an existing materialized
 * cart back to active. Keeping the move in one class means "deactivate keeps the cart, never deletes
 * it" is a fact with a single address, not a convention with two.
 *
 * Everything goes through CartRepositoryInterface — the same setIsActive + save primitive core itself
 * uses in QuoteManagement::assignCustomer — and never direct SQL. The repository's save re-collects
 * totals (SaveHandler.php:146); on a linked, locked cart that reproduces the verified numbers, because
 * the fee collector sees the linkage and the salesrule exclusion holds, and the re-enable integration
 * test asserts the money is byte-identical rather than trusting this comment.
 *
 * Atomicity deliberately does NOT live here: the materializer owns the transaction boundary for every
 * path, so this class stays a pair of small moves that compose inside it.
 */
class CartSwitcher
{
    /**
     * How many kept carts the resume path will consider. A customer's inactive quotes are few and the
     * newest ordinary one is almost always first; the bound keeps a pathological history from turning
     * a disable into a table scan.
     */
    private const RESUME_CANDIDATE_LIMIT = 10;

    /**
     * @param CartRepositoryInterface $cartRepository
     * @param CartManagementInterface $cartManagement
     * @param QuoteCollectionFactory $quoteCollectionFactory
     * @param ProposalRepositoryInterface $proposalRepository
     */
    public function __construct(
        private CartRepositoryInterface $cartRepository,
        private CartManagementInterface $cartManagement,
        private QuoteCollectionFactory $quoteCollectionFactory,
        private ProposalRepositoryInterface $proposalRepository
    ) {
    }

    /**
     * Make the given quote the customer's single active cart, keeping whatever was active before.
     *
     * A quote that is already active IS the active cart, so the call is a pure no-op — no deactivation
     * churn, no save, no totals collect (story 004's "re-enable when already active" edge).
     *
     * @param CartInterface $quote The materialized quote to re-activate.
     * @param int $customerId Whose active cart is being switched.
     */
    public function switchTo(CartInterface $quote, int $customerId): void
    {
        if ($quote->getIsActive()) {
            return;
        }

        $this->deactivateCurrent($customerId);

        $quote->setIsActive(true);
        $this->cartRepository->save($quote);
    }

    /**
     * Keep the customer's current active cart by switching it inactive; do nothing when there is none.
     *
     * A missing active cart is an edge, not an error: getActiveForCustomer throws NoSuchEntityException,
     * which simply means there is nothing to deactivate.
     */
    public function deactivateCurrent(int $customerId): void
    {
        try {
            $activeCart = $this->cartRepository->getActiveForCustomer($customerId);
        } catch (NoSuchEntityException) {
            return;
        }

        $activeCart->setIsActive(false);
        $this->cartRepository->save($activeCart);
    }

    /**
     * Give the customer back an ordinary shopping cart: the inverse of switchTo (FR-17).
     *
     * "Ordinary" is decided by the linkage lookup, never a status heuristic: a kept cart is a resume
     * candidate iff getByQuoteId() answers null — it is NO proposal's materialized cart. The newest
     * such cart wins; the identity map caches the (mostly negative) linkage answers, so the bounded
     * candidate walk costs one collection query plus cached lookups (ADR-005).
     *
     * Each surviving candidate is reloaded through the repository before activation — the collection
     * row may be stale and CleanExpiredQuotes deletes old quotes on a schedule (ADR-013's "never
     * assume the cart is there"), so a vanished candidate simply falls through to the next. When
     * nothing survives, a fresh empty cart is created: resuming normal shopping must always succeed.
     * Activation goes through the repository save, which re-collects totals — never raw SQL.
     */
    public function resumeOrdinaryCart(int $customerId): CartInterface
    {
        foreach ($this->ordinaryCandidateIds($customerId) as $quoteId) {
            try {
                $quote = $this->cartRepository->get($quoteId);
            } catch (NoSuchEntityException) {
                continue;
            }

            $quote->setIsActive(true);
            $this->cartRepository->save($quote);

            return $quote;
        }

        return $this->cartRepository->get(
            (int)$this->cartManagement->createEmptyCartForCustomer($customerId)
        );
    }

    /**
     * The customer's kept, non-materialized quote ids, newest first, bounded.
     *
     * @return int[]
     */
    private function ordinaryCandidateIds(int $customerId): array
    {
        $collection = $this->quoteCollectionFactory->create();
        $collection->addFieldToFilter('customer_id', $customerId)
            ->addFieldToFilter('is_active', 0)
            ->setOrder('updated_at', 'DESC')
            ->setPageSize(self::RESUME_CANDIDATE_LIMIT);

        $ordinary = [];
        foreach ($collection->getAllIds() as $quoteId) {
            if ($this->proposalRepository->getByQuoteId((int)$quoteId) === null) {
                $ordinary[] = (int)$quoteId;
            }
        }

        return $ordinary;
    }
}
