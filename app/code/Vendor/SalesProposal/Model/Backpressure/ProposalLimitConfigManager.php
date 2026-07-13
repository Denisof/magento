<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Backpressure;

use Magento\Framework\App\Backpressure\ContextInterface;
use Magento\Framework\App\Backpressure\SlidingWindow\LimitConfig;
use Magento\Framework\App\Backpressure\SlidingWindow\LimitConfigManagerInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\RuntimeException;
use Magento\Store\Model\ScopeInterface;

/**
 * The module's thresholds, read from its own system.xml, handed to core's sliding-window enforcer.
 *
 * Registered as one of core's per-typeId entries in CompositeLimitConfigManager (one wiring item per
 * typeId, all pointing here). The limit varies by identity *tier*; the
 * bucket is keyed by *identity* in core's Redis logger, so tuning a tier's number never lets one
 * caller spend another's budget. Mirrors core's OrderLimitConfigManager, with two module decisions:
 *
 *  - a tier limit <= 0 resolves to effectively unlimited (never zero-budget lockout), so a
 *    misconfigured or "off" value can never deny a correctly configured route;
 *  - the three tiers are configured independently (customer / admin / ip) rather than folding admin
 *    and customer together, because a negotiating admin and a self-service customer have different
 *    legitimate call rates.
 */
class ProposalLimitConfigManager implements LimitConfigManagerInterface
{
    /**
     * typeId for proposal creation (POST /V1/sales-proposals).
     */
    public const REQUEST_TYPE_CREATE = 'proposal-create';

    /**
     * typeId for publishing a drafted proposal (POST …/:id/open).
     */
    public const REQUEST_TYPE_OPEN = 'proposal-open';

    /**
     * typeId shared by the item add/remove workflow (POST/DELETE …/items[/:itemId]).
     */
    public const REQUEST_TYPE_ITEMS = 'proposal-items';

    /**
     * typeId for revoking a proposal (DELETE /V1/sales-proposals/:id).
     */
    public const REQUEST_TYPE_REVOKE = 'proposal-revoke';

    /**
     * typeId shared by every read, on both planes (the identity tier still isolates them in Redis).
     */
    public const REQUEST_TYPE_READ = 'proposal-read';

    /**
     * typeId for the customer enable route (POST …/mine/:id/enable) — bolt 009. Its own bucket, per
     * the system.xml note that a new operation is an additive typeId: enable drives materialization,
     * the most expensive call in the module, and must not share a window with the cheap reads.
     */
    public const REQUEST_TYPE_ENABLE = 'proposal-enable';

    /**
     * typeId for the customer disable route (POST …/mine/:id/disable) — bolt 020, FR-17. Its own
     * bucket for the same reason as enable: disable moves real carts (park + restore inside a
     * transaction) and must not share a window with the cheap reads. Both wiring points are required
     * — this constant in the extractor's map AND the di.xml composite item — or the route is
     * silently unlimited (CP3 expert finding 9).
     */
    public const REQUEST_TYPE_DISABLE = 'proposal-disable';

    private const XML_PATH_ENABLED = 'sales_proposal/backpressure/enabled';
    private const XML_PATH_CUSTOMER_LIMIT = 'sales_proposal/backpressure/customer_limit';
    private const XML_PATH_ADMIN_LIMIT = 'sales_proposal/backpressure/admin_limit';
    private const XML_PATH_IP_LIMIT = 'sales_proposal/backpressure/ip_limit';
    private const XML_PATH_PERIOD = 'sales_proposal/backpressure/period';

    /**
     * @param ScopeConfigInterface $config
     */
    public function __construct(
        private readonly ScopeConfigInterface $config
    ) {
    }

    /**
     * Resolve the limit for the request's identity tier.
     *
     * @param ContextInterface $context
     * @return LimitConfig
     * @throws RuntimeException When the identity tier is one core does not define.
     */
    public function readLimit(ContextInterface $context): LimitConfig
    {
        $limit = match ($context->getIdentityType()) {
            ContextInterface::IDENTITY_TYPE_CUSTOMER => $this->fetchLimit(self::XML_PATH_CUSTOMER_LIMIT),
            ContextInterface::IDENTITY_TYPE_ADMIN => $this->fetchLimit(self::XML_PATH_ADMIN_LIMIT),
            ContextInterface::IDENTITY_TYPE_IP => $this->fetchLimit(self::XML_PATH_IP_LIMIT),
            default => throw new RuntimeException(__('Identity type not found')),
        };

        return new LimitConfig($this->normalize($limit), $this->getPeriod());
    }

    /**
     * Whether rate limiting is engaged for the current store.
     *
     * @return bool
     */
    public function isEnforcementEnabled(): bool
    {
        return $this->config->isSetFlag(self::XML_PATH_ENABLED, ScopeInterface::SCOPE_STORE);
    }

    /**
     * The shared window length in seconds; tier-independent, so the Retry-After math needs no context.
     *
     * @return int
     */
    public function getPeriod(): int
    {
        return (int)$this->config->getValue(self::XML_PATH_PERIOD, ScopeInterface::SCOPE_STORE);
    }

    /**
     * Read a configured tier limit as an int.
     */
    private function fetchLimit(string $path): int
    {
        return (int)$this->config->getValue($path, ScopeInterface::SCOPE_STORE);
    }

    /**
     * A limit <= 0 means "no limit for this tier", never "zero requests allowed".
     *
     * Core rejects when count > limit; a literal 0 would reject request #1 and lock the tier out.
     * PHP_INT_MAX is effectively unlimited — core still increments the counter, but the comparison is
     * never true — which honours "a disabled/0 value must not lock everyone out" without touching core.
     */
    private function normalize(int $limit): int
    {
        return $limit <= 0 ? PHP_INT_MAX : $limit;
    }
}
