<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Model\Validator;

use Magento\Catalog\Model\Product\Type;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Test\Integration\Support\ManagementIntegrationTestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemRequestInterface;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * The validators against the real Magento stack — which is the only place they can actually be wrong.
 *
 * A unit test mocks CustomerRepositoryInterface and ProductRepositoryInterface, and a mock answers
 * exactly what the test told it to. It therefore proves the branching and nothing about the questions:
 * whether a real customer repository throws for an unknown id or returns an empty object; whether a
 * customer's website really is what the store's website must match; whether a real product collection
 * filtered by SKU comes back with a type id at all. Those are the assertions in this file, and every one
 * of them is answered by a real catalog, a real customer and a real store.
 *
 * Each failure also asserts the negative half — that nothing was persisted. A validator that rejects the
 * request after writing half of it is not a validator.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Customer/_files/customer.php
 */
class RequestValidationTest extends ManagementIntegrationTestCase
{
    /**
     * A customer id nothing in the installation answers to.
     */
    private const UNKNOWN_CUSTOMER_ID = 987654;

    /**
     * A customer the customer repository has never heard of is refused, and no row is written.
     */
    public function testUnknownCustomerIsRefusedWithCustomerNotFound(): void
    {
        $before = $this->countProposalsFor(self::UNKNOWN_CUSTOMER_ID);

        $this->assertCreateFails(
            [
                ProposalCreateRequestInterface::CUSTOMER_ID => self::UNKNOWN_CUSTOMER_ID,
                ProposalCreateRequestInterface::STORE_ID => 1,
            ],
            ErrorCode::CUSTOMER_NOT_FOUND
        );

        self::assertSame($before, $this->countProposalsFor(self::UNKNOWN_CUSTOMER_ID));
    }

    /**
     * A customer who exists — but on ANOTHER website — is not addressable on this store.
     *
     * The rule a mock cannot prove, because it is the real customer's real website_id that decides it.
     * Same error code as a missing customer, deliberately: a distinct code would confirm to a caller
     * that the id exists somewhere else in the installation.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Magento/Store/_files/second_website_with_two_stores.php
     */
    public function testCustomerFromAnotherWebsiteIsRefusedWithCustomerNotFound(): void
    {
        $customerId = $this->customerIdOf();
        $secondStoreId = $this->storeIdOf(self::SECOND_STORE_CODE);

        self::assertNotSame(
            $this->websiteIdOfStore(1),
            $this->websiteIdOfStore($secondStoreId),
            'Precondition: the two stores really are on different websites.'
        );

        $before = $this->countProposalsFor($customerId);

        $this->assertCreateFails(
            [
                ProposalCreateRequestInterface::CUSTOMER_ID => $customerId,
                ProposalCreateRequestInterface::STORE_ID => $secondStoreId,
            ],
            ErrorCode::CUSTOMER_NOT_FOUND
        );

        self::assertSame(
            $before,
            $this->countProposalsFor($customerId),
            'A customer who cannot shop on the store must not get a proposal for it.'
        );
    }

    /**
     * A store id that does not exist is refused before the customer is even looked at.
     *
     * The order is part of the contract: rule 3 needs the store's website, and a missing store reported
     * as a customer problem would send a caller looking in the wrong place.
     */
    public function testUnknownStoreIsRefusedWithStoreNotFound(): void
    {
        $this->assertCreateFails(
            [
                ProposalCreateRequestInterface::CUSTOMER_ID => self::UNKNOWN_CUSTOMER_ID,
                ProposalCreateRequestInterface::STORE_ID => 999,
            ],
            ErrorCode::STORE_NOT_FOUND
        );
    }

    /**
     * An expiry in the past is refused: a proposal that is born expired is not a proposal.
     */
    public function testExpiryInThePastIsRefused(): void
    {
        $customerId = $this->customerIdOf();
        $before = $this->countProposalsFor($customerId);

        $this->assertCreateFails(
            [
                ProposalCreateRequestInterface::CUSTOMER_ID => $customerId,
                ProposalCreateRequestInterface::STORE_ID => 1,
                ProposalCreateRequestInterface::EXPIRES_AT => $this->utc('-1 hour'),
            ],
            ErrorCode::EXPIRY_IN_PAST
        );

        self::assertSame($before, $this->countProposalsFor($customerId));
    }

    /**
     * A negative fee is refused. (Zero is accepted — see the create test, which carries a waived fee.)
     */
    public function testNegativeFeeIsRefused(): void
    {
        $customerId = $this->customerIdOf();
        $before = $this->countProposalsFor($customerId);

        $this->assertCreateFails(
            [
                ProposalCreateRequestInterface::CUSTOMER_ID => $customerId,
                ProposalCreateRequestInterface::STORE_ID => 1,
            ],
            ErrorCode::FEE_NEGATIVE,
            [['label' => 'Impossible discount', 'amount' => -1.0]]
        );

        self::assertSame($before, $this->countProposalsFor($customerId));
    }

    /**
     * A fee whose tax class does not exist is refused — asked of the REAL tax class repository.
     *
     * The rule a mock can only pretend to check: whether an id is a tax class is a question about this
     * installation's tax configuration, and nothing else can answer it. An unknown class accepted here
     * would surface much later as a broken total on a proposal a customer is trying to accept.
     */
    public function testFeeWithAnUnknownTaxClassIsRefused(): void
    {
        $customerId = $this->customerIdOf();
        $before = $this->countProposalsFor($customerId);

        $probe = $this->createRequest(
            [
                ProposalCreateRequestInterface::CUSTOMER_ID => $customerId,
                ProposalCreateRequestInterface::STORE_ID => 1,
            ],
            [['label' => 'Rush handling', 'amount' => 10.0, 'taxClassId' => 987654]]
        );
        fwrite(STDERR, "\nPROBE fees=" . count($probe->getFees()));
        foreach ($probe->getFees() as $fee) {
            fwrite(STDERR, ' taxClassId=' . var_export($fee->getTaxClassId(), true));
        }
        try {
            $this->objectManager->get(\Magento\Tax\Api\TaxClassRepositoryInterface::class)->get(987654);
            fwrite(STDERR, " | repo.get(987654) RETURNED A TAX CLASS\n");
        } catch (\Throwable $e) {
            fwrite(STDERR, ' | repo.get(987654) threw ' . get_class($e) . "\n");
        }

        $this->assertCreateFails(
            [
                ProposalCreateRequestInterface::CUSTOMER_ID => $customerId,
                ProposalCreateRequestInterface::STORE_ID => 1,
            ],
            ErrorCode::FEE_TAX_CLASS_NOT_FOUND,
            [['label' => 'Rush handling', 'amount' => 10.0, 'taxClassId' => 987654]]
        );

        self::assertSame($before, $this->countProposalsFor($customerId));
    }

    /**
     * A customer reference longer than the column that must hold it is a clean 400, never a driver
     * exception surfacing as a 500 — asserted against the real column width.
     */
    public function testAnOverLongCustomerReferenceIsRefused(): void
    {
        $customerId = $this->customerIdOf();
        $before = $this->countProposalsFor($customerId);

        $this->assertCreateFails(
            [
                ProposalCreateRequestInterface::CUSTOMER_ID => $customerId,
                ProposalCreateRequestInterface::STORE_ID => 1,
                ProposalCreateRequestInterface::CUSTOMER_REFERENCE => str_repeat('P', 256),
            ],
            ErrorCode::CUSTOMER_REFERENCE_TOO_LONG
        );

        self::assertSame($before, $this->countProposalsFor($customerId));
    }

    /**
     * A SKU no product in the catalog carries is refused, and not one item row is written.
     *
     * The batch lookup answers this, so the assertion is also that a SKU missing from the batch is
     * missing from the answer — not silently treated as "not loaded yet".
     */
    public function testUnknownSkuIsRefusedWithSkuNotFound(): void
    {
        $this->createProduct('SP-VAL-REAL');
        $proposalId = $this->draftProposalId();

        $this->assertAddItemsFails(
            $proposalId,
            [
                [ProposalItemRequestInterface::SKU => 'SP-VAL-REAL', ProposalItemRequestInterface::QTY => 1.0],
                [ProposalItemRequestInterface::SKU => 'SP-VAL-NO-SUCH-SKU', ProposalItemRequestInterface::QTY => 1.0],
            ],
            ErrorCode::SKU_NOT_FOUND
        );

        self::assertSame(
            [],
            $this->itemRows($proposalId),
            'One bad SKU rejects the whole batch: the good line must not have been written either.'
        );
        self::assertSame('0.0000', $this->rawColumn($proposalId, 'grand_total'));
    }

    /**
     * A virtual product is a real product of the wrong type, and v1 only proposes simple ones.
     */
    public function testVirtualProductIsRefusedWithProductTypeNotSupported(): void
    {
        $this->createProduct('SP-VAL-VIRTUAL', Type::TYPE_VIRTUAL);
        $proposalId = $this->draftProposalId();

        $this->assertAddItemsFails(
            $proposalId,
            [[ProposalItemRequestInterface::SKU => 'SP-VAL-VIRTUAL', ProposalItemRequestInterface::QTY => 1.0]],
            ErrorCode::PRODUCT_TYPE_NOT_SUPPORTED
        );

        self::assertSame([], $this->itemRows($proposalId));
    }

    /**
     * And a configurable one, from Magento's own fixture: the type that a sales rep is most likely to
     * paste in by accident, and the one whose price depends on a child this domain does not model.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Magento/ConfigurableProduct/_files/product_configurable.php
     */
    public function testConfigurableProductIsRefusedWithProductTypeNotSupported(): void
    {
        $proposalId = $this->draftProposalId();

        $this->assertAddItemsFails(
            $proposalId,
            [[ProposalItemRequestInterface::SKU => 'configurable', ProposalItemRequestInterface::QTY => 1.0]],
            ErrorCode::PRODUCT_TYPE_NOT_SUPPORTED
        );

        self::assertSame([], $this->itemRows($proposalId));
    }

    /**
     * Zero is not a quantity — removing a line is a different operation, with its own route.
     */
    public function testQuantityOfZeroIsRefused(): void
    {
        $this->createProduct('SP-VAL-QTY');
        $proposalId = $this->draftProposalId();

        $this->assertAddItemsFails(
            $proposalId,
            [[ProposalItemRequestInterface::SKU => 'SP-VAL-QTY', ProposalItemRequestInterface::QTY => 0.0]],
            ErrorCode::QTY_NOT_POSITIVE
        );

        self::assertSame([], $this->itemRows($proposalId));
    }

    /**
     * A negative negotiated price is refused. (Zero is accepted — a 100% negotiated discount is legal.)
     */
    public function testNegativePriceIsRefused(): void
    {
        $this->createProduct('SP-VAL-PRICE');
        $proposalId = $this->draftProposalId();

        $this->assertAddItemsFails(
            $proposalId,
            [[
                ProposalItemRequestInterface::SKU => 'SP-VAL-PRICE',
                ProposalItemRequestInterface::QTY => 1.0,
                ProposalItemRequestInterface::NEGOTIATED_PRICE => -0.01,
            ]],
            ErrorCode::PRICE_NEGATIVE
        );

        self::assertSame([], $this->itemRows($proposalId));
    }

    /**
     * A draft proposal to hang items off, written straight through the repository.
     */
    private function draftProposalId(): int
    {
        return (int)$this->createProposal([
            ProposalInterface::CUSTOMER_ID => $this->customerIdOf(),
            ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT,
        ])->getEntityId();
    }

    /**
     * Assert that create() refuses the given request with the given error code.
     *
     * @param array<string, mixed> $data
     * @param array<int, array<string, mixed>> $fees
     */
    private function assertCreateFails(array $data, string $expectedErrorCode, array $fees = []): void
    {
        try {
            $this->management()->create($this->createRequest($data, $fees));
            self::fail(sprintf('The request must have been refused with "%s".', $expectedErrorCode));
        } catch (ProposalValidationException $e) {
            self::assertSame(
                $expectedErrorCode,
                $e->getErrorCode(),
                'The error code is the contract a client branches on; the message is not.'
            );
        }
    }

    /**
     * Assert that addItems() refuses the given batch with the given error code.
     *
     * @param array<int, array<string, mixed>> $items
     */
    private function assertAddItemsFails(int $proposalId, array $items, string $expectedErrorCode): void
    {
        $requests = array_map(fn (array $spec) => $this->itemRequest($spec), $items);

        try {
            $this->management()->addItems($proposalId, $requests);
            self::fail(sprintf('The batch must have been refused with "%s".', $expectedErrorCode));
        } catch (ProposalValidationException $e) {
            self::assertSame($expectedErrorCode, $e->getErrorCode());
        }
    }
}
