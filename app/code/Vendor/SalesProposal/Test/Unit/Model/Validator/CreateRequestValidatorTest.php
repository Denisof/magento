<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Validator;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Model\Fee;
use Vendor\SalesProposal\Model\ProposalCreateRequest;
use Vendor\SalesProposal\Model\Validator\CreateRequestValidator;
use Vendor\SalesProposalApi\Api\Data\FeeInterface;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * Every rule has a failing path, and every boundary is pinned: a boundary that is not asserted is a
 * boundary the next refactor is free to move.
 */
class CreateRequestValidatorTest extends TestCase
{
    private const NOW = '2026-07-12 10:00:00';
    private const STORE_ID = 1;
    private const WEBSITE_ID = 1;
    private const CUSTOMER_ID = 5;

    /**
     * @var StoreRepositoryInterface&MockObject
     */
    private StoreRepositoryInterface $storeRepository;

    /**
     * @var CustomerRepositoryInterface&MockObject
     */
    private CustomerRepositoryInterface $customerRepository;

    private CreateRequestValidator $validator;

    protected function setUp(): void
    {
        $this->storeRepository = $this->createMock(StoreRepositoryInterface::class);
        $this->customerRepository = $this->createMock(CustomerRepositoryInterface::class);

        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturn(self::NOW);

        $this->validator = new CreateRequestValidator(
            $this->storeRepository,
            $this->customerRepository,
            $dateTime
        );
    }

    /**
     * The happy path: an existing customer on the store's website, an expiry in the future, sane fees.
     */
    public function testAValidRequestPasses(): void
    {
        $this->givenStore(self::WEBSITE_ID);
        $this->givenCustomer(self::WEBSITE_ID);

        $this->validator->validate($this->request('2026-12-31 00:00:00', [new Fee('Rush', 25.0, 0)]));

        $this->expectNotToPerformAssertions();
    }

    public function testAnUnknownStoreIsRejected(): void
    {
        $this->storeRepository->method('getById')
            ->willThrowException(new NoSuchEntityException(__('No such store.')));

        $this->assertRejects($this->request(), ErrorCode::STORE_NOT_FOUND);
    }

    public function testAnUnknownCustomerIsRejected(): void
    {
        $this->givenStore(self::WEBSITE_ID);
        $this->customerRepository->method('getById')
            ->willThrowException(new NoSuchEntityException(__('No such customer.')));

        $this->assertRejects($this->request(), ErrorCode::CUSTOMER_NOT_FOUND);
    }

    /**
     * A customer who shops on another website is not addressable on this store — and is reported with
     * the same code as a missing one, so the answer never confirms that the id exists elsewhere.
     */
    public function testACustomerFromAnotherWebsiteIsRejected(): void
    {
        $this->givenStore(self::WEBSITE_ID);
        $this->givenCustomer(2);

        $this->assertRejects($this->request(), ErrorCode::CUSTOMER_NOT_FOUND);
    }

    /**
     * The store is validated BEFORE the customer, and the order is part of the contract: a caller
     * fixing errors one at a time must not see them reshuffle between attempts.
     */
    public function testTheStoreIsReportedBeforeTheCustomer(): void
    {
        $this->storeRepository->method('getById')
            ->willThrowException(new NoSuchEntityException(__('No such store.')));
        $this->customerRepository->method('getById')
            ->willThrowException(new NoSuchEntityException(__('No such customer.')));

        $this->assertRejects($this->request(), ErrorCode::STORE_NOT_FOUND);
    }

    /**
     * The expiry boundary, asserted from both sides.
     *
     * Exactly-now is REJECTED: ExpiryChecker treats that same instant as already expired, so accepting
     * it would create a proposal the domain considers dead on arrival. One second later is accepted.
     *
     * @dataProvider expiryProvider
     */
    public function testTheExpiryBoundaryIsStrictlyInTheFuture(?string $expiresAt, bool $isValid): void
    {
        $this->givenStore(self::WEBSITE_ID);
        $this->givenCustomer(self::WEBSITE_ID);

        if ($isValid) {
            $this->validator->validate($this->request($expiresAt));
            $this->expectNotToPerformAssertions();

            return;
        }

        $this->assertRejects($this->request($expiresAt), ErrorCode::EXPIRY_IN_PAST);
    }

    /**
     * @return array<string, array{string|null, bool}>
     */
    public static function expiryProvider(): array
    {
        return [
            'no expiry at all' => [null, true],
            'one second in the future' => ['2026-07-12 10:00:01', true],
            'far in the future' => ['2026-12-31 23:59:59', true],
            'exactly now' => [self::NOW, false],
            'one second in the past' => ['2026-07-12 09:59:59', false],
            'long past' => ['2020-01-01 00:00:00', false],
            'not a date at all' => ['tomorrow-ish', false],
        ];
    }

    /**
     * The fee boundary: zero is a real negotiated outcome (a waived charge), negative is nonsense.
     *
     * @dataProvider feeProvider
     */
    public function testTheFeeBoundaryAcceptsZeroAndRejectsNegative(float $amount, bool $isValid): void
    {
        $this->givenStore(self::WEBSITE_ID);
        $this->givenCustomer(self::WEBSITE_ID);
        $request = $this->request('2026-12-31 00:00:00', [new Fee('Handling', $amount, 0)]);

        if ($isValid) {
            $this->validator->validate($request);
            $this->expectNotToPerformAssertions();

            return;
        }

        $this->assertRejects($request, ErrorCode::FEE_NEGATIVE);
    }

    /**
     * @return array<string, array{float, bool}>
     */
    public static function feeProvider(): array
    {
        return [
            'zero is allowed' => [0.0, true],
            'positive is allowed' => [12.5, true],
            'one cent negative is rejected' => [-0.01, false],
            'negative is rejected' => [-5.0, false],
        ];
    }

    /**
     * Only the offending fee needs to be negative for the whole request to be refused.
     */
    public function testOneNegativeFeeAmongManyIsEnoughToReject(): void
    {
        $this->givenStore(self::WEBSITE_ID);
        $this->givenCustomer(self::WEBSITE_ID);

        $this->assertRejects(
            $this->request('2026-12-31 00:00:00', [new Fee('Rush', 10.0, 0), new Fee('Rebate', -1.0, 0)]),
            ErrorCode::FEE_NEGATIVE
        );
    }

    /**
     * Assert that the request is refused with exactly the expected machine-readable code.
     */
    private function assertRejects(ProposalCreateRequest $request, string $expectedErrorCode): void
    {
        try {
            $this->validator->validate($request);
        } catch (ProposalValidationException $e) {
            self::assertSame($expectedErrorCode, $e->getErrorCode());

            return;
        }

        self::fail(sprintf('The request should have been rejected with "%s".', $expectedErrorCode));
    }

    /**
     * Make the store repository answer with a store on the given website.
     */
    private function givenStore(int $websiteId): void
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(self::STORE_ID);
        $store->method('getWebsiteId')->willReturn($websiteId);

        $this->storeRepository->method('getById')->with(self::STORE_ID)->willReturn($store);
    }

    /**
     * Make the customer repository answer with a customer on the given website.
     */
    private function givenCustomer(int $websiteId): void
    {
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getId')->willReturn(self::CUSTOMER_ID);
        $customer->method('getWebsiteId')->willReturn($websiteId);

        $this->customerRepository->method('getById')->with(self::CUSTOMER_ID)->willReturn($customer);
    }

    /**
     * Build a create request carrying the given expiry and fees.
     *
     * @param FeeInterface[] $fees
     */
    private function request(?string $expiresAt = null, array $fees = []): ProposalCreateRequest
    {
        $request = new ProposalCreateRequest(
            $this->createMock(Context::class),
            $this->createMock(Registry::class),
            $this->createMock(ExtensionAttributesFactory::class),
            $this->createMock(AttributeValueFactory::class)
        );
        $request->setName('Q3 pricing');
        $request->setCustomerId(self::CUSTOMER_ID);
        $request->setStoreId(self::STORE_ID);
        $request->setExpiresAt($expiresAt);
        $request->setFees($fees);

        return $request;
    }
}
