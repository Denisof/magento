<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Materializer;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\IsProductSalableForRequestedQtyInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Model\Event\ProposalModificationBlockedPayload;
use Vendor\SalesProposal\Model\Expiry\ExpiryChecker;
use Vendor\SalesProposal\Model\Actor\ActorResolver;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * The single home of the "may this proposal be materialized?" decision (story 002).
 *
 * Five gates, all before any quote is built and before any transaction opens, so a refusal leaves zero
 * trace — no cart, no linkage, no status change. This is the "one service decides, callers delegate in
 * three lines" rule (.claude/CLAUDE.md) applied to activation eligibility: REST (bolt 009) and Hyva
 * (bolt 013) both reach materialization through this one gate, never their own copies.
 *
 * Every refusal is audited. By approved design-gate decision all five refusals — not only the stock
 * one story 002 named — dispatch salesproposal_modification_blocked (quoteId null, operation 'enable'),
 * so FR-15's "every blocked attempt" is honoured uniformly and a compliance reader finds a
 * currency-drift refusal in the same place as an out-of-stock one. The actor is resolved here, never
 * passed in (ADR-010).
 *
 * The gates run cheapest-first: the four in-memory checks (status, expiry, currency, tax config) refuse
 * before the MSI salability queries are issued at all.
 */
class ActivationPreflight
{
    /**
     * The operation name carried by every blocked-attempt audit line from this gate.
     */
    private const OPERATION_ENABLE = 'enable';

    /**
     * @param StoreManagerInterface $storeManager
     * @param TaxConfig $taxConfig
     * @param ExpiryChecker $expiryChecker
     * @param StockResolverInterface $stockResolver
     * @param IsProductSalableForRequestedQtyInterface $isProductSalableForRequestedQty
     * @param ActorResolver $actorResolver
     * @param ManagerInterface $eventManager
     * @param DateTime $dateTime
     */
    public function __construct(
        private StoreManagerInterface $storeManager,
        private TaxConfig $taxConfig,
        private ExpiryChecker $expiryChecker,
        private StockResolverInterface $stockResolver,
        private IsProductSalableForRequestedQtyInterface $isProductSalableForRequestedQty,
        private ActorResolver $actorResolver,
        private ManagerInterface $eventManager,
        private DateTime $dateTime
    ) {
    }

    /**
     * Refuse, loudly and without side effects, any proposal that must not be materialized.
     *
     * @param ProposalInterface $proposal
     * @throws InvalidTransitionException When the stored status is not open.
     * @throws ProposalValidationException On expiry, currency drift, a tax-inclusive store, or bad stock.
     * @throws \Magento\Framework\Exception\NoSuchEntityException When the store cannot be resolved.
     * @throws \Magento\Framework\Exception\AuthorizationException When the acting identity is unresolvable.
     */
    public function assertCanMaterialize(ProposalInterface $proposal): void
    {
        $this->assertStatusOpen($proposal);
        $this->assertNotExpired($proposal);
        $this->assertCurrencyMatches($proposal);
        $this->assertTaxExclusive($proposal);
        $this->assertEverySkuSalable($proposal);
    }

    /**
     * Refuse, loudly and without side effects, a re-materialization that must not rebuild the cart.
     *
     * The re-enable path for an ACTIVATED proposal whose materialized cart is gone (bolt 008, ADR-013).
     * Gates 3-5 only: the status gate is a first-enablement question — the status IS past acceptance here —
     * and expiry is decided only while a proposal is open (ADR-009); an accepted offer does not lapse
     * out of its own cart. What still matters is whether the cart can be rebuilt truthfully: the
     * currency snapshot, the tax-exclusive assumption and the stock are all re-checked, and every
     * refusal is audited as a blocked attempt exactly as on first activation.
     *
     * @param ProposalInterface $proposal
     * @throws ProposalValidationException On currency drift, a tax-inclusive store, or bad stock.
     * @throws \Magento\Framework\Exception\NoSuchEntityException When the store cannot be resolved.
     * @throws \Magento\Framework\Exception\AuthorizationException When the acting identity is unresolvable.
     */
    public function assertCanRematerialize(ProposalInterface $proposal): void
    {
        $this->assertCurrencyMatches($proposal);
        $this->assertTaxExclusive($proposal);
        $this->assertEverySkuSalable($proposal);
    }

    /**
     * Gate 1: only an open proposal may be materialized (ADR-008). The state machine is the backstop;
     * this is the clean early refusal, typed as the contract's InvalidTransitionException.
     *
     * @throws InvalidTransitionException
     */
    private function assertStatusOpen(ProposalInterface $proposal): void
    {
        if ($proposal->getStatus() === ProposalInterface::STATUS_OPEN) {
            return;
        }

        $this->audit($proposal);

        throw new InvalidTransitionException(
            __(
                'Sales proposal "%1" is %2, not open, and cannot be enabled.',
                (int)$proposal->getEntityId(),
                $proposal->getStatus()
            )
        );
    }

    /**
     * Gate 2: refuse a proposal whose validity has run out, even while the row still reads open (ADR-009).
     *
     * @throws ProposalValidationException
     */
    private function assertNotExpired(ProposalInterface $proposal): void
    {
        if (!$this->expiryChecker->isExpired($proposal)) {
            return;
        }

        $this->audit($proposal);

        throw new ProposalValidationException(
            __(
                'Sales proposal "%1" expired on %2 and can no longer be enabled.',
                (int)$proposal->getEntityId(),
                (string)$proposal->getExpiresAt()
            ),
            ErrorCode::PROPOSAL_EXPIRED
        );
    }

    /**
     * Gate 3: the currency snapshot taken at creation must still match the store's base currency.
     *
     * An integrity check only, never a pricing input (CP1-D): a store whose base currency changed after
     * the offer was composed would silently reinterpret every negotiated number, so the mismatch is
     * refused rather than converted.
     *
     * @throws ProposalValidationException
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    private function assertCurrencyMatches(ProposalInterface $proposal): void
    {
        $baseCurrency = (string)$this->storeOf($proposal)->getBaseCurrencyCode();
        if ($proposal->getCurrencyCode() === $baseCurrency) {
            return;
        }

        $this->audit($proposal);

        throw new ProposalValidationException(
            __(
                'Sales proposal "%1" was negotiated in %2 but store "%3" now settles in %4.',
                (int)$proposal->getEntityId(),
                $proposal->getCurrencyCode(),
                (int)$proposal->getStoreId(),
                $baseCurrency
            ),
            ErrorCode::CURRENCY_MISMATCH
        );
    }

    /**
     * Gate 4: the store must be tax-EXCLUSIVE (ADR-012, the assumption made a gate).
     *
     * A negotiated price on this module is ex-tax by definition. In a tax-inclusive store Magento
     * extracts tax from the entered price, so base_subtotal diverges from the sum of the negotiated
     * prices and the post-flight verification would abort every single activation for a reason that has
     * nothing to do with the offer. Refusing here, with a message that states why, turns a silent
     * always-fail into an explicit, actionable configuration error.
     *
     * @throws ProposalValidationException
     */
    private function assertTaxExclusive(ProposalInterface $proposal): void
    {
        if (!$this->taxConfig->priceIncludesTax($proposal->getStoreId())) {
            return;
        }

        $this->audit($proposal);

        throw new ProposalValidationException(
            __(
                'Store "%1" is configured for tax-inclusive prices, which this module does not support: '
                . 'a negotiated price here is ex-tax, so a tax-inclusive store would extract tax from it '
                . 'and the verified total could never match the offer. Configure the store as tax-exclusive.',
                (int)$proposal->getStoreId()
            ),
            ErrorCode::TAX_INCLUSIVE_NOT_SUPPORTED
        );
    }

    /**
     * Gate 5: every SKU must be salable in its requested quantity (MSI), or none is.
     *
     * All failing SKUs are collected and named in one message — a customer with three out-of-stock lines
     * gets one actionable answer, not the first failure. Quantity is NEVER reduced (story 002): the
     * offer is fixed, and silently shipping less of it is not this module's decision. Legacy
     * cataloginventory is never read directly; MSI is the mandated contract.
     *
     * @throws ProposalValidationException
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    private function assertEverySkuSalable(ProposalInterface $proposal): void
    {
        $stockId = $this->stockIdOf($this->storeOf($proposal));

        $unsalable = [];
        foreach ($proposal->getItems() as $item) {
            $result = $this->isProductSalableForRequestedQty->execute(
                $item->getSku(),
                $stockId,
                $item->getQty()
            );
            if (!$result->isSalable()) {
                $unsalable[] = $item->getSku();
            }
        }

        if ($unsalable === []) {
            return;
        }

        $this->audit($proposal);

        throw new ProposalValidationException(
            __(
                'Sales proposal "%1" cannot be enabled because these products are not available in the '
                . 'requested quantity: %2.',
                (int)$proposal->getEntityId(),
                implode(', ', $unsalable)
            ),
            ErrorCode::SKU_NOT_SALABLE
        );
    }

    /**
     * Resolve the MSI stock the proposal's store draws from, via its website's sales channel.
     *
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    private function stockIdOf(StoreInterface $store): int
    {
        $website = $this->storeManager->getWebsite($store->getWebsiteId());
        $stock = $this->stockResolver->execute(
            SalesChannelInterface::TYPE_WEBSITE,
            (string)$website->getCode()
        );

        return (int)$stock->getStockId();
    }

    /**
     * Load the store the proposal belongs to.
     *
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    private function storeOf(ProposalInterface $proposal): StoreInterface
    {
        return $this->storeManager->getStore($proposal->getStoreId());
    }

    /**
     * Write the refusal down as a blocked-attempt audit event, before the exception leaves this class.
     *
     * There is no quote — nothing has been materialized — so the payload carries a null quote id and
     * names the proposal instead, the same shape ProposalManagement::assertDraft already uses.
     *
     * @throws \Magento\Framework\Exception\AuthorizationException
     */
    private function audit(ProposalInterface $proposal): void
    {
        $actor = $this->actorResolver->resolve();

        $this->eventManager->dispatch(
            ProposalModificationBlockedPayload::EVENT_NAME,
            [
                'payload' => new ProposalModificationBlockedPayload(
                    (int)$proposal->getEntityId(),
                    $actor->getActorType(),
                    $actor->getActorId(),
                    $this->nowIso8601(),
                    null,
                    self::OPERATION_ENABLE
                ),
            ]
        );
    }

    /**
     * Get the current moment as ISO 8601 UTC, from Magento's clock.
     */
    private function nowIso8601(): string
    {
        return (new \DateTimeImmutable((string)$this->dateTime->gmtDate(), new \DateTimeZone('UTC')))
            ->format(\DateTimeInterface::ATOM);
    }
}
