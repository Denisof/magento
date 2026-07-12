<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Plugin\Repository;

use Vendor\SalesProposal\Model\Expiry\EffectiveStatusProjector;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Derived expiry is a property of reading a proposal, not of the route you happened to arrive by.
 *
 * The first version of this projected inside the query service, so `/mine` told the truth and the
 * sales-plane endpoints — which bind straight to the repository — did not: `GET /V1/sales-proposals/42`
 * answered `status: "open"` for an offer whose expiry had passed, with no derived answer at all. That is
 * the same trap the projector was written to close (a caller believes an expired offer is live), merely
 * moved to the sales side, where a rep or an integration would have polled it.
 *
 * Projecting here instead makes the rule unforgettable: every read of the aggregate, through any route,
 * service, controller or future consumer, carries `is_expired` and `effective_status`. A new endpoint
 * cannot be added that forgets to project, because there is nothing left to remember.
 *
 * It stays a *read* concern and nothing more. The projector sets extension attributes only; it never
 * touches the stored status, which would corrupt the identity-mapped instance the repository is holding
 * (ADR-005) and persist `expired` on the next save with no state machine, no event and no audit line.
 * Extension attributes are not columns, so a later save simply drops them.
 */
class ProjectEffectiveStatus
{
    /**
     * @param EffectiveStatusProjector $projector
     */
    public function __construct(private EffectiveStatusProjector $projector)
    {
    }

    /**
     * @param ProposalRepositoryInterface $subject
     * @param ProposalInterface $proposal
     * @return ProposalInterface
     */
    public function afterGet(
        ProposalRepositoryInterface $subject,
        ProposalInterface $proposal
    ): ProposalInterface {
        return $this->projector->project($proposal);
    }

    /**
     * The guard and the materializer read through this one; an expired proposal must look expired to
     * them too, whichever of them asks.
     *
     * @param ProposalRepositoryInterface $subject
     * @param ProposalInterface|null $proposal
     * @return ProposalInterface|null
     */
    public function afterGetByQuoteId(
        ProposalRepositoryInterface $subject,
        ?ProposalInterface $proposal
    ): ?ProposalInterface {
        return $proposal === null ? null : $this->projector->project($proposal);
    }

    /**
     * The order view reads its proposal through this one, and an offer that expired before the customer
     * ordered must not be shown to a sales rep as still open.
     *
     * Its existence is the point made above, tested: a read method was added to the repository and this
     * plugin covered it without anyone having to remember to project.
     *
     * @param ProposalRepositoryInterface $subject
     * @param ProposalInterface|null $proposal
     * @return ProposalInterface|null
     */
    public function afterGetByOrderId(
        ProposalRepositoryInterface $subject,
        ?ProposalInterface $proposal
    ): ?ProposalInterface {
        return $proposal === null ? null : $this->projector->project($proposal);
    }

    /**
     * @param ProposalRepositoryInterface $subject
     * @param ProposalSearchResultsInterface $searchResults
     * @return ProposalSearchResultsInterface
     */
    public function afterGetList(
        ProposalRepositoryInterface $subject,
        ProposalSearchResultsInterface $searchResults
    ): ProposalSearchResultsInterface {
        $this->projector->projectAll($searchResults->getItems());

        return $searchResults;
    }
}
