<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api;

use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;

/**
 * Behavioural contract of the proposal aggregate: the commands that drive its lifecycle.
 *
 * Every operation here is validated against the proposal's current status; status itself is written
 * exclusively by the domain state machine behind this service.
 *
 * @api
 */
interface ProposalManagementInterface
{
    /**
     * Create a proposal in the draft status.
     *
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalValidationException When the proposal is invalid.
     * @throws \Magento\Framework\Exception\CouldNotSaveException When persistence fails.
     */
    public function create(ProposalInterface $proposal): ProposalInterface;

    /**
     * Add items to a draft proposal and recompute its grand total.
     *
     * @param ProposalItemInterface[] $items
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no proposal has that identifier.
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalValidationException When an item is invalid.
     * @throws \Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException When the proposal is not a draft.
     */
    public function addItems(int $proposalId, array $items): ProposalInterface;

    /**
     * Remove an item from a draft proposal and recompute its grand total.
     *
     * @throws \Magento\Framework\Exception\NoSuchEntityException When the proposal or the item does not exist.
     * @throws \Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException When the proposal is not a draft.
     */
    public function removeItem(int $proposalId, int $itemId): ProposalInterface;

    /**
     * Publish a draft proposal to its customer, moving it to the open status.
     *
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no proposal has that identifier.
     * @throws \Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException When the proposal is not a draft.
     */
    public function open(int $proposalId): ProposalInterface;

    /**
     * Withdraw a draft or open proposal, moving it to the revoked status.
     *
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no proposal has that identifier.
     * @throws \Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException When the status forbids revocation.
     */
    public function revoke(int $proposalId): ProposalInterface;

    /**
     * Accept an open proposal on the customer's behalf and activate it.
     *
     * Enabling a proposal constitutes acceptance of the terms and conditions: $acceptTerms must be
     * true, otherwise a ProposalValidationException with the error code "terms_not_accepted" is
     * thrown and nothing is changed. On acceptance the terms acceptance moment is stamped on the
     * aggregate and materialization is delegated to MaterializerInterface, which builds the native
     * quote; the proposal then moves to the activated status.
     *
     * @param bool $acceptTerms Explicit terms and conditions acceptance; must be true.
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no proposal has that identifier.
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalValidationException When terms are not accepted.
     * @throws \Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException When the proposal is not open.
     */
    public function enable(int $proposalId, bool $acceptTerms): ProposalInterface;
}
