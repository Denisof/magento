<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api;

use Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * Behavioural contract of the proposal aggregate: the commands that drive its lifecycle.
 *
 * Two rules are encoded in these signatures and must survive every future change:
 *
 * 1. **The input is never the aggregate** (ADR-004). Creation and item mutation take dedicated
 *    request contracts carrying only client-settable fields, so status, totals, linkage and the
 *    creator identity are not addressable from a request body.
 * 2. **The actor is not a parameter** (ADR-010). No method here accepts a TransitionContext, an
 *    actor id or an actor type. Identity is resolved inside the implementation from the
 *    authenticated user context; an argument is something a controller can fill from a request
 *    body, and an actor that cannot be passed cannot be forged. The moment a
 *    `?TransitionContext $actor = null` appears on any method below, the audit trail's "who"
 *    becomes client-supplied and ADR-010 is void.
 *
 * There is deliberately no $customerId on this interface either — the customer-plane reads that need
 * one live on ProposalQueryInterface, so that rule 2 stays visible here rather than diluted.
 *
 * Status itself is written exclusively by the domain state machine behind this service.
 *
 * The @return annotations restate the native types on purpose: Magento's TypeProcessor reads the
 * docblock, not the signature, when it builds the REST schema, and a public method without one makes
 * the webapi config fail to compile. See Data\FeeInterface for the full note.
 *
 * @api
 */
interface ProposalManagementInterface
{
    /**
     * Create a proposal in the draft status and announce it.
     *
     * @param \Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestInterface $request
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalInterface
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalValidationException When the request is invalid.
     * @throws \Magento\Framework\Exception\AuthorizationException When the caller's identity is unresolvable.
     * @throws \Magento\Framework\Exception\CouldNotSaveException When persistence fails.
     */
    public function create(ProposalCreateRequestInterface $request): ProposalInterface;

    /**
     * Add items to a draft proposal, upserting by SKU, and recompute its grand total.
     *
     * @param int $proposalId
     * @param \Vendor\SalesProposalApi\Api\Data\ProposalItemRequestInterface[] $items
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalInterface
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no proposal has that identifier.
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalValidationException When an item is invalid.
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalStateConflictException When the proposal is not a draft.
     */
    public function addItems(int $proposalId, array $items): ProposalInterface;

    /**
     * Remove an item from a draft proposal and recompute its grand total.
     *
     * @param int $proposalId
     * @param int $itemId
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalInterface
     * @throws \Magento\Framework\Exception\NoSuchEntityException When the proposal or the item does not exist.
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalStateConflictException When the proposal is not a draft.
     */
    public function removeItem(int $proposalId, int $itemId): ProposalInterface;

    /**
     * Publish a draft proposal to its customer, moving it to the open status.
     *
     * @param int $proposalId
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalInterface
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no proposal has that identifier.
     * @throws \Magento\Framework\Exception\AuthorizationException When the caller's identity is unresolvable.
     * @throws \Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException When the proposal is not a draft.
     */
    public function open(int $proposalId): ProposalInterface;

    /**
     * Withdraw a draft or open proposal, moving it to the revoked status.
     *
     * @param int $proposalId
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalInterface
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no proposal has that identifier.
     * @throws \Magento\Framework\Exception\AuthorizationException When the caller's identity is unresolvable.
     * @throws \Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException When the status forbids revocation.
     */
    public function revoke(int $proposalId): ProposalInterface;

    /**
     * Enable a proposal for the customer: make its materialized cart their active cart.
     *
     * First enablement (an open proposal) constitutes acceptance of the terms and conditions:
     * $acceptTerms must be true, otherwise a ProposalValidationException with the error code
     * "terms_not_accepted" is thrown and nothing is changed; on acceptance the moment is stamped
     * once, permanently. Re-enabling an accepted proposal is a cart switch, not a fresh acceptance:
     * $acceptTerms is ignored and the recorded acceptance moment is never overwritten. Either path
     * demotes the customer's other enabled proposal to accepted first — a customer has at most one
     * enabled proposal. Enabling an already-enabled proposal is an idempotent no-op.
     *
     * @param int $proposalId
     * @param bool $acceptTerms Explicit terms acceptance; required (true) only for first enablement.
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalInterface
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no proposal has that identifier.
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalValidationException When terms are not accepted.
     * @throws \Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException When the proposal cannot be enabled.
     */
    public function enable(int $proposalId, bool $acceptTerms): ProposalInterface;

    /**
     * Disable an enabled proposal: park its cart and resume normal shopping (FR-17).
     *
     * The proposal moves enabled -> accepted (it stays a binding, re-enable-able offer); its
     * materialized cart is deactivated and kept, still locked; the customer's most recent ordinary
     * kept cart is restored as the active cart, or a fresh empty one is created when none survives.
     * Disabling never implicitly re-enables another proposal.
     *
     * @param int $proposalId
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalInterface The updated proposal.
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no proposal of the caller has that identifier.
     * @throws \Magento\Framework\Exception\AuthorizationException When the caller is not on the customer plane.
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalStateConflictException When the proposal is not
     *         enabled (error code "proposal_not_enabled" — the world moved; re-read and retry).
     */
    public function disable(int $proposalId): ProposalInterface;
}
