<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\ViewModel;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Phrase;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalQueryInterface;

/**
 * Backs the customer "My Proposals" list page.
 *
 * Ownership is enforced by construction: the customer id is read only from the authenticated session and
 * handed to ProposalQueryInterface::listMine(); a request-supplied id is never accepted, so the page can
 * only ever show the signed-in customer's own proposals. Per ADR-006 the listing carries root fields and
 * fees but no items. All presentation is delegated to the shared StatusPresenter and CurrencyFormatter so
 * the template stays free of logic.
 */
class ProposalList implements ArgumentInterface
{
    /**
     * Request-scope cache of the resolved page of proposals.
     *
     * @var ProposalInterface[]|null
     */
    private ?array $proposals = null;

    /**
     * @param CustomerSession $customerSession
     * @param ProposalQueryInterface $proposalQuery
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param StatusPresenter $statusPresenter
     * @param CurrencyFormatter $currencyFormatter
     * @param UrlInterface $url
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly CustomerSession $customerSession,
        private readonly ProposalQueryInterface $proposalQuery,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly StatusPresenter $statusPresenter,
        private readonly CurrencyFormatter $currencyFormatter,
        private readonly UrlInterface $url,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * The signed-in customer's own proposals, resolved once per request.
     *
     * @return ProposalInterface[]
     */
    public function getProposals(): array
    {
        if ($this->proposals !== null) {
            return $this->proposals;
        }

        $customerId = $this->getCustomerId();
        if ($customerId <= 0) {
            return $this->proposals = [];
        }

        try {
            $searchCriteria = $this->searchCriteriaBuilder->create();
            $this->proposals = $this->proposalQuery->listMine($customerId, $searchCriteria)->getItems();
        } catch (\Exception $e) {
            // Read-side display resilience: a failed lookup degrades to an empty list, never a fatal
            // page, and is recorded for operations rather than surfaced to the customer.
            $this->logger->error(
                'Failed to load proposal list for storefront customer.',
                ['customer_id' => $customerId, 'exception' => $e]
            );
            $this->proposals = [];
        }

        return $this->proposals;
    }

    /**
     * Whether the customer has any proposals to render (drives the empty state).
     *
     * @return bool
     */
    public function hasProposals(): bool
    {
        return $this->getProposals() !== [];
    }

    /**
     * Translatable label for the proposal's effective status.
     *
     * @param ProposalInterface $proposal
     * @return Phrase
     */
    public function getStatusLabel(ProposalInterface $proposal): Phrase
    {
        return $this->statusPresenter->getLabel($proposal);
    }

    /**
     * Complete literal Tailwind badge class string for the proposal's effective status.
     *
     * @param ProposalInterface $proposal
     * @return string
     */
    public function getStatusBadgeClasses(ProposalInterface $proposal): string
    {
        return $this->statusPresenter->getBadgeClasses($proposal);
    }

    /**
     * The proposal's expiry moment in the store timezone, or null when it never expires.
     *
     * @param ProposalInterface $proposal
     * @return string|null
     */
    public function getFormattedExpiry(ProposalInterface $proposal): ?string
    {
        return $this->statusPresenter->getFormattedExpiry($proposal);
    }

    /**
     * The proposal's grand total formatted in its own currency snapshot.
     *
     * @param ProposalInterface $proposal
     * @return string
     */
    public function getFormattedGrandTotal(ProposalInterface $proposal): string
    {
        return $this->currencyFormatter->format($proposal->getGrandTotal(), $proposal->getCurrencyCode());
    }

    /**
     * URL of the detail page for the given proposal.
     *
     * @param ProposalInterface $proposal
     * @return string
     */
    public function getViewUrl(ProposalInterface $proposal): string
    {
        return $this->url->getUrl(
            'salesproposal/proposal/view',
            ['proposal_id' => (int) $proposal->getEntityId()]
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
}
