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
use Magento\Tax\Api\Data\TaxClassInterface;
use Magento\Tax\Api\TaxClassRepositoryInterface;
use Magento\Tax\Model\ClassModel;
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
    private const OTHER_WEBSITE_ID = 2;
    private const CUSTOMER_ID = 5;

    /**
     * The only tax class the repository knows about; every other id is a miss.
     */
    private const TAX_CLASS_ID = 2;

    /**
     * Magento's stock customer tax class. A fee taxed under it is nonsense CommonTaxCollector cannot act on.
     */
    private const CUSTOMER_TAX_CLASS_ID = 3;

    /**
     * "None" — the absence of a tax class, and what an untaxed fee carries. No such row exists.
     */
    private const TAX_CLASS_NONE = 0;
    private const UNKNOWN_TAX_CLASS_ID = 999;

    /**
     * The width of the customer_reference column in db_schema.xml, restated as the request's contract.
     */
    private const CUSTOMER_REFERENCE_MAX_LENGTH = 255;

    /**
     * @var StoreRepositoryInterface&MockObject
     */
    private StoreRepositoryInterface $storeRepository;

    /**
     * @var CustomerRepositoryInterface&MockObject
     */
    private CustomerRepositoryInterface $customerRepository;

    /**
     * @var TaxClassRepositoryInterface&MockObject
     */
    private TaxClassRepositoryInterface $taxClassRepository;

    private CreateRequestValidator $validator;

    protected function setUp(): void
    {
        $this->storeRepository = $this->createMock(StoreRepositoryInterface::class);
        $this->customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $this->taxClassRepository = $this->givenOnlyOneTaxClassExists();

        $this->validator = new CreateRequestValidator(
            $this->storeRepository,
            $this->customerRepository,
            $this->taxClassRepository,
            $this->givenTheClockReads(self::NOW)
        );
    }

    /**
     * The happy path: an existing customer on the store's website, an expiry in the future, sane fees.
     */
    public function testAValidRequestPasses(): void
    {
        $this->givenStore(self::WEBSITE_ID);
        $this->givenCustomer(self::WEBSITE_ID);

        $this->validator->validate(
            $this->request('2026-12-31 00:00:00', [new Fee('Rush', 25.0, self::TAX_CLASS_ID)])
        );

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
        $this->givenCustomer(self::OTHER_WEBSITE_ID);

        $this->assertRejects($this->request(), ErrorCode::CUSTOMER_NOT_FOUND);
    }

    /**
     * THE ENUMERATION ORACLE. A customer that exists on another website and a customer that does not
     * exist at all must be indistinguishable in the answer — the same error code AND, character for
     * character, the same message.
     *
     * A code alone is not enough. If the two branches say "No customer with ID 5 exists" and "Customer 5
     * does not belong to this website", the refusal has become an oracle: a sales actor scoped to one
     * website — a reseller, a franchisee, anyone with a token for their own store — can walk the id space
     * and read off exactly which customer ids exist on every OTHER website in the installation, learning
     * a competitor's customer count and the ids to target. The answer must reveal only what the caller is
     * entitled to know: "not addressable here", and nothing more.
     *
     * The message comparison is the load-bearing assertion. A future maintainer "helpfully" restoring a
     * more specific message for the website mismatch — an entirely reasonable-looking DX improvement —
     * reopens the leak, and this is the test that stops them.
     */
    public function testAForeignWebsiteCustomerIsIndistinguishableFromAMissingOne(): void
    {
        $missing = $this->rejectionOf($this->request(), $this->validatorForCustomerOn(null));
        $foreign = $this->rejectionOf($this->request(), $this->validatorForCustomerOn(self::OTHER_WEBSITE_ID));

        self::assertSame(
            ErrorCode::CUSTOMER_NOT_FOUND,
            $missing->getErrorCode(),
            'A missing customer is reported as customer_not_found.'
        );
        self::assertSame(
            $missing->getErrorCode(),
            $foreign->getErrorCode(),
            'A customer on another website must not be distinguishable by its error code.'
        );
        self::assertSame(
            $missing->getMessage(),
            $foreign->getMessage(),
            'A customer on another website must not be distinguishable by its message either: any '
            . 'difference lets a caller enumerate the customer ids of every other website.'
        );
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
        $request = $this->request(
            '2026-12-31 00:00:00',
            [new Fee('Handling', $amount, self::TAX_CLASS_ID)]
        );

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
            $this->request('2026-12-31 00:00:00', [
                new Fee('Rush', 10.0, self::TAX_CLASS_ID),
                new Fee('Rebate', -1.0, self::TAX_CLASS_ID),
            ]),
            ErrorCode::FEE_NEGATIVE
        );
    }

    /**
     * A fee's tax class is not decoration: the totals collector hands the fee to Magento's tax
     * calculation under it (FR-11). An id nobody ever checked is accepted quietly here and surfaces much
     * later as a broken total — or a failed materialization on a proposal a customer is trying to accept.
     * The refusal happens at the door, and it chains the repository's own miss so the real cause survives
     * into the log.
     */
    public function testAFeeWhoseTaxClassDoesNotExistIsRejected(): void
    {
        $this->givenStore(self::WEBSITE_ID);
        $this->givenCustomer(self::WEBSITE_ID);

        $rejection = $this->assertRejects(
            $this->request('2026-12-31 00:00:00', [new Fee('Rush', 25.0, self::UNKNOWN_TAX_CLASS_ID)]),
            ErrorCode::FEE_TAX_CLASS_NOT_FOUND
        );

        self::assertInstanceOf(
            NoSuchEntityException::class,
            $rejection->getPrevious(),
            'The repository miss must be chained as the cause, never swallowed.'
        );
    }

    /**
     * The counterpart, so the rule is not simply "refuse every fee": a tax class that exists is accepted.
     */
    public function testAFeeWhoseTaxClassExistsIsAccepted(): void
    {
        $this->givenStore(self::WEBSITE_ID);
        $this->givenCustomer(self::WEBSITE_ID);

        $this->validator->validate(
            $this->request('2026-12-31 00:00:00', [new Fee('Rush', 25.0, self::TAX_CLASS_ID)])
        );

        $this->expectNotToPerformAssertions();
    }

    /**
     * Only one fee among many has to name a ghost tax class for the request to be refused: a partially
     * valid fee list is not partially accepted.
     */
    public function testOneFeeWithAnUnknownTaxClassAmongManyIsEnoughToReject(): void
    {
        $this->givenStore(self::WEBSITE_ID);
        $this->givenCustomer(self::WEBSITE_ID);

        $this->assertRejects(
            $this->request('2026-12-31 00:00:00', [
                new Fee('Rush', 10.0, self::TAX_CLASS_ID),
                new Fee('Handling', 5.0, self::UNKNOWN_TAX_CLASS_ID),
            ]),
            ErrorCode::FEE_TAX_CLASS_NOT_FOUND
        );
    }

    /**
     * The documented rule order holds inside the fee rules too: a fee that is both negative and taxed
     * under a ghost class is reported as negative, because that check runs first. The order is the
     * contract — a caller fixing one error at a time must not watch the reasons reshuffle.
     */
    public function testANegativeFeeIsReportedBeforeAnUnknownTaxClass(): void
    {
        $this->givenStore(self::WEBSITE_ID);
        $this->givenCustomer(self::WEBSITE_ID);

        $this->assertRejects(
            $this->request('2026-12-31 00:00:00', [new Fee('Rebate', -1.0, self::UNKNOWN_TAX_CLASS_ID)]),
            ErrorCode::FEE_NEGATIVE
        );
    }

    /**
     * The customer reference must fit the column that has to hold it.
     *
     * Without the rule the value reaches the database and comes back as a driver exception — a 500, and a
     * stack trace, for what is plainly a bad request. The boundary is asserted from both sides, and in
     * characters rather than bytes: 255 accented characters are 255 characters and 510 bytes, so a
     * strlen() implementation would refuse a reference the schema can store perfectly well. Multibyte
     * customer references are not exotic — "Référence PO-1234" is a French sales rep's Tuesday.
     *
     * @dataProvider customerReferenceProvider
     */
    public function testTheCustomerReferenceMustFitTheColumnThatHoldsIt(?string $reference, bool $isValid): void
    {
        $this->givenStore(self::WEBSITE_ID);
        $this->givenCustomer(self::WEBSITE_ID);
        $request = $this->request(null, [], $reference);

        if ($isValid) {
            $this->validator->validate($request);
            $this->expectNotToPerformAssertions();

            return;
        }

        $this->assertRejects($request, ErrorCode::CUSTOMER_REFERENCE_TOO_LONG);
    }

    /**
     * @return array<string, array{string|null, bool}>
     */
    public static function customerReferenceProvider(): array
    {
        $max = self::CUSTOMER_REFERENCE_MAX_LENGTH;

        return [
            'no reference at all' => [null, true],
            'an ordinary purchase order number' => ['PO-1234', true],
            'exactly the column width' => [str_repeat('a', $max), true],
            'one character too long' => [str_repeat('a', $max + 1), false],
            'exactly the column width in multibyte characters' => [str_repeat('é', $max), true],
            'one multibyte character too long' => [str_repeat('é', $max + 1), false],
        ];
    }

    /**
     * Assert that the request is refused with exactly the expected machine-readable code, and hand the
     * refusal back so a test can interrogate it further.
     */
    private function assertRejects(
        ProposalCreateRequest $request,
        string $expectedErrorCode
    ): ProposalValidationException {
        $rejection = $this->rejectionOf($request);

        self::assertSame($expectedErrorCode, $rejection->getErrorCode());

        return $rejection;
    }

    /**
     * Validate the request and return the refusal it must produce, failing the test if it is accepted.
     */
    private function rejectionOf(
        ProposalCreateRequest $request,
        ?CreateRequestValidator $validator = null
    ): ProposalValidationException {
        try {
            ($validator ?? $this->validator)->validate($request);
        } catch (ProposalValidationException $e) {
            return $e;
        }

        self::fail('The request should have been rejected.');
    }

    /**
     * Build a validator whose store is on WEBSITE_ID and whose customer is on the given website — or,
     * when the website is null, does not exist at all.
     *
     * A dedicated validator per case, because the oracle test has to ask the same question of two
     * different worlds within a single test and compare the two answers.
     */
    private function validatorForCustomerOn(?int $customerWebsiteId): CreateRequestValidator
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(self::STORE_ID);
        $store->method('getWebsiteId')->willReturn(self::WEBSITE_ID);

        $storeRepository = $this->createMock(StoreRepositoryInterface::class);
        $storeRepository->method('getById')->with(self::STORE_ID)->willReturn($store);

        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        if ($customerWebsiteId === null) {
            $customerRepository->method('getById')
                ->willThrowException(new NoSuchEntityException(__('No such customer.')));
        } else {
            $customer = $this->createMock(CustomerInterface::class);
            $customer->method('getId')->willReturn(self::CUSTOMER_ID);
            $customer->method('getWebsiteId')->willReturn($customerWebsiteId);
            $customerRepository->method('getById')->with(self::CUSTOMER_ID)->willReturn($customer);
        }

        return new CreateRequestValidator(
            $storeRepository,
            $customerRepository,
            $this->givenOnlyOneTaxClassExists(),
            $this->givenTheClockReads(self::NOW)
        );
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
     * A tax class repository that knows exactly one class, and misses — the way the real one does — on
     * every other id.
     *
     * @return TaxClassRepositoryInterface&MockObject
     */
    private function givenOnlyOneTaxClassExists(): TaxClassRepositoryInterface
    {
        $taxClassRepository = $this->createMock(TaxClassRepositoryInterface::class);
        $taxClassRepository->method('get')->willReturnCallback(
            function (int $taxClassId): TaxClassInterface {
                // A stock Magento install has exactly these two, and no row with class_id 0.
                $classes = [
                    self::TAX_CLASS_ID => ['Taxable Goods', ClassModel::TAX_CLASS_TYPE_PRODUCT],
                    self::CUSTOMER_TAX_CLASS_ID => ['Retail Customer', ClassModel::TAX_CLASS_TYPE_CUSTOMER],
                ];

                if (!isset($classes[$taxClassId])) {
                    throw new NoSuchEntityException(
                        __('No such entity with class_id = %1', $taxClassId)
                    );
                }

                [$name, $type] = $classes[$taxClassId];
                $taxClass = $this->createMock(TaxClassInterface::class);
                $taxClass->method('getClassName')->willReturn($name);
                $taxClass->method('getClassType')->willReturn($type);

                return $taxClass;
            }
        );

        return $taxClassRepository;
    }

    /**
     * A clock frozen at the given moment, so the expiry boundary is a fact rather than a race.
     *
     * @return DateTime&MockObject
     */
    private function givenTheClockReads(string $now): DateTime
    {
        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturn($now);

        return $dateTime;
    }

    /**
     * Build a create request carrying the given expiry, fees and customer reference.
     *
     * @param FeeInterface[] $fees
     */
    private function request(
        ?string $expiresAt = null,
        array $fees = [],
        ?string $customerReference = null
    ): ProposalCreateRequest {
        $request = new ProposalCreateRequest(
            $this->createMock(Context::class),
            $this->createMock(Registry::class),
            $this->createMock(ExtensionAttributesFactory::class),
            $this->createMock(AttributeValueFactory::class)
        );
        $request->setName('Q3 pricing');
        $request->setCustomerId(self::CUSTOMER_ID);
        $request->setStoreId(self::STORE_ID);
        $request->setCustomerReference($customerReference);
        $request->setExpiresAt($expiresAt);
        $request->setFees($fees);

        return $request;
    }

    /**
     * An untaxed fee must remain expressible.
     *
     * Zero is Magento's "None": the absence of a tax class, not a reference to one, and there is
     * deliberately no row with class_id 0 to find. A validator that looks it up rejects the waived
     * pallet deposit and the untaxed handling charge — ordinary negotiated outcomes — and rejects Fee's
     * own default while it is at it. The first version of this rule did exactly that, and only a test
     * against the real tax table caught it.
     */
    public function testAFeeWithNoTaxClassAtAllIsAccepted(): void
    {
        $this->givenStore(self::WEBSITE_ID);
        $this->givenCustomer(self::WEBSITE_ID);

        // Nothing to assert but the absence of a refusal: the fee is untaxed, and that is legal. If the
        // validator ever looks class 0 up, the repository misses and this throws.
        $this->validator->validate(
            $this->request('2026-12-31 00:00:00', [new Fee('Pallet deposit', 25.0, self::TAX_CLASS_NONE)])
        );

        self::assertTrue(true, 'An untaxed fee is accepted.');
    }

    /**
     * A fee must be taxed under a product class, not a customer one.
     *
     * Magento's tax classes come in two kinds and both are just integers, so handing over the customer
     * class (id 3 in a stock install) where a product class belongs is a one-character mistake. Accepted
     * quietly, it would surface as a fee Magento cannot tax — on a proposal a customer is trying to
     * accept.
     */
    public function testAFeeTaxedUnderACustomerClassIsRejected(): void
    {
        $this->givenStore(self::WEBSITE_ID);
        $this->givenCustomer(self::WEBSITE_ID);

        try {
            $this->validator->validate(
                $this->request('2026-12-31 00:00:00', [new Fee('Handling', 10.0, self::CUSTOMER_TAX_CLASS_ID)])
            );
            self::fail('A fee taxed under a customer tax class must be refused.');
        } catch (ProposalValidationException $rejection) {
            self::assertSame(ErrorCode::FEE_TAX_CLASS_NOT_FOUND, $rejection->getErrorCode());
            self::assertStringContainsString('product tax class', $rejection->getMessage());
        }
    }
}
