<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Materializer;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Actor\ActorResolver;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Model\Proposal\StateMachine;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposal\Model\ProposalRepository;
use Vendor\SalesProposal\Model\ResourceModel\Proposal as ProposalResource;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;
use Vendor\SalesProposalApi\Api\MaterializerInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Turns an accepted offer into a native Magento cart the customer can pay through, without letting the
 * negotiated money move by a cent — converges an already-accepted or enabled one — or leaves nothing behind at
 * all.
 *
 * A coordinator: the pre-flight gates, the core quote calls, the cart switch and the equality check
 * live in single-purpose collaborators, so each has one reason to change and this class reads like the
 * sequence it enforces. Its own responsibility is the ORDER and the TRANSACTION.
 *
 * Three paths by stored status (revision 2). ENABLED: idempotent convergence (ADR-008) — the proposal
 * already is the customer's cart; degenerate states (inactive or vanished cart) are converged without
 * a transition or an event. ACCEPTED: a re-enable — the bolt-008 cart mechanics (switch back, or
 * re-materialize when CleanExpiredQuotes deleted the cart, ADR-013) now END in the real
 * accepted -> enabled transition, dispatching salesproposal_enabled with source `accepted`. OPEN: the
 * first enablement, full preflight and negotiated-total proof. Both enabling paths demote the
 * customer's other enabled proposal FIRST, inside the same transaction, behind a locking read — a
 * customer has at most one enabled proposal, even under concurrent enables. Expiry is deliberately
 * NOT re-checked on re-enable: the machine's gate is pinned to open -> enabled (ADR-009) — an
 * accepted offer does not lapse out of its own cart.
 *
 * The pre-flight runs OUTSIDE any transaction so a refusal leaves zero trace. Everything else — the
 * deactivate-kept, the build, the linkage, the verification and the status write — runs inside one
 * explicit ResourceConnection transaction, because the atomicity unit spans three aggregates on the
 * same connection: the customer's old cart, the new quote, and the proposal. Story 003 is explicit that
 * a rollback must also undo the old-cart deactivation, so the boundary has to enclose all of them. Any
 * throw between begin and commit rolls the database back to before materialization started and leaves
 * the customer's previous cart active and usable.
 *
 * One bounded deviation from ADR-007 is accepted by design gate: StateMachine::transition dispatches
 * salesproposal_enabled immediately after its nested save, which is before this outer commit(). The
 * residual window is one statement wide — only a failure of the final commit could make the event a lie
 * — and atomicity wins over strict dispatch-after-commit, because a half-materialized quote is a
 * security hole, not a lost record. See ddd-02 ADR-candidate 1.
 */
class ProposalMaterializer implements MaterializerInterface
{
    /**
     * @param ProposalRepositoryInterface $proposalRepository
     * @param ActivationPreflight $preflight
     * @param QuoteBuilder $quoteBuilder
     * @param TotalVerifier $totalVerifier
     * @param StateMachine $stateMachine
     * @param ActorResolver $actorResolver
     * @param ResourceConnection $resourceConnection
     * @param CartSwitcher $cartSwitcher
     * @param CartRepositoryInterface $cartRepository
     * @param LoggerInterface $logger
     */
    public function __construct(
        private ProposalRepositoryInterface $proposalRepository,
        private ActivationPreflight $preflight,
        private QuoteBuilder $quoteBuilder,
        private TotalVerifier $totalVerifier,
        private StateMachine $stateMachine,
        private ActorResolver $actorResolver,
        private ResourceConnection $resourceConnection,
        private CartSwitcher $cartSwitcher,
        private CartRepositoryInterface $cartRepository,
        private ProposalResource $proposalResource,
        private LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function materialize(int $proposalId): CartInterface
    {
        $proposal = $this->proposalRepository->get($proposalId);

        // Three honest paths (revision 2). `enabled` is the idempotent no-op: the proposal already IS
        // the customer's cart, so nothing transitions and no event fires — the answer is converged,
        // not re-made (ADR-008). `accepted` is a re-enable: a real accepted -> enabled transition
        // wrapping the bolt-008 cart mechanics. Anything else is a first enablement, gated by the
        // full preflight.
        return match ($proposal->getStatus()) {
            ProposalInterface::STATUS_ENABLED => $this->convergeEnabled($proposal),
            ProposalInterface::STATUS_ACCEPTED => $this->reEnable($proposal),
            default => $this->enableFirstTime($proposal),
        };
    }

    /**
     * First enablement: open -> enabled, with the full preflight and the negotiated-total proof.
     *
     * The demotion of the customer's other enabled proposal happens FIRST, inside the same
     * transaction: a rollback restores it to enabled, so the single-enabled invariant can never be
     * violated by a half-done enable — and never left half-true by one either.
     */
    private function enableFirstTime(ProposalInterface $proposal): CartInterface
    {
        $this->preflight->assertCanMaterialize($proposal);
        $actor = $this->actorResolver->resolve();

        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();
        $demoted = null;
        try {
            $demoted = $this->demoteCurrentlyEnabled($proposal, $actor);
            $quote = $this->quoteBuilder->buildFor($proposal);
            $proposal->setMaterializedQuoteId((int)$quote->getId());
            $this->proposalRepository->save($proposal);
            $this->totalVerifier->verify($quote, $proposal);
            $this->persistVerifiedTotals($quote);
            $this->stateMachine->transition($proposal, ProposalInterface::STATUS_ENABLED, $actor);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->onRollback($proposal, $e, null, $demoted);

            throw $this->asDomainException($e);
        }

        return $quote;
    }

    /**
     * Re-enable: accepted -> enabled — the bolt-008 cart mechanics, now ending in a real transition.
     *
     * When the kept cart still exists it is switched back; when Magento's quote cleanup has deleted
     * it, a fresh quote is re-materialized, relinked and re-verified (ADR-013). Either way the
     * operation is one transaction: demotion of the other enabled proposal, the cart move, and the
     * accepted -> enabled transition (salesproposal_enabled, source accepted) commit or roll back
     * together. Expiry is deliberately not re-checked: the machine's gate is pinned to open -> enabled
     * (ADR-009) — an accepted offer does not lapse out of its own cart. Terms are not touched: the
     * acceptance was recorded once, at first enablement.
     */
    private function reEnable(ProposalInterface $proposal): CartInterface
    {
        $actor = $this->actorResolver->resolve();
        $originalQuoteId = $proposal->getMaterializedQuoteId();

        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();
        $demoted = null;
        try {
            $demoted = $this->demoteCurrentlyEnabled($proposal, $actor);

            $quote = $this->loadMaterializedQuote($proposal);
            if ($quote !== null) {
                $this->cartSwitcher->switchTo($quote, $proposal->getCustomerId());
            } else {
                $this->preflight->assertCanRematerialize($proposal);
                $quote = $this->quoteBuilder->buildFor($proposal);
                $proposal->setMaterializedQuoteId((int)$quote->getId());
                $this->proposalRepository->save($proposal);
                $this->totalVerifier->verify($quote, $proposal);
                $this->persistVerifiedTotals($quote);
            }

            $this->stateMachine->transition($proposal, ProposalInterface::STATUS_ENABLED, $actor);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->onRollback($proposal, $e, $originalQuoteId, $demoted);

            throw $this->asDomainException($e);
        }

        $this->logger->info(
            'Sales proposal re-enabled',
            [
                'proposal_id' => (int)$proposal->getEntityId(),
                'quote_id' => (int)$quote->getId(),
                'rebuilt' => $originalQuoteId !== (int)$quote->getId(),
            ]
        );

        return $quote;
    }

    /**
     * Already enabled: converge on the current cart without a transition or an event (ADR-008).
     *
     * The overwhelmingly common case is a pure read — the materialized cart exists and is active.
     * The two degenerate cases are converged rather than trusted: an inactive-but-alive cart is
     * switched back, and a vanished cart is re-materialized without a status write, exactly the
     * bolt-008 behavior this path inherits.
     */
    private function convergeEnabled(ProposalInterface $proposal): CartInterface
    {
        $quote = $this->loadMaterializedQuote($proposal);

        return $quote !== null
            ? $this->switchBack($proposal, $quote)
            : $this->rematerialize($proposal);
    }

    /**
     * Demote the customer's other enabled proposal to accepted, and say who displaced it.
     *
     * The locking read (FOR UPDATE, resource layer) is what serializes two concurrent enables: the
     * loser blocks here until the winner commits, then sees the committed truth. Must run inside the
     * caller's transaction. Returns the demoted proposal so a rollback can purge its identity-map
     * entry, or null when the customer had no enabled proposal (or it is the one being converged —
     * impossible for the callers by construction, guarded anyway).
     */
    private function demoteCurrentlyEnabled(
        ProposalInterface $enabling,
        TransitionContext $actor
    ): ?ProposalInterface {
        $enabledId = $this->proposalResource->getEnabledIdForUpdate($enabling->getCustomerId());
        if ($enabledId === null || $enabledId === (int)$enabling->getEntityId()) {
            return null;
        }

        $demoted = $this->proposalRepository->get($enabledId);
        $this->stateMachine->transition(
            $demoted,
            ProposalInterface::STATUS_ACCEPTED,
            $actor->withMetadata([
                TransitionContext::META_AUTO_DEMOTED => true,
                TransitionContext::META_SUPERSEDED_BY_PROPOSAL_ID => (int)$enabling->getEntityId(),
            ])
        );

        return $demoted;
    }

    /**
     * Load the quote a post-acceptance proposal is linked to, or report that it is gone.
     *
     * A missing quote is not an anomaly to die on: Magento's CleanExpiredQuotes cron deletes old quote
     * rows on a schedule, so "the cart is still there" is not an assumption this flow may make
     * (ADR-013). A null linkage on a post-acceptance proposal is impossible by construction — the state
     * machine only activates after the link is saved — but is converged through the same
     * re-materialize path rather than trusted.
     */
    private function loadMaterializedQuote(ProposalInterface $proposal): ?CartInterface
    {
        $quoteId = $proposal->getMaterializedQuoteId();
        if ($quoteId === null) {
            return null;
        }

        try {
            return $this->cartRepository->get($quoteId);
        } catch (NoSuchEntityException) {
            return null;
        }
    }

    /**
     * Re-enable, existing cart: switch it back to being the customer's active cart (story 004).
     *
     * No rebuild, no re-verification, no transition and no event: the cart was verified when it was
     * built and has been locked ever since, and nothing about the aggregate changes here — only which
     * cart is active. The two saves (deactivate-kept + activate) share one transaction so an
     * interleaved failure cannot leave the customer cartless. Recorded on the operational log; the
     * audit trail records domain state changes and blocked attempts, and this is neither (ADR-008).
     */
    private function switchBack(ProposalInterface $proposal, CartInterface $quote): CartInterface
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();
        try {
            $this->cartSwitcher->switchTo($quote, $proposal->getCustomerId());
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $this->asDomainException($e);
        }

        $this->logger->info(
            'Sales proposal re-enabled: materialized cart switched back to active',
            [
                'proposal_id' => (int)$proposal->getEntityId(),
                'quote_id' => (int)$quote->getId(),
            ]
        );

        return $quote;
    }

    /**
     * Re-enable, vanished cart: build a fresh quote for the still-accepted (or enabled) proposal and relink it.
     *
     * Bolt 007's transaction minus the transition: gates 3-5 (currency, tax-exclusive, salability —
     * status and expiry are first-activation questions, ADR-009), then build, relink, verify, commit.
     * The proposal is already past acceptance, and ADR-008 forbids pretending otherwise, so no status write
     * and no activation event. A failure restores the original (dangling) linkage in memory so the
     * object never claims a link the database does not hold.
     */
    private function rematerialize(ProposalInterface $proposal): CartInterface
    {
        $this->preflight->assertCanRematerialize($proposal);
        $originalQuoteId = $proposal->getMaterializedQuoteId();

        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();
        try {
            $quote = $this->quoteBuilder->buildFor($proposal);
            $proposal->setMaterializedQuoteId((int)$quote->getId());
            $this->proposalRepository->save($proposal);
            $this->totalVerifier->verify($quote, $proposal);
            $this->persistVerifiedTotals($quote);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->onRollback($proposal, $e, $originalQuoteId);

            throw $this->asDomainException($e);
        }

        $this->logger->warning(
            'Sales proposal re-enabled: materialized cart was gone and has been rebuilt',
            [
                'proposal_id' => (int)$proposal->getEntityId(),
                'previous_quote_id' => $originalQuoteId,
                'quote_id' => (int)$quote->getId(),
            ]
        );

        return $quote;
    }

    /**
     * Persist the fee-inclusive totals the verifier just proved, so the stored row says what the
     * verified quote says.
     *
     * The builder's save ran BEFORE the linkage existed, so the persisted totals were collected
     * without the fee segment; the verifier's re-collect then computed the true numbers in memory
     * only. Without this save the quote row would carry a pre-fee base_grand_total until the next
     * save re-collected it — a stale stored total the bolt-008 re-enable switch test caught by
     * asserting byte-identity across a save. The verifier has already collected, so the flag is set
     * and the repository's own collect no-ops: this persists exactly the verified numbers.
     */
    private function persistVerifiedTotals(CartInterface $quote): void
    {
        $this->cartRepository->save($quote);
    }

    /**
     * Restore request-scope hygiene after the database has been rolled back.
     *
     * The rollback undoes the DB but not the in-memory identity map: ProposalRepository::save registered
     * the proposal under its new materialized_quote_id, so a same-request re-read (bolt 008's re-enable)
     * would otherwise see a link the database no longer has — a stale negotiated price surviving a
     * rollback, exactly what ADR-005 prevents. The linkage is restored to its exact pre-attempt value
     * ($restoreQuoteId — null on first activation, the old dangling id on a failed re-materialization)
     * so memory and database agree in both paths; invalidate() closes the private map key the object
     * cannot reach. A demoted proposal is purged the same way (revision 2): the rollback restored its
     * row to enabled, but its map entry still claims accepted — memory must not report a demotion
     * that did not happen. The operational failure is logged; the audit trail is untouched, because
     * nothing was enabled.
     */
    private function onRollback(
        ProposalInterface $proposal,
        \Throwable $cause,
        ?int $restoreQuoteId,
        ?ProposalInterface $demoted = null
    ): void {
        $quoteId = $proposal->getMaterializedQuoteId();
        $proposal->setMaterializedQuoteId($restoreQuoteId);

        if (
            $quoteId !== null
            && $quoteId !== $restoreQuoteId
            && $this->proposalRepository instanceof ProposalRepository
        ) {
            $this->proposalRepository->invalidate($quoteId);
        }

        $demotedQuoteId = $demoted?->getMaterializedQuoteId();
        if ($demotedQuoteId !== null && $this->proposalRepository instanceof ProposalRepository) {
            $this->proposalRepository->invalidate($demotedQuoteId);
        }

        $this->logger->warning(
            'Sales proposal materialization rolled back',
            [
                'proposal_id' => $proposal->getEntityId(),
                'reason' => $cause->getMessage(),
            ]
        );
    }

    /**
     * Normalise whatever failed into the contract's declared exception vocabulary, cause always chained.
     *
     * The three types the MaterializerInterface contract declares pass through untouched; anything else
     * — a CouldNotSaveException, a deadlock, an unexpected framework error — is wrapped as a validation
     * failure so the caller never receives a leaked, unmapped framework exception. A \Throwable that is
     * not an \Exception (a fatal \Error) cannot be chained as a cause and is passed through as null.
     */
    private function asDomainException(\Throwable $e): \Throwable
    {
        if (
            $e instanceof NoSuchEntityException
            || $e instanceof ProposalValidationException
            || $e instanceof InvalidTransitionException
        ) {
            return $e;
        }

        return new ProposalValidationException(
            __('The sales proposal could not be materialized: %1', $e->getMessage()),
            ErrorCode::MATERIALIZATION_FAILED,
            $e instanceof \Exception ? $e : null
        );
    }
}
