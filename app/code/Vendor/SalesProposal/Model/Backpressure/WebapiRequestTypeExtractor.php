<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Backpressure;

use Magento\Framework\App\Backpressure\SlidingWindow\RequestLoggerInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Webapi\Backpressure\BackpressureRequestTypeExtractorInterface;
use Vendor\SalesProposalApi\Api\ProposalManagementInterface;
use Vendor\SalesProposalApi\Api\ProposalQueryInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The one thing core cannot know: which of the REST routes belong to this module, and to which bucket.
 *
 * Registered into core's {@see \Magento\Framework\Webapi\Backpressure\CompositeRequestTypeExtractor}.
 * Returns a stable typeId for a module service+method pair, and null for everything else — so no
 * foreign route is ever counted against the module's limits (the worst possible regression). Never
 * throws: a thrown extractor would degrade non-module routes, and fail-open is the module's contract.
 *
 * Two extra gates beyond the route map, both of which turn enforcement off by returning null:
 *  - the admin flag (sales_proposal/backpressure/enabled): off ⟹ no context, zero cost;
 *  - a configured request logger: on a Redis-less stack no backpressure logger is configured, so core
 *    would otherwise write one operational-log error per module request while never actually limiting.
 *    Returning null there makes such stacks a silent no-op instead of a log flood. ("redis" is the
 *    only request logger a stock 2.4.7 install ships; the check is "is one configured at all".)
 */
class WebapiRequestTypeExtractor implements BackpressureRequestTypeExtractorInterface
{
    /**
     * [service FQCN][method] => typeId. The extractor's whole knowledge; additive as routes land.
     *
     * @var array<class-string, array<string, string>>
     */
    private const ROUTE_MAP = [
        ProposalManagementInterface::class => [
            'create' => ProposalLimitConfigManager::REQUEST_TYPE_CREATE,
            'open' => ProposalLimitConfigManager::REQUEST_TYPE_OPEN,
            'addItems' => ProposalLimitConfigManager::REQUEST_TYPE_ITEMS,
            'removeItem' => ProposalLimitConfigManager::REQUEST_TYPE_ITEMS,
            'revoke' => ProposalLimitConfigManager::REQUEST_TYPE_REVOKE,
            'enable' => ProposalLimitConfigManager::REQUEST_TYPE_ENABLE,
            'disable' => ProposalLimitConfigManager::REQUEST_TYPE_DISABLE,
        ],
        ProposalRepositoryInterface::class => [
            'get' => ProposalLimitConfigManager::REQUEST_TYPE_READ,
            'getList' => ProposalLimitConfigManager::REQUEST_TYPE_READ,
        ],
        ProposalQueryInterface::class => [
            'getMine' => ProposalLimitConfigManager::REQUEST_TYPE_READ,
            'listMine' => ProposalLimitConfigManager::REQUEST_TYPE_READ,
            'listForCustomer' => ProposalLimitConfigManager::REQUEST_TYPE_READ,
        ],
    ];

    /**
     * @param ProposalLimitConfigManager $config
     * @param DeploymentConfig $deploymentConfig
     */
    public function __construct(
        private readonly ProposalLimitConfigManager $config,
        private readonly DeploymentConfig $deploymentConfig
    ) {
    }

    /**
     * @inheritDoc
     */
    public function extract(string $service, string $method, string $endpoint): ?string
    {
        if (!isset(self::ROUTE_MAP[$service][$method])) {
            return null;
        }

        if (!$this->config->isEnforcementEnabled() || !$this->hasRequestLogger()) {
            return null;
        }

        return self::ROUTE_MAP[$service][$method];
    }

    /**
     * Whether a backpressure request logger is configured; without one, core cannot count, so we skip.
     */
    private function hasRequestLogger(): bool
    {
        try {
            $type = (string)$this->deploymentConfig->get(
                RequestLoggerInterface::CONFIG_PATH_BACKPRESSURE_LOGGER
            );
        } catch (\Throwable) {
            return false;
        }

        return $type !== '';
    }
}
