<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Validator;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Type;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\DataObject;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposalApi\Api\Data\ProposalItemRequestInterface;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * Guards a batch of item requests before any of them reaches the aggregate.
 *
 * The products are loaded ONCE, for the unique SKUs of the whole batch, with a single `sku IN (...)`
 * query. Validating fifty items must cost one product query, not fifty (the no-N+1 standard) — and a
 * per-item `ProductRepository::get()` is exactly the loop that would make bulk item entry quietly
 * quadratic.
 *
 * Per item, rules are evaluated in a fixed, documented order and the first violation across the batch
 * throws:
 *
 *   1. the SKU exists                 -> sku_not_found
 *   2. the product is a simple one    -> product_type_not_supported
 *   3. qty > 0                        -> qty_not_positive
 *   4. negotiated price >= 0          -> price_negative
 *
 * The two boundaries are deliberate and opposite. Qty 0 is REJECTED: an item nobody is buying is not
 * an item, and "remove it" is a different operation with a different route. Price 0 is ACCEPTED: a
 * 100% negotiated discount is a legal outcome of a negotiation, and a validator that refused it would
 * be inventing a business rule nobody asked for. Only *negative* is nonsense.
 *
 * Numbers are read from the raw data bag, not through the typed getters, so a malformed value ("abc"
 * arriving as a qty) is told apart from a genuine 0 and rejected with the right code — never as a
 * PHP TypeError that a client would receive as a 500.
 */
class ItemRequestValidator
{
    /**
     * @param ProductRepositoryInterface $productRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     */
    public function __construct(
        private ProductRepositoryInterface $productRepository,
        private SearchCriteriaBuilder $searchCriteriaBuilder
    ) {
    }

    /**
     * Validate a batch of item requests, throwing on the first violation.
     *
     * @param ProposalItemRequestInterface[] $items
     * @throws ProposalValidationException
     */
    public function validate(array $items): void
    {
        if ($items === []) {
            return;
        }

        $products = $this->loadProductsBySku($items);

        foreach ($items as $item) {
            $this->validateItem($item, $products);
        }
    }

    /**
     * Validate one item against the already-loaded products.
     *
     * @param array<string, ProductInterface> $products
     * @throws ProposalValidationException
     */
    private function validateItem(ProposalItemRequestInterface $item, array $products): void
    {
        $sku = $item->getSku();
        $product = $products[$sku] ?? null;
        if ($product === null) {
            throw new ProposalValidationException(
                __('No product with SKU "%1" exists.', $sku),
                ErrorCode::SKU_NOT_FOUND
            );
        }

        if ($product->getTypeId() !== Type::TYPE_SIMPLE) {
            throw new ProposalValidationException(
                __(
                    'Product "%1" is a "%2" product; only simple products can be proposed.',
                    $sku,
                    $product->getTypeId()
                ),
                ErrorCode::PRODUCT_TYPE_NOT_SUPPORTED
            );
        }

        $this->assertQtyIsPositive($item, $sku);
        $this->assertPriceIsNotNegative($item, $sku);
    }

    /**
     * Refuse a quantity that is not a positive number. Zero is not a quantity.
     *
     * @throws ProposalValidationException
     */
    private function assertQtyIsPositive(ProposalItemRequestInterface $item, string $sku): void
    {
        $qty = $this->rawValue($item, ProposalItemRequestInterface::QTY);
        if (is_numeric($qty) && (float)$qty > 0.0) {
            return;
        }

        throw new ProposalValidationException(
            __('The quantity for SKU "%1" must be a number greater than zero.', $sku),
            ErrorCode::QTY_NOT_POSITIVE
        );
    }

    /**
     * Refuse a negotiated price that is not a number, or that is negative. Zero is legal.
     *
     * @throws ProposalValidationException
     */
    private function assertPriceIsNotNegative(ProposalItemRequestInterface $item, string $sku): void
    {
        $price = $this->rawValue($item, ProposalItemRequestInterface::NEGOTIATED_PRICE);
        if (is_numeric($price) && (float)$price >= 0.0) {
            return;
        }

        throw new ProposalValidationException(
            __('The negotiated price for SKU "%1" must be a number of zero or more.', $sku),
            ErrorCode::PRICE_NEGATIVE
        );
    }

    /**
     * Load every product the batch mentions, in one query, keyed by SKU.
     *
     * @param ProposalItemRequestInterface[] $items
     * @return array<string, ProductInterface>
     */
    private function loadProductsBySku(array $items): array
    {
        $skus = [];
        foreach ($items as $item) {
            $sku = $item->getSku();
            $skus[$sku] = $sku;
        }

        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilter(ProposalItemRequestInterface::SKU, array_values($skus), 'in')
            ->create();

        $products = [];
        foreach ($this->productRepository->getList($searchCriteria)->getItems() as $product) {
            $products[(string)$product->getSku()] = $product;
        }

        return $products;
    }

    /**
     * Read a field as the request carries it, before any typed getter coerces it.
     *
     * The interface's getQty(): float cannot distinguish a genuine 0 from a "0" that used to be "abc",
     * and a validator that cannot tell those apart reports the wrong reason. Every request object in
     * this module is a DataObject; a foreign implementation of the contract is honored through its
     * typed getter, which its own return type already guarantees is a number.
     */
    private function rawValue(ProposalItemRequestInterface $item, string $field): mixed
    {
        if ($item instanceof DataObject) {
            return $item->getData($field);
        }

        return $field === ProposalItemRequestInterface::QTY ? $item->getQty() : $item->getNegotiatedPrice();
    }
}
