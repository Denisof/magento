<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use Vendor\SalesProposal\Model\Actor\ActorResolver;
use Vendor\SalesProposal\Model\CartFocus\ProposalDisabler;
use Vendor\SalesProposal\Model\Event\ProposalCreatedPayload;
use Vendor\SalesProposal\Model\Event\ProposalModificationBlockedPayload;
use Vendor\SalesProposal\Model\Proposal\StateMachine;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposal\Model\Validator\CreateRequestValidator;
use Vendor\SalesProposal\Model\Validator\ItemRequestValidator;
use Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterfaceFactory;
use Vendor\SalesProposalApi\Api\Exception\ProposalStateConflictException;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;
use Vendor\SalesProposalApi\Api\MaterializerInterface;
use Vendor\SalesProposalApi\Api\ProposalManagementInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The use-case layer: it decides which domain operation applies and hands it trustworthy inputs.
 *
 * Thin on purpose. The moment this class computes a total or writes a status, an invariant has escaped
 * its home: money belongs to the repository (ADR-004), status belongs to the state machine (ADR-008),
 * and identity belongs to the ActorResolver (ADR-010). What is left here is validation, mapping, and
 * the draft-only rule.
 *
 * The one event this class dispatches itself is salesproposal_created. Creation is not a transition —
 * draft is the initial state, not the target of a move — so the state machine never fires for it, and
 * before this bolt nothing did: a proposal could be created and leave no audit record at all, a hole in
 * FR-15. It is dispatched AFTER the save, for the same reason the state machine dispatches after commit
 * (ADR-007): an observer must never be told about a proposal it cannot load. This is the only exception;
 * every other event in the module belongs to the state machine, and a second exception must not be added.
 */
class ProposalManagement implements ProposalManagementInterface
{
    /**
     * Composing a proposal is the sales side's job. A customer may view their own and enable one; they
     * may not create proposals (for themselves or, worse, for anybody else), nor open or revoke any.
     */
    private const SALES_PLANE_ACTORS = [
        TransitionContext::ACTOR_ADMIN,
        TransitionContext::ACTOR_INTEGRATION,
    ];

    /**
     * @param ProposalRepositoryInterface $proposalRepository
     * @param ProposalFactory $proposalFactory
     * @param ProposalItemInterfaceFactory $itemFactory
     * @param CreateRequestValidator $createRequestValidator
     * @param ItemRequestValidator $itemRequestValidator
     * @param ActorResolver $actorResolver
     * @param StateMachine $stateMachine
     * @param StoreManagerInterface $storeManager
     * @param ManagerInterface $eventManager
     * @param DateTime $dateTime
     * @param OwnershipValidator $ownershipValidator
     * @param MaterializerInterface $materializer
     * @param ProposalDisabler $proposalDisabler
     */
    public function __construct(
        private ProposalRepositoryInterface $proposalRepository,
        private ProposalFactory $proposalFactory,
        private ProposalItemInterfaceFactory $itemFactory,
        private CreateRequestValidator $createRequestValidator,
        private ItemRequestValidator $itemRequestValidator,
        private ActorResolver $actorResolver,
        private StateMachine $stateMachine,
        private StoreManagerInterface $storeManager,
        private ManagerInterface $eventManager,
        private DateTime $dateTime,
        private OwnershipValidator $ownershipValidator,
        private MaterializerInterface $materializer,
        private ProposalDisabler $proposalDisabler
    ) {
    }

    /**
     * Create a proposal in the draft status, persist it, and announce it.
     *
     * Nothing about money, status or identity comes from the request: the status is the draft literal
     * (creation is not a transition), the creator comes from the authenticated user context, the
     * currency is snapshotted from the store, and the grand total is computed by the repository on save.
     *
     * @inheritDoc
     */
    public function create(ProposalCreateRequestInterface $request): ProposalInterface
    {
        $actor = $this->assertSalesPlane('create a sales proposal');
        $this->createRequestValidator->validate($request);

        $createdBy = $this->actorResolver->createdBy();

        $proposal = $this->proposalFactory->create();
        $proposal->setName($request->getName());
        $proposal->setCustomerId($request->getCustomerId());
        $proposal->setStoreId($request->getStoreId());
        $proposal->setCustomerReference($request->getCustomerReference());
        $proposal->setExpiresAt($request->getExpiresAt());
        $proposal->setFees($request->getFees());
        $proposal->setItems([]);
        $proposal->setStatus(ProposalInterface::STATUS_DRAFT);
        $proposal->setCreatedById($createdBy['id']);
        $proposal->setCreatedByType($createdBy['type']);
        $proposal->setCurrencyCode($this->baseCurrencyOf($request->getStoreId()));

        $saved = $this->proposalRepository->save($proposal);

        $this->eventManager->dispatch(
            ProposalCreatedPayload::EVENT_NAME,
            [
                'payload' => new ProposalCreatedPayload(
                    (int)$saved->getEntityId(),
                    $actor->getActorType(),
                    $actor->getActorId(),
                    $this->nowIso8601(),
                    $saved->getCustomerId()
                ),
            ]
        );

        return $saved;
    }

    /**
     * Add items to a draft proposal, upserting by SKU.
     *
     * Upsert, not append: sending the same SKU twice — in one call or across two — yields ONE line, and
     * the last qty, price and sort order win. Appending a duplicate line instead is what a sales rep
     * would report as a bug, and it would make the grand total silently double-count a correction.
     *
     * @inheritDoc
     */
    public function addItems(int $proposalId, array $items): ProposalInterface
    {
        $this->assertSalesPlane('add items to a sales proposal');

        $proposal = $this->proposalRepository->get($proposalId);
        $this->assertDraft($proposal, 'add items to');
        $this->itemRequestValidator->validate($items);

        $bySku = [];
        foreach ($proposal->getItems() as $existing) {
            $bySku[$existing->getSku()] = $existing;
        }

        foreach ($items as $request) {
            $item = $bySku[$request->getSku()] ?? $this->itemFactory->create();
            $item->setSku($request->getSku());
            $item->setQty($request->getQty());
            $item->setNegotiatedPrice($request->getNegotiatedPrice());
            $item->setSortOrder($request->getSortOrder());
            $bySku[$request->getSku()] = $item;
        }

        $proposal->setItems(array_values($bySku));

        return $this->proposalRepository->save($proposal);
    }

    /**
     * Remove one item from a draft proposal.
     *
     * @inheritDoc
     */
    public function removeItem(int $proposalId, int $itemId): ProposalInterface
    {
        $this->assertSalesPlane('remove items from a sales proposal');

        $proposal = $this->proposalRepository->get($proposalId);
        $this->assertDraft($proposal, 'remove items from');

        $remaining = [];
        $found = false;
        foreach ($proposal->getItems() as $item) {
            if ($item->getItemId() === $itemId) {
                $found = true;
                continue;
            }

            $remaining[] = $item;
        }

        if (!$found) {
            throw new NoSuchEntityException(
                __('Sales proposal "%1" has no item with ID "%2".', $proposalId, $itemId)
            );
        }

        $proposal->setItems($remaining);

        return $this->proposalRepository->save($proposal);
    }

    /**
     * Publish a draft proposal, moving it to the open status.
     *
     * Three lines, and that is the whole point: the status field is not written here, no event is
     * dispatched here, and an InvalidTransitionException is not caught here. Opening an already-open
     * proposal is an error, not a no-op (ADR-008).
     *
     * @inheritDoc
     */
    public function open(int $proposalId): ProposalInterface
    {
        return $this->stateMachine->transition(
            $this->proposalRepository->get($proposalId),
            ProposalInterface::STATUS_OPEN,
            $this->assertSalesPlane('open a sales proposal')
        );
    }

    /**
     * Withdraw a draft or open proposal, moving it to the revoked status.
     *
     * @inheritDoc
     */
    public function revoke(int $proposalId): ProposalInterface
    {
        return $this->stateMachine->transition(
            $this->proposalRepository->get($proposalId),
            ProposalInterface::STATUS_REVOKED,
            $this->assertSalesPlane('revoke a sales proposal')
        );
    }

    /**
     * Enable a proposal on the customer's behalf: first acceptance or a cart switch back.
     *
     * The thin, correct edge over the materializer: the cross-cutting decisions are one-line
     * delegations to their single homes, and everything hard about enabling — eligibility, stock,
     * currency, verification, rollback, demotion of the other enabled proposal, and the re-enable
     * transition — belongs to MaterializerInterface and is deliberately not duplicated here.
     *
     * The order is load-bearing. Ownership refuses FIRST, with the byte-identical 404 a nonexistent
     * proposal produces (OwnershipValidator's oracle-closing rule), so a foreign caller learns nothing
     * — not even that their terms flag was missing. The terms gate is STATUS-CONDITIONAL (revision 2):
     * only a first enablement (an open proposal) constitutes acceptance, so only there is the flag
     * demanded and the moment stamped — BEFORE materialization, outside its transaction (bolt-007
     * design gate: a rolled-back materialization leaves the stamp on a still-open proposal, which is
     * harmless because the next first-enable re-stamps it). On a re-enable the flag is ignored
     * entirely — switching your cart back is not a fresh acceptance, and terms_accepted_at is never
     * overwritten. The materializer's own refusals propagate unwrapped, carrying their error codes to
     * the edge (ADR-011).
     *
     * @inheritDoc
     */
    public function enable(int $proposalId, bool $acceptTerms): ProposalInterface
    {
        $proposal = $this->proposalRepository->get($proposalId);
        $this->ownershipValidator->assertOwnedBy($proposal, $this->assertCustomerPlane('enable a sales proposal'));
        if ($proposal->getStatus() === ProposalInterface::STATUS_OPEN) {
            $this->recordTermsAcceptance($proposal, $acceptTerms);
        }
        $this->materializer->materialize($proposalId);

        return $this->proposalRepository->get($proposalId);
    }

    /**
     * Disable an enabled proposal: park its locked cart and resume normal shopping (FR-17).
     *
     * The same thin edge as enable, mirrored. Ownership refuses first with the oracle-closing 404;
     * the status gate follows, refusing anything not enabled as a CONFLICT (409, ADR-011 — the
     * request was fine, the world had moved) with the refusal written down exactly like every other
     * blocked action (FR-15); the atomic park-and-restore belongs to ProposalDisabler and is
     * delegated whole.
     *
     * @inheritDoc
     */
    public function disable(int $proposalId): ProposalInterface
    {
        $proposal = $this->proposalRepository->get($proposalId);
        $this->ownershipValidator->assertOwnedBy($proposal, $this->assertCustomerPlane('disable a sales proposal'));
        $this->assertEnabled($proposal, 'disable');

        return $this->proposalDisabler->disable($proposal);
    }

    /**
     * Refuse an item mutation on anything that is not a draft.
     *
     * A conflict, not bad input (409, not 400 — ADR-011): the payload was fine, the proposal had simply
     * moved on. That is the difference between "your integration is broken" and "you lost a race".
     *
     * @param string $operation What the caller was trying to do, for the message.
     * @throws ProposalStateConflictException
     */
    /**
     * Refuse a sales-plane operation to anyone who is not on the sales plane, and name the actor.
     *
     * Composing, opening and revoking a proposal belong to the sales side; a customer may only view
     * their own proposals and enable one. ACL on the routes (bolt 005) is the first line of that, but
     * an ACL is a configuration file, and a configuration file is one careless `resource="self"` away
     * from handing a customer the ability to create proposals for other customers or revoke anyone's.
     *
     * So the rule is asserted here as well, in the service that performs the operation, where it holds
     * no matter which route, controller, or future caller reaches it. This is defense in depth, not
     * duplication: the ACL says who may call the endpoint, and this says whose operation it is.
     *
     * @throws AuthorizationException
     */
    private function assertSalesPlane(string $operation): TransitionContext
    {
        $actor = $this->actorResolver->resolve();

        if (in_array($actor->getActorType(), self::SALES_PLANE_ACTORS, true)) {
            return $actor;
        }

        throw new AuthorizationException(
            __('A %1 is not allowed to %2.', $actor->getActorType(), $operation)
        );
    }

    /**
     * Refuse a customer-plane operation to anyone who is not a customer, and name the actor.
     *
     * The mirror of assertSalesPlane, for the one operation that belongs to the customer: enabling is
     * accepting an offer, and an admin or integration must not accept terms on a customer's behalf.
     * The `self` resource on the route already refuses foreign tokens over REST, but a resource
     * attribute is one careless edit away from handing the operation to the wrong plane — so the rule
     * is asserted here too, where it also protects the Hyvä controller (unit 007), which has no
     * webapi.xml. Defense in depth, not duplication.
     *
     * @return int The authenticated customer's id — the identity the ownership check runs against.
     * @throws AuthorizationException
     */
    private function assertCustomerPlane(string $operation): int
    {
        $actor = $this->actorResolver->resolve();

        if ($actor->getActorType() === TransitionContext::ACTOR_CUSTOMER) {
            return (int)$actor->getActorId();
        }

        throw new AuthorizationException(
            __('A %1 is not allowed to %2.', $actor->getActorType(), $operation)
        );
    }

    /**
     * Enforce the explicit terms gate and stamp the acceptance moment (FR-6).
     *
     * Enabling constitutes acceptance of the terms and conditions, so the flag must be literally true
     * — an absent flag deserializes to false and is refused identically. The refusal writes nothing:
     * no timestamp, no status change, and the materializer is never reached. On acceptance the moment
     * is stamped and saved BEFORE materialization, deliberately outside the materializer's transaction
     * (bolt-007 design gate, candidate 2): the contract carries no accept_terms, so the stamp cannot
     * share that boundary, and a stamp left by a rolled-back materialization is harmless — the next
     * enable re-stamps it.
     *
     * @throws ProposalValidationException When the terms are not explicitly accepted.
     * @throws \Magento\Framework\Exception\CouldNotSaveException When the stamp cannot be persisted.
     */
    private function recordTermsAcceptance(ProposalInterface $proposal, bool $acceptTerms): void
    {
        if (!$acceptTerms) {
            throw new ProposalValidationException(
                __(
                    'Enabling sales proposal "%1" constitutes acceptance of its terms and conditions: '
                    . 'accept_terms must be true.',
                    (int)$proposal->getEntityId()
                ),
                ErrorCode::TERMS_NOT_ACCEPTED
            );
        }

        $proposal->setTermsAcceptedAt((string)$this->dateTime->gmtDate());
        $this->proposalRepository->save($proposal);
    }

    /**
     * Refuse to change a proposal that is no longer a draft, and write the refusal down.
     *
     * Immutability begins at `open`: once the offer has been sent to the customer, its contents are
     * fixed. That is the whole point of the module, and the reason the required POST .../items endpoint
     * is not a contradiction.
     *
     * @throws ProposalStateConflictException
     */
    private function assertDraft(ProposalInterface $proposal, string $operation): void
    {
        if ($proposal->getStatus() === ProposalInterface::STATUS_DRAFT) {
            return;
        }

        // A refused change is an audited event, not just an exception. "Who tried to add a line after
        // the customer had already been sent the offer?" is precisely the question the audit trail
        // exists to answer, and the project rule is unambiguous: every blocked action is logged with
        // who, what, when, IP and result. There is no quote here — nothing has been materialized — so
        // the payload carries a null quote id and names the proposal instead.
        $actor = $this->actorResolver->resolve();
        $this->eventManager->dispatch(
            ProposalModificationBlockedPayload::EVENT_NAME,
            [
                'payload' => new ProposalModificationBlockedPayload(
                    (int)$proposal->getEntityId(),
                    $actor->getActorType(),
                    $actor->getActorId(),
                    $this->nowIso8601(),
                    null,
                    $operation
                ),
            ]
        );

        throw new ProposalStateConflictException(
            __(
                'You cannot %1 sales proposal "%2" because it is %3, not a draft.',
                $operation,
                (int)$proposal->getEntityId(),
                $proposal->getStatus()
            ),
            ErrorCode::PROPOSAL_NOT_DRAFT
        );
    }

    /**
     * Refuse to disable a proposal that is not enabled, and write the refusal down.
     *
     * The exact mirror of assertDraft: a conflict, not bad input (409, ADR-011) — the payload was
     * fine, the proposal had simply moved on (already parked, already ordered, never enabled). The
     * refusal is an audited event (FR-15): "who tried to park a proposal that was not in their cart?"
     * is a question the trail must answer. The payload carries the kept quote id when there is one.
     *
     * @throws ProposalStateConflictException
     */
    private function assertEnabled(ProposalInterface $proposal, string $operation): void
    {
        if ($proposal->getStatus() === ProposalInterface::STATUS_ENABLED) {
            return;
        }

        $actor = $this->actorResolver->resolve();
        $this->eventManager->dispatch(
            ProposalModificationBlockedPayload::EVENT_NAME,
            [
                'payload' => new ProposalModificationBlockedPayload(
                    (int)$proposal->getEntityId(),
                    $actor->getActorType(),
                    $actor->getActorId(),
                    $this->nowIso8601(),
                    $proposal->getMaterializedQuoteId(),
                    $operation
                ),
            ]
        );

        throw new ProposalStateConflictException(
            __(
                'You cannot %1 sales proposal "%2" because it is %3, not enabled.',
                $operation,
                (int)$proposal->getEntityId(),
                $proposal->getStatus()
            ),
            ErrorCode::PROPOSAL_NOT_ENABLED
        );
    }

    /**
     * Snapshot the store's base currency (CP1-D): read from the store, never from the client.
     *
     * @throws NoSuchEntityException When the store disappeared between validation and creation.
     */
    private function baseCurrencyOf(int $storeId): string
    {
        return (string)$this->storeManager->getStore($storeId)->getBaseCurrencyCode();
    }

    /**
     * Get the current moment as ISO 8601 UTC, from Magento's clock.
     */
    private function nowIso8601(): string
    {
        return (new \DateTimeImmutable((string)$this->dateTime->gmtDate(), new \DateTimeZone('UTC')))
            ->format(\DateTimeInterface::ATOM);
    }
}
