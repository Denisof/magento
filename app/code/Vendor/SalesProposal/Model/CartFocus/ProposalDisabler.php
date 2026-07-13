<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\CartFocus;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Actor\ActorResolver;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Model\Materializer\CartSwitcher;
use Vendor\SalesProposal\Model\Proposal\StateMachine;
use Vendor\SalesProposal\Model\ProposalRepository;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\Exception\ProposalStateConflictException;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Lets a customer leave a locked proposal cart and resume normal shopping (FR-17).
 *
 * The mirror coordinator of ProposalMaterializer: disable is not materialization, so it does not live
 * there — but it owns its ORDER and TRANSACTION the same way. One transaction covers the transition
 * (enabled -> accepted, dispatching salesproposal_disabled with the explicit-disable marker), the
 * parking of the materialized cart (deactivated, KEPT, linkage untouched — still locked, ADR-015 as
 * amended), and the restore of the customer's most recent ordinary kept cart (CartSwitcher's inverse
 * move). Any throw rolls all three back: the customer is never left cartless, and the proposal is
 * still enabled.
 *
 * The parked cart may already be gone — Magento's CleanExpiredQuotes deletes old quotes on a schedule
 * (ADR-013: this flow may never assume the cart is there). That is not an error on disable: there is
 * simply nothing to park, and the restore still runs.
 *
 * The status gate (only `enabled` may be disabled) is deliberately NOT here: the state machine's
 * matrix already refuses accepted -> accepted and ordered -> accepted, and the service layer owns the
 * customer-facing refusal with its error code and blocked-action audit. This class assumes a
 * well-formed request and concentrates on atomicity.
 */
class ProposalDisabler
{
    /**
     * @param StateMachine $stateMachine
     * @param CartSwitcher $cartSwitcher
     * @param CartRepositoryInterface $cartRepository
     * @param ResourceConnection $resourceConnection
     * @param ActorResolver $actorResolver
     * @param ProposalRepositoryInterface $proposalRepository
     * @param LoggerInterface $logger
     */
    public function __construct(
        private StateMachine $stateMachine,
        private CartSwitcher $cartSwitcher,
        private CartRepositoryInterface $cartRepository,
        private ResourceConnection $resourceConnection,
        private ActorResolver $actorResolver,
        private ProposalRepositoryInterface $proposalRepository,
        private LoggerInterface $logger
    ) {
    }

    /**
     * Park the proposal's cart and give the customer back an ordinary one, atomically.
     *
     * Order inside the transaction: transition first (the machine validates enabled -> accepted from
     * the STORED status, so a stale in-memory object cannot sneak a double-disable through), then park,
     * then restore. The salesproposal_disabled dispatch happens inside the transaction — the same
     * bounded ADR-007 deviation the materializer already carries; atomicity of "never cartless" wins.
     *
     * @throws InvalidTransitionException When the stored status is not enabled (raced by another call).
     * @throws \Magento\Framework\Exception\CouldNotSaveException When persistence fails; rolled back.
     */
    public function disable(ProposalInterface $proposal): ProposalInterface
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();
        try {
            $saved = $this->stateMachine->transition(
                $proposal,
                ProposalInterface::STATUS_ACCEPTED,
                $this->actorResolver->resolve()
            );
            $this->parkMaterializedCart($proposal);
            $this->cartSwitcher->resumeOrdinaryCart($proposal->getCustomerId());
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->onRollback($proposal, $e);

            throw $this->asDomainException($e);
        }

        return $saved;
    }

    /**
     * Deactivate the kept materialized cart; a vanished cart means there is nothing to park.
     *
     * The cart stays linked and therefore locked (ADR-015 as amended) — parking changes cart FOCUS,
     * never the offer. An already-inactive cart (impossible for an enabled proposal by construction,
     * converged rather than trusted) is left alone.
     */
    private function parkMaterializedCart(ProposalInterface $proposal): void
    {
        $quoteId = $proposal->getMaterializedQuoteId();
        if ($quoteId === null) {
            return;
        }

        try {
            $quote = $this->cartRepository->get($quoteId);
        } catch (NoSuchEntityException) {
            return;
        }

        if (!$quote->getIsActive()) {
            return;
        }

        $quote->setIsActive(false);
        $this->cartRepository->save($quote);
    }

    /**
     * Restore request-scope hygiene after the database has been rolled back (ADR-005).
     *
     * The rollback undid the status write, but the identity map still holds the aggregate claiming
     * `accepted`. Purging it by its materialized quote id forces the next read back to the database,
     * which still says `enabled` — memory must not report a disable that did not happen.
     */
    private function onRollback(ProposalInterface $proposal, \Throwable $cause): void
    {
        $quoteId = $proposal->getMaterializedQuoteId();
        if ($quoteId !== null && $this->proposalRepository instanceof ProposalRepository) {
            $this->proposalRepository->invalidate($quoteId);
        }

        $this->logger->warning(
            'Sales proposal disable rolled back',
            [
                'proposal_id' => (int)$proposal->getEntityId(),
                'reason' => $cause->getMessage(),
            ]
        );
    }

    /**
     * Normalise whatever failed into the contract's declared exception vocabulary, cause chained.
     *
     * Domain types pass through untouched; an unexpected infrastructure failure is wrapped as a state
     * conflict carrying DISABLE_FAILED so the caller receives a typed, coded answer rather than a
     * leaked framework exception. A \Throwable that is not an \Exception cannot be chained and is
     * passed as a null cause.
     */
    private function asDomainException(\Throwable $e): \Throwable
    {
        if (
            $e instanceof NoSuchEntityException
            || $e instanceof ProposalValidationException
            || $e instanceof ProposalStateConflictException
            || $e instanceof InvalidTransitionException
        ) {
            return $e;
        }

        return new ProposalStateConflictException(
            __('The sales proposal could not be disabled: %1', $e->getMessage()),
            ErrorCode::DISABLE_FAILED,
            $e instanceof \Exception ? $e : null
        );
    }
}
