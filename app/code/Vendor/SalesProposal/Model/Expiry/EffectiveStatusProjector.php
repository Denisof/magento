<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Expiry;

use Vendor\SalesProposalApi\Api\Data\ProposalExtensionFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalExtensionInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * Renders FR-10's derived expiry onto a READ result — beside the stored status, never over it.
 *
 * An 'open' proposal past its expires_at is expired in fact long before the sweep records it
 * (ADR-009: the stored column is for querying, the predicate is for deciding). A customer who is shown
 * "Open" will click Enable and receive a 409 they cannot explain, so the read model has to tell the
 * truth about the expiry. This class is how it does that, and it exists *only* because the obvious
 * alternative is a data-corruption bug.
 *
 * THE BUG THIS CLASS EXISTS TO PREVENT. The naive projection is one line:
 *
 *     if ($this->expiryChecker->isExpired($proposal)) { $proposal->setStatus(STATUS_EXPIRED); }
 *
 * It is wrong, and not subtly. The repository keeps a request-scope identity map (ADR-005): the object
 * handed back from get() is the SAME INSTANCE the map holds and will hand to the next caller in this
 * request. Mutating its status there means that anything which later calls save() on it — the enable
 * flow, an observer, a plugin nobody has written yet — persists 'expired' WITHOUT going through the
 * StateMachine. No event, no audit line, and a second writer of the status column: the sole-writer
 * invariant (FR-3) that the entire lifecycle rests on, broken by a read.
 *
 * Hence: THE READ MODEL NEVER MUTATES THE AGGREGATE. setStatus() must never be called from this class,
 * and a unit test asserts that a derived-expired proposal still reports getStatus() === 'open' after
 * passing through here. The derived answer travels as extension attributes — is_expired and
 * effective_status — which are transport-only: they are not columns, the resource model drops them on
 * save, and the stored status stays truthful.
 */
class EffectiveStatusProjector
{
    /**
     * @param ExpiryChecker $expiryChecker
     * @param ProposalExtensionFactory $extensionFactory
     */
    public function __construct(
        private ExpiryChecker $expiryChecker,
        private ProposalExtensionFactory $extensionFactory
    ) {
    }

    /**
     * Project the derived expiry onto the proposal's extension attributes and return the same instance.
     *
     * The instance is returned unchanged in every respect that is persisted: only extension attributes
     * are touched. effective_status is what a client renders; status remains what the database holds.
     */
    public function project(ProposalInterface $proposal): ProposalInterface
    {
        $isExpired = $this->expiryChecker->isExpired($proposal);

        $extensionAttributes = $this->extensionAttributesOf($proposal);
        $extensionAttributes->setIsExpired($isExpired);
        $extensionAttributes->setEffectiveStatus(
            $isExpired ? ProposalInterface::STATUS_EXPIRED : $proposal->getStatus()
        );
        $proposal->setExtensionAttributes($extensionAttributes);

        return $proposal;
    }

    /**
     * Project every proposal of a page.
     *
     * The predicate is pure and in-memory (ADR-009), so this costs no queries: a list stays as cheap as
     * ADR-006 makes it.
     *
     * @param ProposalInterface[] $proposals
     * @return ProposalInterface[]
     */
    public function projectAll(array $proposals): array
    {
        foreach ($proposals as $proposal) {
            $this->project($proposal);
        }

        return $proposals;
    }

    /**
     * Get the proposal's extension attributes, creating them when the implementation carries none.
     *
     * AbstractExtensibleModel always answers with an object, but the contract's return type is
     * nullable and a non-model ProposalInterface may honor that literally.
     */
    private function extensionAttributesOf(ProposalInterface $proposal): ProposalExtensionInterface
    {
        return $proposal->getExtensionAttributes() ?? $this->extensionFactory->create();
    }
}
