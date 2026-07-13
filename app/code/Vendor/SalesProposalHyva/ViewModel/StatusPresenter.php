<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\ViewModel;

use IntlDateFormatter;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * Presents a proposal's lifecycle status and expiry for the storefront.
 *
 * The single source of the status a customer sees is the effective_status extension attribute (and the
 * is_expired flag), never the stored getStatus() field: an open proposal past its expires_at reads
 * 'open' in the column until the sweep runs, but must render as "Expired" (ADR-009, FR-10). Every badge
 * class returned here is a complete literal string held in one map so Tailwind's scanner (backed by the
 * @source inline safelist in tailwind-source.css) never purges it — classes are never built by
 * concatenation of dynamic fragments.
 */
class StatusPresenter implements ArgumentInterface
{
    /**
     * Complete, purge-safe Tailwind badge class strings keyed by effective status.
     */
    private const BADGE_CLASSES = [
        ProposalInterface::STATUS_DRAFT =>
            'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium bg-gray-100 text-gray-800',
        ProposalInterface::STATUS_OPEN =>
            'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium bg-green-100 text-green-800',
        ProposalInterface::STATUS_ENABLED =>
            'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium bg-blue-100 text-blue-800',
        ProposalInterface::STATUS_ACCEPTED =>
            'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium bg-sky-100 text-sky-800',
        ProposalInterface::STATUS_ORDERED =>
            'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium bg-indigo-100 text-indigo-800',
        ProposalInterface::STATUS_REVOKED =>
            'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium bg-yellow-100 text-yellow-800',
        ProposalInterface::STATUS_EXPIRED =>
            'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium bg-red-100 text-red-800',
    ];

    /**
     * Safe default badge for a status the map does not know.
     */
    private const DEFAULT_BADGE_CLASSES =
        'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium bg-gray-100 text-gray-800';

    /**
     * @param TimezoneInterface $timezone
     */
    public function __construct(
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * Resolve the status the customer should see, from the extension attribute and never getStatus().
     *
     * @param ProposalInterface $proposal
     * @return string One of the ProposalInterface::STATUS_* constants, or '' when not projected.
     */
    public function getEffectiveStatus(ProposalInterface $proposal): string
    {
        $extension = $proposal->getExtensionAttributes();

        return $extension !== null ? (string) $extension->getEffectiveStatus() : '';
    }

    /**
     * Whether the proposal is expired in fact, per the projected is_expired flag.
     *
     * @param ProposalInterface $proposal
     * @return bool
     */
    public function isExpired(ProposalInterface $proposal): bool
    {
        $extension = $proposal->getExtensionAttributes();

        return $extension !== null && (bool) $extension->getIsExpired();
    }

    /**
     * Human-readable, translatable label for a proposal's effective status.
     *
     * @param ProposalInterface $proposal
     * @return Phrase
     */
    public function getLabel(ProposalInterface $proposal): Phrase
    {
        return match ($this->getEffectiveStatus($proposal)) {
            ProposalInterface::STATUS_DRAFT => __('Draft'),
            ProposalInterface::STATUS_OPEN => __('Open'),
            ProposalInterface::STATUS_ENABLED => __('In your cart'),
            ProposalInterface::STATUS_ACCEPTED => __('Accepted'),
            ProposalInterface::STATUS_ORDERED => __('Ordered'),
            ProposalInterface::STATUS_REVOKED => __('Revoked'),
            ProposalInterface::STATUS_EXPIRED => __('Expired'),
            default => __('Unknown'),
        };
    }

    /**
     * Complete literal Tailwind badge class string for a proposal's effective status.
     *
     * @param ProposalInterface $proposal
     * @return string
     */
    public function getBadgeClasses(ProposalInterface $proposal): string
    {
        return self::BADGE_CLASSES[$this->getEffectiveStatus($proposal)] ?? self::DEFAULT_BADGE_CLASSES;
    }

    /**
     * The proposal's expiry moment rendered in the store timezone, or null when it never expires.
     *
     * The stored value is a UTC 'Y-m-d H:i:s' instant; it is converted to the configured scope timezone
     * before formatting. No JavaScript countdown is emitted — is_expired is the source of truth for the
     * expired state.
     *
     * @param ProposalInterface $proposal
     * @return string|null
     */
    public function getFormattedExpiry(ProposalInterface $proposal): ?string
    {
        $expiresAt = $proposal->getExpiresAt();
        if ($expiresAt === null || $expiresAt === '') {
            return null;
        }

        $utc = new \DateTime($expiresAt, new \DateTimeZone('UTC'));

        return $this->timezone->formatDateTime(
            $utc,
            IntlDateFormatter::MEDIUM,
            IntlDateFormatter::SHORT
        );
    }

    /**
     * The moment the customer accepted the terms, in the store timezone — the line the switch form
     * shows INSTEAD of a second checkbox (revision 2: switching carts is not a fresh acceptance).
     *
     * @param ProposalInterface $proposal
     * @return string|null Null before first acceptance.
     */
    public function getFormattedTermsAcceptedAt(ProposalInterface $proposal): ?string
    {
        $acceptedAt = $proposal->getTermsAcceptedAt();
        if ($acceptedAt === null || $acceptedAt === '') {
            return null;
        }

        $utc = new \DateTime($acceptedAt, new \DateTimeZone('UTC'));

        return $this->timezone->formatDateTime(
            $utc,
            IntlDateFormatter::MEDIUM,
            IntlDateFormatter::SHORT
        );
    }
}
