<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model;

use Magento\Framework\Api\Filter;
use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\Search\FilterGroup;
use Magento\Framework\Api\Search\FilterGroupBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface;
use Vendor\SalesProposalApi\Api\ProposalQueryInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The scoped, projected read side of the aggregate.
 *
 * It owns no rules of its own: ownership is decided by OwnershipValidator, expiry by the projection the
 * repository already applies to everything it returns, and persistence by the repository. What it owns
 * is the *scoping* — making sure the customer whose proposals are returned is the customer the framework
 * named, and not one the request managed to smuggle in.
 *
 * THE SEARCH CRITERIA IS AN ATTACK SURFACE, and the mitigation is not obvious. GET /mine accepts an
 * arbitrary searchCriteria, so a client can send
 * `filter_groups[0][filters][0][field]=customer_id&...[value]=42`. Magento ORs the filters WITHIN a
 * group and ANDs BETWEEN groups. Appending our owner filter to the caller's criteria would therefore
 * land it in — or beside — a group the caller controls, and an OR with a foreign customer_id is a leak
 * of exactly the data this plane exists to protect.
 *
 * So the rule is: the owner filter is applied to a criteria object the caller cannot influence.
 * STRIP every filter naming customer_id, wherever it sits, then FORCE ours back as its own filter
 * group, which can only AND. A hostile criteria naming another customer is not rejected — it is
 * neutralized, and the caller gets their own proposals, which is the answer they were always entitled
 * to.
 */
class ProposalQuery implements ProposalQueryInterface
{
    /**
     * @param ProposalRepositoryInterface $proposalRepository
     * @param OwnershipValidator $ownershipValidator
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param FilterBuilder $filterBuilder
     * @param FilterGroupBuilder $filterGroupBuilder
     */
    public function __construct(
        private ProposalRepositoryInterface $proposalRepository,
        private OwnershipValidator $ownershipValidator,
        private SearchCriteriaBuilder $searchCriteriaBuilder,
        private FilterBuilder $filterBuilder,
        private FilterGroupBuilder $filterGroupBuilder
    ) {
    }

    /**
     * Load one of the calling customer's own proposals.
     *
     * Three lines, and the middle one is the entire access decision — delegated, never inlined. There
     * is no `if ($proposal->getCustomerId() !== $customerId)` anywhere in this module, and there must
     * not be: the comparison and the 404-not-403 choice that follows it live in one class so that they
     * can be reasoned about once.
     *
     * @inheritDoc
     */
    public function getMine(int $customerId, int $proposalId): ProposalInterface
    {
        $proposal = $this->proposalRepository->get($proposalId);
        $this->ownershipValidator->assertOwnedBy($proposal, $customerId);

        // No projection here: reading a proposal projects it, wherever the read came from
        // (Plugin\Repository\ProjectEffectiveStatus). This method has one job, and it is the guard.
        return $proposal;
    }

    /**
     * List the calling customer's own proposals.
     *
     * @inheritDoc
     */
    public function listMine(
        int $customerId,
        SearchCriteriaInterface $searchCriteria
    ): ProposalSearchResultsInterface {
        return $this->listScopedTo($customerId, $searchCriteria);
    }

    /**
     * List a given customer's proposals on the sales plane.
     *
     * Identical scoping, deliberately different guard: no ownership check, because a sales
     * representative may legitimately read any customer's proposals — the ACL resource
     * Vendor_SalesProposal::view_all is what stands between this method and the world. The scoping
     * survives anyway, so that the customer named in the path is the only customer answered for even
     * if the criteria says otherwise.
     *
     * @inheritDoc
     */
    public function listForCustomer(
        int $customerId,
        SearchCriteriaInterface $searchCriteria
    ): ProposalSearchResultsInterface {
        return $this->listScopedTo($customerId, $searchCriteria);
    }

    /**
     * Run a list query that can only ever answer for one customer.
     *
     * The derived expiry rides along on its own: the repository projects whatever it returns.
     */
    private function listScopedTo(
        int $customerId,
        SearchCriteriaInterface $searchCriteria
    ): ProposalSearchResultsInterface {
        return $this->proposalRepository->getList(
            $this->scopeToCustomer($searchCriteria, $customerId)
        );
    }

    /**
     * Rebuild the criteria so that customer_id is ours and nobody else's.
     *
     * Everything the caller may legitimately ask for — their other filters, sorting, paging — is
     * carried over untouched. Only the ownership dimension is taken away from them.
     */
    private function scopeToCustomer(SearchCriteriaInterface $searchCriteria, int $customerId): SearchCriteriaInterface
    {
        $filterGroups = $this->withoutCustomerIdFilters($searchCriteria->getFilterGroups());
        $filterGroups[] = $this->ownerFilterGroup($customerId);

        $this->searchCriteriaBuilder->setFilterGroups($filterGroups);
        $this->searchCriteriaBuilder->setSortOrders($searchCriteria->getSortOrders() ?? []);

        // The page size is carried over as the caller asked; it is capped on the way into the repository
        // (Plugin\Repository\CapPageSize), which is the one door every read goes through — including the
        // sales-plane list route, which does not come past here at all.
        $pageSize = $searchCriteria->getPageSize();
        if ($pageSize !== null) {
            $this->searchCriteriaBuilder->setPageSize($pageSize);
        }

        $currentPage = $searchCriteria->getCurrentPage();
        if ($currentPage !== null) {
            $this->searchCriteriaBuilder->setCurrentPage($currentPage);
        }

        return $this->searchCriteriaBuilder->create();
    }

    /**
     * Strip every filter naming customer_id from the caller's filter groups.
     *
     * A group left with no filters is dropped rather than kept empty: a group whose only filter was a
     * customer_id the caller had no business naming has nothing left to say.
     *
     * @param FilterGroup[] $filterGroups
     * @return FilterGroup[]
     */
    private function withoutCustomerIdFilters(array $filterGroups): array
    {
        $scoped = [];
        foreach ($filterGroups as $filterGroup) {
            $filters = array_values(
                array_filter(
                    $filterGroup->getFilters() ?? [],
                    static fn (Filter $filter): bool => $filter->getField() !== ProposalInterface::CUSTOMER_ID
                )
            );

            if ($filters === []) {
                continue;
            }

            $scoped[] = $this->filterGroupBuilder->setFilters($filters)->create();
        }

        return $scoped;
    }

    /**
     * Build the owner scope as a filter group of its own.
     *
     * Its own group, and that is the point: Magento ANDs between groups, so this filter can only ever
     * narrow the result. Placed inside one of the caller's groups it would OR with whatever they put
     * there, and the strip above would be pointless.
     */
    private function ownerFilterGroup(int $customerId): FilterGroup
    {
        $ownerFilter = $this->filterBuilder
            ->setField(ProposalInterface::CUSTOMER_ID)
            ->setConditionType('eq')
            ->setValue($customerId)
            ->create();

        return $this->filterGroupBuilder->setFilters([$ownerFilter])->create();
    }
}
