<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model;

use Magento\Framework\Exception\NoSuchEntityException;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * The single access decision of the customer plane: is this proposal yours?
 *
 * One class, one rule, delegated to in a line — because a cross-cutting decision spread over call
 * sites is a decision that holds until the first person who forgets it. Everything that serves a
 * proposal to a customer asks this object: the /mine REST routes today, the Hyvä controller (unit 007)
 * tomorrow — and that second caller matters, because it has no webapi.xml and therefore no
 * `force="true"` customer id protecting it. The route-level force and this validator are two layers,
 * and only one of them survives outside REST.
 *
 * WHY THE FAILURE IS A 404 AND NOT A 403 — this is the whole point of the class, and it must not be
 * "fixed" into something more informative:
 *
 * A 403 says "this proposal exists, but it is not yours." That single bit is an existence oracle. An
 * attacker with any customer account walks the id space and learns, for free, exactly which proposals
 * are real and therefore how many negotiated offers the business is carrying — and proposals hold
 * negotiated prices and purchase-order references, which is precisely what a competitor wants.
 *
 * So a foreign proposal and a proposal that was never created must be INDISTINGUISHABLE: the same
 * exception type, and the same message, byte for byte, as the repository's genuine miss. A unit test
 * asserts that string equality against the message ProposalRepository::get() actually produces, so the
 * two cannot drift apart.
 */
class OwnershipValidator
{
    /**
     * Assert that the proposal belongs to the given customer, or deny that it exists at all.
     *
     * @throws NoSuchEntityException When the proposal belongs to another customer. The message is
     *         identical to the one a nonexistent proposal produces — deliberately, see the class
     *         docblock.
     */
    public function assertOwnedBy(ProposalInterface $proposal, int $customerId): void
    {
        if ($proposal->getCustomerId() === $customerId) {
            return;
        }

        throw new NoSuchEntityException(
            __('No sales proposal with ID "%1" exists.', (int)$proposal->getEntityId())
        );
    }
}
