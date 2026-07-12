<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Expiry;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * Decides whether a proposal's validity has run out. Decides only — it never writes (ADR-009).
 *
 * The stored status is for querying; this predicate is for deciding. Between the instant a proposal
 * expires and the next sweep, the row still says 'open': without this predicate a customer could
 * enable a proposal whose negotiated price the business has already withdrawn, and that price would
 * survive into a locked cart and a real order. Every decision path — the enable pre-check, the guard,
 * the sweep itself — asks this one object, so the two mechanisms can never disagree about the
 * boundary.
 *
 * Pure: no writes, no memoized state, hence nothing for ResetAfterRequestInterface to reset (ADR-005).
 */
class ExpiryChecker
{
    /**
     * @param DateTime $dateTime
     */
    public function __construct(
        private DateTime $dateTime
    ) {
    }

    /**
     * Is this proposal expired in fact, whatever its stored status says?
     *
     * A proposal with no expiry date never expires. A proposal that has already left 'open' — ordered,
     * revoked, or swept to 'expired' — is not expiring now; the question only makes sense for a live
     * offer. The boundary is inclusive: at exactly expires_at, the offer is gone.
     */
    public function isExpired(ProposalInterface $proposal): bool
    {
        $expiresAt = $proposal->getExpiresAt();

        return $proposal->getStatus() === ProposalInterface::STATUS_OPEN
            && $expiresAt !== null
            && $expiresAt <= $this->nowUtc();
    }

    /**
     * Get the current moment as a UTC 'Y-m-d H:i:s' string.
     *
     * expires_at is stored UTC (bolt 002), so this is a string comparison of two UTC values in the
     * same format — identical semantics to the SQL predicate the sweep uses, and index-compatible
     * with it. Never date()/time(), never a store-timezone value: a store on UTC-5 would otherwise
     * consider an offer live for five hours after it died.
     */
    private function nowUtc(): string
    {
        return (string)$this->dateTime->gmtDate();
    }
}
