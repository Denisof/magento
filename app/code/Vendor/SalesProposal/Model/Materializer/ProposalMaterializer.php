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
use Vendor\SalesProposal\Model\ProposalRepository;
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
 * Re-enable (bolt 008, ADR-008): calling materialize() on an ACTIVATED proposal is not an error, it is
 * idempotent convergence. When the materialized cart still exists it is simply switched back to being
 * the customer's active cart — no rebuild, no verification, no state-machine call and no duplicate
 * activation event, because nothing about the aggregate changed. When Magento's own quote cleanup has
 * deleted the cart (CleanExpiredQuotes — ADR-013 says this flow may never assume the cart is there),
 * a fresh quote is re-materialized, relinked and re-verified, still without a transition. Expiry is
 * deliberately NOT re-checked on either path: ExpiryChecker decides expiry only for open proposals
 * (ADR-009) — an accepted offer does not lapse out of its own cart.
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
        private LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function materialize(int $proposalId): CartInterface
    {
        $proposal = $this->proposalRepository->get($proposalId);

        // Revision-2 interim (ADR-015 amendment, substitution rule): the old single `activated`
        // status covered both post-acceptance states, so BOTH converge here for now — bolt 019
        // replaces this wrapping with the real accepted -> enabled transition.
        $postAcceptance = [ProposalInterface::STATUS_ENABLED, ProposalInterface::STATUS_ACCEPTED];
        if (in_array($proposal->getStatus(), $postAcceptance, true)) {
            $quote = $this->loadMaterializedQuote($proposal);

            return $quote !== null
                ? $this->switchBack($proposal, $quote)
                : $this->rematerialize($proposal);
        }

        $this->preflight->assertCanMaterialize($proposal);

        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();
        try {
            $quote = $this->quoteBuilder->buildFor($proposal);
            $proposal->setMaterializedQuoteId((int)$quote->getId());
            $this->proposalRepository->save($proposal);
            $this->totalVerifier->verify($quote, $proposal);
            $this->persistVerifiedTotals($quote);
            $this->stateMachine->transition(
                $proposal,
                ProposalInterface::STATUS_ENABLED,
                $this->actorResolver->resolve()
            );
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->onRollback($proposal, $e, null);

            throw $this->asDomainException($e);
        }

        return $quote;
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
     * cannot reach. The operational failure is logged; the audit trail is untouched, because nothing
     * was enabled.
     */
    private function onRollback(ProposalInterface $proposal, \Throwable $cause, ?int $restoreQuoteId): void
    {
        $quoteId = $proposal->getMaterializedQuoteId();
        $proposal->setMaterializedQuoteId($restoreQuoteId);

        if (
            $quoteId !== null
            && $quoteId !== $restoreQuoteId
            && $this->proposalRepository instanceof ProposalRepository
        ) {
            $this->proposalRepository->invalidate($quoteId);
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
