<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Backpressure;

use Magento\Framework\App\Backpressure\SlidingWindow\RequestLoggerInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Quote\Api\CartManagementInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Backpressure\ProposalLimitConfigManager;
use Vendor\SalesProposal\Model\Backpressure\WebapiRequestTypeExtractor;
use Vendor\SalesProposalApi\Api\ProposalManagementInterface;
use Vendor\SalesProposalApi\Api\ProposalQueryInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The extractor is the one thing that says which routes are ours and to which bucket. The regression
 * it guards against is the worst one — counting a foreign route against the module's limits — so the
 * null cases matter as much as the mapped ones. It never throws, and it disengages when the feature is
 * off or when no request logger is configured.
 */
class WebapiRequestTypeExtractorTest extends TestCase
{
    /**
     * @var ProposalLimitConfigManager&MockObject
     */
    private ProposalLimitConfigManager $config;

    /**
     * @var DeploymentConfig&MockObject
     */
    private DeploymentConfig $deploymentConfig;

    private WebapiRequestTypeExtractor $extractor;

    protected function setUp(): void
    {
        $this->config = $this->createMock(ProposalLimitConfigManager::class);
        $this->deploymentConfig = $this->createMock(DeploymentConfig::class);
        $this->extractor = new WebapiRequestTypeExtractor($this->config, $this->deploymentConfig);
    }

    /**
     * Every mapped service+method resolves to its typeId when the feature is on and a logger exists.
     *
     * @dataProvider mappedRoutes
     */
    public function testMappedRoutesResolveToTheirTypeId(string $service, string $method, string $expected): void
    {
        $this->enabledWithLogger();

        self::assertSame($expected, $this->extractor->extract($service, $method, '/anything'));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function mappedRoutes(): array
    {
        return [
            'create' => [ProposalManagementInterface::class, 'create', 'proposal-create'],
            'open' => [ProposalManagementInterface::class, 'open', 'proposal-open'],
            'addItems' => [ProposalManagementInterface::class, 'addItems', 'proposal-items'],
            'removeItem' => [ProposalManagementInterface::class, 'removeItem', 'proposal-items'],
            'revoke' => [ProposalManagementInterface::class, 'revoke', 'proposal-revoke'],
            'enable' => [ProposalManagementInterface::class, 'enable', 'proposal-enable'],
            'repo get' => [ProposalRepositoryInterface::class, 'get', 'proposal-read'],
            'repo getList' => [ProposalRepositoryInterface::class, 'getList', 'proposal-read'],
            'query getMine' => [ProposalQueryInterface::class, 'getMine', 'proposal-read'],
            'query listMine' => [ProposalQueryInterface::class, 'listMine', 'proposal-read'],
            'query listForCustomer' => [ProposalQueryInterface::class, 'listForCustomer', 'proposal-read'],
        ];
    }

    /**
     * A foreign service is never ours, even one whose method name we also use — the whole shop must not
     * be rate-limited by the module's config.
     */
    public function testForeignServiceReturnsNull(): void
    {
        $this->enabledWithLogger();

        self::assertNull($this->extractor->extract(CartManagementInterface::class, 'placeOrder', '/V1/carts/mine'));
    }

    /**
     * A method we do not map on a service we do map is still not ours (e.g. a future or admin-only
     * method). 'enable' graduated into the map with bolt 009, so the example is a method that stays
     * hypothetical.
     */
    public function testUnmappedMethodOnMappedServiceReturnsNull(): void
    {
        $this->enabledWithLogger();

        self::assertNull($this->extractor->extract(ProposalManagementInterface::class, 'archive', '/x'));
    }

    /**
     * Empty inputs are not a route and must not resolve.
     */
    public function testEmptyInputsReturnNull(): void
    {
        $this->enabledWithLogger();

        self::assertNull($this->extractor->extract('', '', ''));
    }

    /**
     * With the feature disabled, even a mapped route disengages — no context, no enforcement, zero cost.
     */
    public function testDisabledReturnsNullForAMappedRoute(): void
    {
        $this->config->method('isEnforcementEnabled')->willReturn(false);
        $this->deploymentConfig->expects(self::never())->method('get');

        self::assertNull($this->extractor->extract(ProposalManagementInterface::class, 'create', '/x'));
    }

    /**
     * Enabled but no request logger configured (a Redis-less stack): skip silently rather than let core
     * log a fail-open error on every module request.
     */
    public function testNoRequestLoggerReturnsNullEvenWhenEnabled(): void
    {
        $this->config->method('isEnforcementEnabled')->willReturn(true);
        $this->deploymentConfig->method('get')
            ->with(RequestLoggerInterface::CONFIG_PATH_BACKPRESSURE_LOGGER)
            ->willReturn(null);

        self::assertNull($this->extractor->extract(ProposalManagementInterface::class, 'create', '/x'));
    }

    /**
     * A DeploymentConfig read that blows up must not degrade the route: treated as "no logger", returns null.
     */
    public function testDeploymentConfigFailureIsSwallowedToNull(): void
    {
        $this->config->method('isEnforcementEnabled')->willReturn(true);
        $this->deploymentConfig->method('get')->willThrowException(new \RuntimeException('boom'));

        self::assertNull($this->extractor->extract(ProposalManagementInterface::class, 'create', '/x'));
    }

    private function enabledWithLogger(): void
    {
        $this->config->method('isEnforcementEnabled')->willReturn(true);
        $this->deploymentConfig->method('get')
            ->with(RequestLoggerInterface::CONFIG_PATH_BACKPRESSURE_LOGGER)
            ->willReturn('redis');
    }
}
