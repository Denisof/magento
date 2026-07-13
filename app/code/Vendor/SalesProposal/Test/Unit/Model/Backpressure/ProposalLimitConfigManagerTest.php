<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Backpressure;

use Magento\Framework\App\Backpressure\ContextInterface;
use Magento\Framework\App\Backpressure\SlidingWindow\LimitConfig;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\RuntimeException;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Backpressure\ProposalLimitConfigManager;

/**
 * The module's thresholds: read per identity tier, with the one decision that a limit of 0 or below is
 * "no limit for this tier", never a zero-request lockout. The unknown tier is a loud failure.
 */
class ProposalLimitConfigManagerTest extends TestCase
{
    private const XML_ENABLED = 'sales_proposal/backpressure/enabled';
    private const XML_CUSTOMER = 'sales_proposal/backpressure/customer_limit';
    private const XML_ADMIN = 'sales_proposal/backpressure/admin_limit';
    private const XML_IP = 'sales_proposal/backpressure/ip_limit';
    private const XML_PERIOD = 'sales_proposal/backpressure/period';

    /**
     * @var ScopeConfigInterface&MockObject
     */
    private ScopeConfigInterface $scopeConfig;

    private ProposalLimitConfigManager $manager;

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->manager = new ProposalLimitConfigManager($this->scopeConfig);
    }

    /**
     * A customer's limit comes from the customer field; the period is shared.
     */
    public function testCustomerTierReadsTheCustomerLimit(): void
    {
        $this->stubValues([self::XML_CUSTOMER => '25', self::XML_PERIOD => '3600']);

        $limit = $this->manager->readLimit($this->context(ContextInterface::IDENTITY_TYPE_CUSTOMER));

        self::assertInstanceOf(LimitConfig::class, $limit);
        self::assertSame(25, $limit->getLimit());
        self::assertSame(3600, $limit->getPeriod());
    }

    /**
     * An admin's limit comes from the admin field — a separate budget from the customer's.
     */
    public function testAdminTierReadsTheAdminLimit(): void
    {
        $this->stubValues([self::XML_ADMIN => '40', self::XML_PERIOD => '60']);

        $limit = $this->manager->readLimit($this->context(ContextInterface::IDENTITY_TYPE_ADMIN));

        self::assertSame(40, $limit->getLimit());
        self::assertSame(60, $limit->getPeriod());
    }

    /**
     * A token-less integration or guest is on the IP tier and reads the IP field.
     */
    public function testIpTierReadsTheIpLimit(): void
    {
        $this->stubValues([self::XML_IP => '10', self::XML_PERIOD => '60']);

        $limit = $this->manager->readLimit($this->context(ContextInterface::IDENTITY_TYPE_IP));

        self::assertSame(10, $limit->getLimit());
    }

    /**
     * A limit of 0 becomes effectively unlimited — the safe reading of "off", never a lockout.
     */
    public function testZeroLimitNormalizesToUnlimited(): void
    {
        $this->stubValues([self::XML_CUSTOMER => '0', self::XML_PERIOD => '3600']);

        $limit = $this->manager->readLimit($this->context(ContextInterface::IDENTITY_TYPE_CUSTOMER));

        self::assertSame(PHP_INT_MAX, $limit->getLimit());
    }

    /**
     * A negative limit is a misconfiguration and is read the same forgiving way: unlimited, not below.
     */
    public function testNegativeLimitNormalizesToUnlimited(): void
    {
        $this->stubValues([self::XML_IP => '-5', self::XML_PERIOD => '60']);

        $limit = $this->manager->readLimit($this->context(ContextInterface::IDENTITY_TYPE_IP));

        self::assertSame(PHP_INT_MAX, $limit->getLimit());
    }

    /**
     * An identity tier core does not define is a loud RuntimeException, never a silent zero.
     */
    public function testUnknownTierThrows(): void
    {
        $this->expectException(RuntimeException::class);

        $this->manager->readLimit($this->context(999));
    }

    /**
     * The enabled flag is read as a store-scoped flag.
     */
    public function testEnforcementEnabledReadsTheFlag(): void
    {
        $this->scopeConfig->method('isSetFlag')
            ->with(self::XML_ENABLED, ScopeInterface::SCOPE_STORE)
            ->willReturn(true);

        self::assertTrue($this->manager->isEnforcementEnabled());
    }

    /**
     * The period is exposed on its own for the Retry-After math, which needs no context.
     */
    public function testGetPeriodReadsTheConfiguredWindow(): void
    {
        $this->stubValues([self::XML_PERIOD => '86400']);

        self::assertSame(86400, $this->manager->getPeriod());
    }

    /**
     * @param array<string, string> $map path => value
     */
    private function stubValues(array $map): void
    {
        $this->scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path): ?string => $map[$path] ?? null
        );
    }

    /**
     * @return ContextInterface&MockObject
     */
    private function context(int $identityType): ContextInterface
    {
        $context = $this->createMock(ContextInterface::class);
        $context->method('getIdentityType')->willReturn($identityType);

        return $context;
    }
}
