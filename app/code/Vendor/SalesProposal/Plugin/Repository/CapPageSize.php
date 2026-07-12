<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Plugin\Repository;

use Magento\Framework\Api\SearchCriteriaInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * A page is a request for work, and no caller gets to name any number they like.
 *
 * `searchCriteria[pageSize]=1000000` is otherwise answered in full. The rate limiter (FR-13) counts
 * requests, not the cost of one enormous one, so it does nothing about this.
 *
 * The cap lives here, on the repository, rather than in the query service — because the sales-plane list
 * route binds straight to the repository and would sail past a check anywhere else. That was the same
 * mistake the expiry projection made, and it is the same fix: put the rule where every read must pass,
 * so a route cannot be added that forgets it.
 *
 * Clamped, never refused. A client asking for too much wants data, not an error, and an integration that
 * paginates badly should get a smaller page — not a failure it has no idea how to handle.
 */
class CapPageSize
{
    /**
     * Generous for any real client; small enough that no single request becomes a denial of service.
     */
    public const MAX_PAGE_SIZE = 200;

    /**
     * @param ProposalRepositoryInterface $subject
     * @param SearchCriteriaInterface $searchCriteria
     * @return array{0: SearchCriteriaInterface}
     */
    public function beforeGetList(
        ProposalRepositoryInterface $subject,
        SearchCriteriaInterface $searchCriteria
    ): array {
        $pageSize = $searchCriteria->getPageSize();

        // An unset page size keeps Magento's own default, which is already bounded.
        if ($pageSize !== null && $pageSize > self::MAX_PAGE_SIZE) {
            $searchCriteria->setPageSize(self::MAX_PAGE_SIZE);
        }

        return [$searchCriteria];
    }
}
