<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Materializer;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;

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
     * @param CartRepositoryInterface $cartRepository
     */
    public function __construct(
        private CartRepositoryInterface $cartRepository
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
}
