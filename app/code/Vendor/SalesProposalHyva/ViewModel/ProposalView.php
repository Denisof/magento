<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\ViewModel;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Vendor\SalesProposalApi\Api\Data\FeeInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;
use Vendor\SalesProposalApi\Api\ProposalQueryInterface;

/**
 * Backs the customer proposal detail page.
 *
 * The proposal id comes from the request, but the owning customer id comes only from the authenticated
 * session; both are handed to ProposalQueryInterface::getMine(), which reports a foreign or missing
 * proposal identically as NoSuchEntityException (no existence oracle). getProposal() is the single
 * ownership-checked load, cached for the request so the controller's 404 guard and the template share one
 * fetch. This ViewModel also carries the ADR-012 presentation duty: the total is labelled ex-tax and
 * ex-shipping with an explanatory note, and no promotion or free-shipping benefit is ever promised.
 */
class ProposalView implements ArgumentInterface
{
    /**
     * Request-scope cache of the owned, hydrated proposal.
     */
    private ?ProposalInterface $proposal = null;

    /**
     * @param CustomerSession $customerSession
     * @param ProposalQueryInterface $proposalQuery
     * @param RequestInterface $request
     * @param StatusPresenter $statusPresenter
     * @param CurrencyFormatter $currencyFormatter
     */
    public function __construct(
        private readonly CustomerSession $customerSession,
        private readonly ProposalQueryInterface $proposalQuery,
        private readonly RequestInterface $request,
        private readonly StatusPresenter $statusPresenter,
        private readonly CurrencyFormatter $currencyFormatter
    ) {
    }

    /**
     * Load the signed-in customer's own proposal named by the request, once per request.
     *
     * @return ProposalInterface
     * @throws NoSuchEntityException When the id names no proposal of this customer (missing or foreign —
     *         the two are indistinguishable by design).
     */
    public function getProposal(): ProposalInterface
    {
        if ($this->proposal === null) {
            $this->proposal = $this->proposalQuery->getMine(
                $this->getCustomerId(),
                $this->getRequestedProposalId()
            );
        }

        return $this->proposal;
    }

    /**
     * The proposal's line items.
     *
     * @return ProposalItemInterface[]
     * @throws NoSuchEntityException
     */
    public function getItems(): array
    {
        return $this->getProposal()->getItems();
    }

    /**
     * The proposal's fees.
     *
     * @return FeeInterface[]
     * @throws NoSuchEntityException
     */
    public function getFees(): array
    {
        return $this->getProposal()->getFees();
    }

    /**
     * Translatable label for the proposal's effective status.
     *
     * @return Phrase
     * @throws NoSuchEntityException
     */
    public function getStatusLabel(): Phrase
    {
        return $this->statusPresenter->getLabel($this->getProposal());
    }

    /**
     * Complete literal Tailwind badge class string for the proposal's effective status.
     *
     * @return string
     * @throws NoSuchEntityException
     */
    public function getStatusBadgeClasses(): string
    {
        return $this->statusPresenter->getBadgeClasses($this->getProposal());
    }

    /**
     * Whether the proposal is expired in fact (projected is_expired flag).
     *
     * @return bool
     * @throws NoSuchEntityException
     */
    public function isExpired(): bool
    {
        return $this->statusPresenter->isExpired($this->getProposal());
    }

    /**
     * The proposal's expiry moment in the store timezone, or null when it never expires.
     *
     * @return string|null
     * @throws NoSuchEntityException
     */
    public function getFormattedExpiry(): ?string
    {
        return $this->statusPresenter->getFormattedExpiry($this->getProposal());
    }

    /**
     * Format an amount in the proposal's currency snapshot.
     *
     * @param float $amount
     * @return string
     * @throws NoSuchEntityException
     */
    public function formatPrice(float $amount): string
    {
        return $this->currencyFormatter->format($amount, $this->getProposal()->getCurrencyCode());
    }

    /**
     * The fee-inclusive grand total formatted in the proposal's currency snapshot.
     *
     * @return string
     * @throws NoSuchEntityException
     */
    public function getFormattedGrandTotal(): string
    {
        return $this->formatPrice($this->getProposal()->getGrandTotal());
    }

    /**
     * Present a quantity without spurious trailing zeros.
     *
     * @param float $qty
     * @return string
     */
    public function formatQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');
    }

    /**
     * Whether the enable form should render at all.
     *
     * Two effective states qualify, both gated on the offer not being expired: an 'open' proposal
     * (first-time accept), and a post-acceptance one whose materialized quote still exists (re-enable —
     * switch the active cart back to it, unit 003 story 004). The materialized-quote gate keeps an
     * orphaned post-acceptance proposal from showing a dead-end button. Presentational gating only: the
     * decision is re-made server-side by ProposalManagementInterface::enable() on submit. Driven by
     * the projected effective_status / is_expired, never by getStatus() (ADR-009).
     *
     * @return bool
     * @throws NoSuchEntityException
     */
    public function canEnable(): bool
    {
        $proposal = $this->getProposal();

        if ($this->statusPresenter->isExpired($proposal)) {
            return false;
        }

        return match ($this->statusPresenter->getEffectiveStatus($proposal)) {
            ProposalInterface::STATUS_OPEN => true,
            // An accepted proposal is always re-enable-able: when its kept cart was deleted by
            // Magento's quote cleanup, the service re-materializes it (ADR-013) — so the old
            // dead-link gate would hide a button that works. An ENABLED proposal shows the
            // disable action instead (canDisable), never a second enable.
            ProposalInterface::STATUS_ACCEPTED => true,
            default => false,
        };
    }

    /**
     * Whether the "Resume normal shopping" action should render: exactly when this proposal is the
     * customer's current cart. Presentational gating only — ProposalManagementInterface::disable()
     * re-decides on submit (FR-17).
     *
     * @return bool
     * @throws NoSuchEntityException
     */
    public function canDisable(): bool
    {
        return $this->statusPresenter->getEffectiveStatus($this->getProposal())
            === ProposalInterface::STATUS_ENABLED;
    }

    /**
     * The moment the terms were accepted, store timezone — shown on the switch form instead of a
     * second checkbox: switching your cart back is not a fresh acceptance (revision 2).
     *
     * @return string|null
     * @throws NoSuchEntityException
     */
    public function getFormattedTermsAcceptedAt(): ?string
    {
        return $this->statusPresenter->getFormattedTermsAcceptedAt($this->getProposal());
    }

    /**
     * Whether the enable form is offering a re-enable (proposal already enabled or accepted) rather than a
     * first-time accept. Copy on the form varies on this; the submitted route is identical.
     *
     * @return bool
     * @throws NoSuchEntityException
     */
    public function isReEnable(): bool
    {
        return $this->statusPresenter->getEffectiveStatus($this->getProposal())
            === ProposalInterface::STATUS_ACCEPTED;
    }

    /**
     * Heading for the enable form, differing between first-time accept and re-enable.
     *
     * @return Phrase
     * @throws NoSuchEntityException
     */
    public function getEnableHeading(): Phrase
    {
        return $this->isReEnable()
            ? __('Switch your active cart back to this proposal')
            : __('Accept and enable this proposal');
    }

    /**
     * Explanatory line for the enable form, differing between first-time accept and re-enable.
     *
     * @return Phrase
     * @throws NoSuchEntityException
     */
    public function getEnableDescription(): Phrase
    {
        return $this->isReEnable()
            ? __('You have already accepted this proposal. Switching makes it your active cart '
                . 'again with the negotiated prices above.')
            : __('Enabling this proposal makes it your active cart with the negotiated prices above.');
    }

    /**
     * Submit-button label for the enable form, differing between first-time accept and re-enable.
     *
     * @return Phrase
     * @throws NoSuchEntityException
     */
    public function getEnableSubmitLabel(): Phrase
    {
        return $this->isReEnable() ? __('Switch to this proposal') : __('Enable Proposal');
    }

    /**
     * The unambiguous label for the proposal total (ADR-012): it excludes tax and shipping.
     *
     * @return Phrase
     */
    public function getTotalLabel(): Phrase
    {
        return __('Total (excl. tax & shipping)');
    }

    /**
     * The escaped explanatory note reconciling the proposal total with the higher checkout total.
     *
     * ADR-012: tax and carriage are added at checkout from the delivery address; the negotiated prices do
     * not change. The amendment forbids promising any promotion, coupon or free-shipping benefit — a
     * negotiated cart receives none — so this copy makes no such claim.
     *
     * @return Phrase
     */
    public function getTaxShippingNote(): Phrase
    {
        return __(
            'Tax and shipping are calculated at checkout based on your delivery address and are added to '
            . 'this total. The negotiated prices above do not change.'
        );
    }

    /**
     * Resolve the customer id from the authenticated session only — never from the request.
     *
     * @return int
     */
    private function getCustomerId(): int
    {
        return (int) $this->customerSession->getCustomerId();
    }

    /**
     * The proposal id requested on the URL. Ownership of it is decided downstream, never here.
     *
     * @return int
     */
    private function getRequestedProposalId(): int
    {
        return (int) $this->request->getParam('proposal_id');
    }
}
