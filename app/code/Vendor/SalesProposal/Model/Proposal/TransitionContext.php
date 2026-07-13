<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Proposal;

/**
 * Who is moving a proposal, and the facts the resulting event needs.
 *
 * Immutable value object. It exists so that the state machine, the domain events and the audit trail
 * all agree on the actor without any of them reaching for a session, a superglobal or an admin
 * context. The private constructor plus the named constructors below make a half-filled actor
 * unrepresentable: there is no anonymous transition, and the cron's unattended sweep still produces a
 * meaningful audit line because it must name itself as a system process.
 */
final class TransitionContext
{
    /**#@+
     * Actor types. A transition is always attributable to exactly one of them.
     */
    public const ACTOR_ADMIN = 'admin';
    public const ACTOR_INTEGRATION = 'integration';
    public const ACTOR_CUSTOMER = 'customer';
    public const ACTOR_SYSTEM = 'system';
    /**#@-*/

    /**#@+
     * Recognised metadata keys.
     */
    public const META_ORDER_ID = 'order_id';
    public const META_QUOTE_ID = 'quote_id';
    public const META_OPERATION = 'operation';
    public const META_AUTO_DEMOTED = 'auto_demoted';
    public const META_SUPERSEDED_BY_PROPOSAL_ID = 'superseded_by_proposal_id';
    /**#@-*/

    /**
     * @param string $actorType One of the ACTOR_* constants.
     * @param int|string $actorId Admin/customer id, integration name or system process name.
     * @param array<string, mixed> $metadata Facts about the transition, keyed by the META_* constants.
     */
    private function __construct(
        private string $actorType,
        private int|string $actorId,
        private array $metadata
    ) {
    }

    /**
     * A named admin user is performing the transition.
     *
     * @param array<string, mixed> $metadata
     */
    public static function admin(int $adminId, array $metadata = []): self
    {
        return new self(self::ACTOR_ADMIN, $adminId, $metadata);
    }

    /**
     * An integration (an ERP, a PIM, a middleware) is performing the transition.
     *
     * @param array<string, mixed> $metadata
     */
    public static function integration(string $integrationName, array $metadata = []): self
    {
        return new self(self::ACTOR_INTEGRATION, $integrationName, $metadata);
    }

    /**
     * The customer the proposal is addressed to is performing the transition.
     *
     * @param array<string, mixed> $metadata
     */
    public static function customer(int $customerId, array $metadata = []): self
    {
        return new self(self::ACTOR_CUSTOMER, $customerId, $metadata);
    }

    /**
     * An unattended process — the expiration sweep, a consumer — is performing the transition.
     *
     * @param array<string, mixed> $metadata
     */
    public static function system(string $processName, array $metadata = []): self
    {
        return new self(self::ACTOR_SYSTEM, $processName, $metadata);
    }

    /**
     * The same actor, carrying additional transition facts.
     *
     * Immutability preserved: a new context is returned; later keys win on collision. This is how the
     * materializer builds the auto-demotion context from the actor it already resolved — the customer
     * whose enable caused the demotion is the actor of BOTH transitions.
     *
     * @param array<string, mixed> $metadata
     */
    public function withMetadata(array $metadata): self
    {
        return new self($this->actorType, $this->actorId, array_merge($this->metadata, $metadata));
    }

    /**
     * Get the actor type, one of the ACTOR_* constants.
     */
    public function getActorType(): string
    {
        return $this->actorType;
    }

    /**
     * Get the actor identifier, scoped by the actor type.
     */
    public function getActorId(): int|string
    {
        return $this->actorId;
    }

    /**
     * Get every fact carried alongside the actor.
     *
     * @return array<string, mixed>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    /**
     * Get the order this transition is about, when the caller supplied one.
     */
    public function getOrderId(): ?int
    {
        return $this->intMetadata(self::META_ORDER_ID);
    }

    /**
     * Get the quote this transition is about, when the caller supplied one.
     */
    public function getQuoteId(): ?int
    {
        return $this->intMetadata(self::META_QUOTE_ID);
    }

    /**
     * Get the operation a blocked-modification attempt was trying to perform.
     */
    public function getOperation(): ?string
    {
        $operation = $this->metadata[self::META_OPERATION] ?? null;

        return is_scalar($operation) ? (string)$operation : null;
    }

    /**
     * Whether an enabled -> accepted move is an auto-demotion (another proposal is being enabled)
     * rather than an explicit disable. False when the key is absent, so every existing caller keeps
     * meaning "explicit".
     */
    public function isAutoDemoted(): bool
    {
        return ($this->metadata[self::META_AUTO_DEMOTED] ?? false) === true;
    }

    /**
     * Get the proposal whose enablement caused this auto-demotion, when there is one.
     */
    public function getSupersededByProposalId(): ?int
    {
        return $this->intMetadata(self::META_SUPERSEDED_BY_PROPOSAL_ID);
    }

    /**
     * Read one metadata key as an identifier, tolerating the string form a request payload carries.
     */
    private function intMetadata(string $key): ?int
    {
        $value = $this->metadata[$key] ?? null;

        return is_numeric($value) ? (int)$value : null;
    }
}
