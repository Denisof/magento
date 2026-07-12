<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api;

use Magento\Framework\Api\SearchCriteriaInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface;

/**
 * The read side of the proposal aggregate: scoped, projected queries.
 *
 * Separate from ProposalManagementInterface on purpose, and the reason is ADR-010. Management is the
 * *write* contract, and ADR-010 keeps it free of caller-supplied identity: an actor that cannot be
 * passed cannot be forged. The customer-plane reads below, by contrast, genuinely need a $customerId —
 * one the webapi framework *forces* in from the authenticated token
 * (`<parameter name="customerId" force="true">%customer_id%</parameter>`), so a client can never even
 * name another customer. Putting these methods on ProposalManagementInterface would place a
 * $customerId parameter on the very interface ADR-010 exists to keep parameter-free, and the next
 * person would reasonably add one to open() too.
 *
 * Every method here answers with proposals whose derived expiry has been projected onto their
 * extension attributes (is_expired, effective_status) — FR-10 — without touching the stored status
 * column. See Vendor\SalesProposal\Model\Expiry\EffectiveStatusProjector for why that distinction is
 * not cosmetic.
 *
 * List results carry root-level fields and fees only; items are not hydrated (ADR-006). Fetch a single
 * proposal for its items.
 *
 * The @return annotations restate the native types on purpose: Magento's TypeProcessor reads the
 * docblock, not the signature, when it builds the REST schema, and a public method without one makes
 * the webapi config fail to compile. See Data\FeeInterface for the full note.
 *
 * @api
 */
interface ProposalQueryInterface
{
    /**
     * Load one of the calling customer's own proposals.
     *
     * A proposal belonging to somebody else is reported exactly as a proposal that does not exist:
     * the same exception, the same message. Distinguishing the two would hand an attacker an
     * existence oracle over the whole proposal table.
     *
     * @param int $customerId Forced from the authenticated token by webapi.xml; never client-supplied.
     * @param int $proposalId
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalInterface
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no such proposal exists, or it
     *         exists and belongs to another customer — the two cases are indistinguishable by design.
     */
    public function getMine(int $customerId, int $proposalId): ProposalInterface;

    /**
     * List the calling customer's own proposals.
     *
     * The owner scope is not negotiable: any customer_id filter in the supplied criteria is stripped
     * before the caller's own id is forced in as a separate filter group.
     *
     * @param int $customerId Forced from the authenticated token by webapi.xml; never client-supplied.
     * @param \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface
     */
    public function listMine(
        int $customerId,
        SearchCriteriaInterface $searchCriteria
    ): ProposalSearchResultsInterface;

    /**
     * List the proposals addressed to a given customer, on the sales plane.
     *
     * The ACL — not ownership — is what guards this method: a sales representative may legitimately
     * list any customer's proposals. The customer scope still comes from the path parameter and not
     * from the search criteria, so the two can never disagree about whose proposals were asked for.
     *
     * @param int $customerId
     * @param \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface
     */
    public function listForCustomer(
        int $customerId,
        SearchCriteriaInterface $searchCriteria
    ): ProposalSearchResultsInterface;
}
