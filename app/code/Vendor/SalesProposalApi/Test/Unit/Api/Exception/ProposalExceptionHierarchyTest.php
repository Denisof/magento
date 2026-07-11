<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Test\Unit\Api\Exception;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\Exception\ProposalException;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * The exception hierarchy is load-bearing: the guard throws through plugged core methods whose
 * @throws contracts only permit the LocalizedException family, and every domain throw must carry
 * its cause so the original failure is never lost.
 */
class ProposalExceptionHierarchyTest extends TestCase
{
    /**
     * Every domain exception must stay inside the LocalizedException family.
     *
     * ProposalLockedException in particular is thrown from plugins on core service contracts
     * (CartItemRepositoryInterface, CouponManagementInterface, ...). If it left this family it
     * would break those methods' declared @throws and surface as a 500 instead of a domain error.
     *
     * @dataProvider domainExceptionProvider
     */
    public function testDomainExceptionsBelongToTheLocalizedExceptionFamily(string $class): void
    {
        $exception = new $class(new Phrase('domain failure'));

        $this->assertInstanceOf(ProposalException::class, $exception);
        $this->assertInstanceOf(LocalizedException::class, $exception);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function domainExceptionProvider(): array
    {
        return [
            'base' => [ProposalException::class],
            'invalid transition' => [InvalidTransitionException::class],
            'locked' => [ProposalLockedException::class],
        ];
    }

    /**
     * The cause must always be chained: swallowing it hides the real failure from the audit log.
     *
     * @dataProvider domainExceptionProvider
     */
    public function testDomainExceptionsChainTheirCause(string $class): void
    {
        $cause = new \RuntimeException('the original failure');

        $exception = new $class(new Phrase('domain failure'), $cause);

        $this->assertSame($cause, $exception->getPrevious());
    }

    public function testValidationExceptionExposesItsMachineReadableErrorCode(): void
    {
        $exception = new ProposalValidationException(
            new Phrase('You must accept the terms and conditions to enable this proposal.'),
            'terms_not_accepted'
        );

        $this->assertSame('terms_not_accepted', $exception->getErrorCode());
        $this->assertInstanceOf(ProposalException::class, $exception);
    }

    public function testValidationExceptionChainsItsCauseWhileKeepingTheErrorCode(): void
    {
        $cause = new \InvalidArgumentException('sku not found');

        $exception = new ProposalValidationException(
            new Phrase('The SKU "%1" does not exist.', ['MISSING-SKU']),
            'unknown_sku',
            $cause
        );

        $this->assertSame($cause, $exception->getPrevious());
        $this->assertSame('unknown_sku', $exception->getErrorCode());
        $this->assertSame('The SKU "MISSING-SKU" does not exist.', $exception->getMessage());
    }
}
