<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Materializer;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * Builds the native quote that carries a proposal's negotiated prices (story 001).
 *
 * The order is load-bearing. CartManagementInterface::createEmptyCartForCustomer() REUSES the
 * customer's existing active cart (QuoteManagement::createCustomerCart calls getActiveForCustomer
 * first), which is exactly the wrong default for us: the customer's shopping cart must be kept, not
 * overwritten. So the current active cart is DEACTIVATED first (is_active = 0, the same move core makes
 * in assignCustomer), and only then is a genuinely fresh active quote created for the negotiated lines.
 *
 * This is the only place in production that calls setCustomPrice() — the seam the item-repository lock
 * guard (bolt 010) exists to defend. Prices reach the item in DISPLAY currency, converted from the
 * base-currency negotiated price through PriceCurrency::convert() (rate 1.0 when display == base), while
 * the base integrity is re-asserted after the full collect, in base currency, by the TotalVerifier.
 *
 * A fully-virtual quote is out of scope (design gate): it has no shipping assignment for base_subtotal
 * and the fee segment to land on, and would need a billing-address verification branch this bolt does
 * not build. It is refused clearly rather than materialized into an unverifiable cart.
 */
class QuoteBuilder
{
    /**
     * @param CartManagementInterface $cartManagement
     * @param CartRepositoryInterface $cartRepository
     * @param ProductRepositoryInterface $productRepository
     * @param PriceCurrencyInterface $priceCurrency
     * @param StoreManagerInterface $storeManager
     * @param CartSwitcher $cartSwitcher
     */
    public function __construct(
        private CartManagementInterface $cartManagement,
        private CartRepositoryInterface $cartRepository,
        private ProductRepositoryInterface $productRepository,
        private PriceCurrencyInterface $priceCurrency,
        private StoreManagerInterface $storeManager,
        private CartSwitcher $cartSwitcher
    ) {
    }

    /**
     * Deactivate the current cart, create a fresh one, and add the negotiated lines to it.
     *
     * @param ProposalInterface $proposal
     * @return Quote The saved, still-unlinked materialized quote.
     * @throws ProposalValidationException When a line cannot be added or the quote is fully virtual.
     * @throws NoSuchEntityException When the store or a product cannot be loaded.
     */
    public function buildFor(ProposalInterface $proposal): Quote
    {
        $customerId = $proposal->getCustomerId();
        $store = $this->storeManager->getStore($proposal->getStoreId());

        $this->cartSwitcher->deactivateCurrent($customerId);
        $quote = $this->createFreshCart($customerId, $store);

        $this->addNegotiatedItems($quote, $proposal, $store);
        $this->assertNotFullyVirtual($quote, $proposal);

        $this->cartRepository->save($quote);

        return $quote;
    }

    /**
     * Create a genuinely fresh active quote for the customer, scoped to the proposal's store.
     *
     * With the previous cart already deactivated, createCustomerCart's getActiveForCustomer throws and
     * core builds a new active quote rather than reusing the old one.
     */
    private function createFreshCart(int $customerId, StoreInterface $store): Quote
    {
        $cartId = (int)$this->cartManagement->createEmptyCartForCustomer($customerId);
        $quote = $this->cartRepository->get($cartId);

        // The contract returns CartInterface; the concrete quote is what carries addProduct() and the
        // custom-price machinery. Core's default preference is Quote, so this holds — the guard turns a
        // mis-wired preference into a clear failure instead of a fatal on the next line.
        if (!$quote instanceof Quote) {
            throw new ProposalValidationException(
                __('The materialized cart could not be prepared.'),
                ErrorCode::MATERIALIZATION_FAILED
            );
        }

        $quote->setStoreId((int)$store->getId());

        return $quote;
    }

    /**
     * Add each proposal item, in the aggregate's deterministic sort order, at its converted custom price.
     *
     * The repository already returns items ordered by sort_order then item_id (story 001 AC5); quote
     * item order follows insertion, so iterating in that order preserves it. addProduct returns the Item
     * on success or a string/Phrase error on failure, so the return is type-checked.
     *
     * @throws ProposalValidationException
     * @throws NoSuchEntityException
     */
    private function addNegotiatedItems(Quote $quote, ProposalInterface $proposal, StoreInterface $store): void
    {
        foreach ($proposal->getItems() as $item) {
            $product = $this->productRepository->get($item->getSku(), false, (int)$store->getId(), true);
            $quoteItem = $quote->addProduct($product, $item->getQty());

            if (!$quoteItem instanceof Item) {
                throw new ProposalValidationException(
                    __(
                        'Product "%1" could not be added to the materialized cart: %2',
                        $item->getSku(),
                        is_string($quoteItem) ? $quoteItem : (string)$quoteItem
                    ),
                    ErrorCode::SKU_NOT_SALABLE
                );
            }

            $price = $this->priceCurrency->convert($item->getNegotiatedPrice(), $store);
            $quoteItem->setCustomPrice($price);
            $quoteItem->setOriginalCustomPrice($price);
            // Without super mode core re-prices the line from the catalog and the negotiation is lost.
            $quoteItem->getProduct()->setIsSuperMode(true);
        }
    }

    /**
     * Refuse a fully-virtual quote: its money has no shipping assignment to land on for verification.
     *
     * @throws ProposalValidationException
     */
    private function assertNotFullyVirtual(Quote $quote, ProposalInterface $proposal): void
    {
        if (!$quote->isVirtual()) {
            return;
        }

        throw new ProposalValidationException(
            __(
                'Sales proposal "%1" contains only virtual products, which materialization does not yet '
                . 'support.',
                (int)$proposal->getEntityId()
            ),
            ErrorCode::QUOTE_FULLY_VIRTUAL
        );
    }
}
