<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Api;

use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Test\Api\Support\ProposalApiTestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * Matrix 9 — ADR-011's contract, as a client actually receives it.
 *
 * Two things are asserted, and the second is the one that matters.
 *
 * **The error_code reaches the client.** The domain throws exceptions that carry a stable machine-readable
 * code and know nothing about HTTP; a single around-plugin on ErrorProcessor::maskException() turns each
 * into a WebapiException whose details core renders as `parameters`. That is a chain of three assumptions
 * about the framework, and only a real response body can confirm it: a client branches on
 * `parameters.error_code`, never on a message that a merchant may reword and a translation may replace.
 *
 * **400 and 409 are different answers.** A 400 says "your request was wrong — sending it again changes
 * nothing". A 409 says "your request was fine; the world had moved — re-read and decide". Collapsing both
 * into 400 (the lazy default, and what this rots into without a test) tells an integrator who merely lost
 * a race that their integration is broken. `proposal_not_draft` is the clearest case: the payload is
 * perfect, the SKU exists, the price is sane — the proposal was simply opened before the item arrived.
 *
 * @magentoAppIsolation enabled
 */
class ErrorContractTest extends ProposalApiTestCase
{
    /**
     * Every validation rule a create request can break: 400, with its own code.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     */
    public function testCreateValidationFailuresAre400WithAnErrorCode(): void
    {
        $token = $this->fullSalesToken();
        $customerId = $this->customerIdOf(self::OWNER_EMAIL);

        $unknownCustomer = $this->request('POST', '/V1/sales-proposals', [
            'request' => ['name' => 'x', 'customer_id' => 987_654_321, 'store_id' => 1],
        ], $token);

        self::assertSame(400, $unknownCustomer['status']);
        self::assertSame(ErrorCode::CUSTOMER_NOT_FOUND, $this->errorCodeOf($unknownCustomer['body']));

        $expiryInPast = $this->request('POST', '/V1/sales-proposals', [
            'request' => [
                'name' => 'x',
                'customer_id' => $customerId,
                'store_id' => 1,
                'expires_at' => $this->utc('-1 day'),
            ],
        ], $token);

        self::assertSame(400, $expiryInPast['status']);
        self::assertSame(ErrorCode::EXPIRY_IN_PAST, $this->errorCodeOf($expiryInPast['body']));

        $negativeFee = $this->request('POST', '/V1/sales-proposals', [
            'request' => [
                'name' => 'x',
                'customer_id' => $customerId,
                'store_id' => 1,
                'fees' => [
                    ['label' => 'Rebate', 'amount' => -1.0, 'tax_class_id' => $this->existingTaxClassId()],
                ],
            ],
        ], $token);

        self::assertSame(400, $negativeFee['status']);
        self::assertSame(ErrorCode::FEE_NEGATIVE, $this->errorCodeOf($negativeFee['body']));

        self::assertSame(0, $this->countProposalsFor($customerId), 'Not one invalid request was persisted.');
    }

    /**
     * Every validation rule an item request can break: 400, with its own code.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testItemValidationFailuresAre400WithAnErrorCode(): void
    {
        $token = $this->fullSalesToken();
        $proposalId = (int)$this->createDraft($token)['entity_id'];
        $path = "/V1/sales-proposals/{$proposalId}/items";

        $unknownSku = $this->request('POST', $path, [
            'items' => [['sku' => 'no-such-sku-ever', 'qty' => 1, 'negotiated_price' => 1.0]],
        ], $token);

        self::assertSame(400, $unknownSku['status']);
        self::assertSame(ErrorCode::SKU_NOT_FOUND, $this->errorCodeOf($unknownSku['body']));

        $zeroQty = $this->request('POST', $path, [
            'items' => [['sku' => self::PRODUCT_SKU, 'qty' => 0, 'negotiated_price' => 1.0]],
        ], $token);

        self::assertSame(400, $zeroQty['status']);
        self::assertSame(ErrorCode::QTY_NOT_POSITIVE, $this->errorCodeOf($zeroQty['body']));

        $negativePrice = $this->request('POST', $path, [
            'items' => [['sku' => self::PRODUCT_SKU, 'qty' => 1, 'negotiated_price' => -5.0]],
        ], $token);

        self::assertSame(400, $negativePrice['status']);
        self::assertSame(ErrorCode::PRICE_NEGATIVE, $this->errorCodeOf($negativePrice['body']));

        self::assertSame(
            [],
            $this->request('GET', "/V1/sales-proposals/{$proposalId}", null, $token)['body']['items'],
            'Three rejected item requests left the draft empty.'
        );
    }

    /**
     * A perfect payload against a proposal that has moved on: **409**, not 400.
     *
     * Immutability begins at `open`. Once the offer has been sent to the customer its contents are fixed —
     * that is the whole point of the module — and a client that arrives a second too late has not sent a
     * bad request. It has lost a race, and it must be told so in a way it can act on.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testAddingItemsToAnOpenProposalIs409ProposalNotDraft(): void
    {
        $token = $this->fullSalesToken();
        $proposalId = (int)$this->createDraft($token)['entity_id'];

        self::assertSame(200, $this->request('POST', "/V1/sales-proposals/{$proposalId}/items", [
            'items' => [['sku' => self::PRODUCT_SKU, 'qty' => 1, 'negotiated_price' => 9.0]],
        ], $token)['status'], 'The item is legal while the proposal is a draft.');

        self::assertSame(
            200,
            $this->request('POST', "/V1/sales-proposals/{$proposalId}/open", [], $token)['status']
        );

        // The identical request, one transition later.
        $tooLate = $this->request('POST', "/V1/sales-proposals/{$proposalId}/items", [
            'items' => [['sku' => self::PRODUCT_SKU, 'qty' => 2, 'negotiated_price' => 9.0]],
        ], $token);

        self::assertSame(
            self::HTTP_CONFLICT,
            $tooLate['status'],
            'The payload was fine and the world had moved: that is 409, not 400.'
        );
        self::assertSame(ErrorCode::PROPOSAL_NOT_DRAFT, $this->errorCodeOf($tooLate['body']));

        // The open proposal is exactly as it was: one line, at the price the customer was quoted.
        $fetched = $this->request('GET', "/V1/sales-proposals/{$proposalId}", null, $token);
        self::assertCount(1, $fetched['body']['items'], 'The refused item never landed.');
        self::assertEqualsWithDelta(9.0, $fetched['body']['grand_total'], 0.001);
        self::assertSame(ProposalInterface::STATUS_OPEN, $this->rawColumn($proposalId, 'status'));
    }

    /**
     * Opening a proposal twice is a conflict too — from the state machine, and with its own code.
     *
     * The second half of the 409 story: InvalidTransitionException maps to the same status, so a client
     * can treat "the world moved" uniformly whichever guard caught it.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     */
    public function testOpeningAnAlreadyOpenProposalIs409InvalidTransition(): void
    {
        $token = $this->fullSalesToken();
        $proposalId = (int)$this->createDraft($token)['entity_id'];

        self::assertSame(
            200,
            $this->request('POST', "/V1/sales-proposals/{$proposalId}/open", [], $token)['status']
        );

        $again = $this->request('POST', "/V1/sales-proposals/{$proposalId}/open", [], $token);

        self::assertSame(self::HTTP_CONFLICT, $again['status']);
        self::assertSame(ErrorCode::INVALID_TRANSITION, $this->errorCodeOf($again['body']));
        self::assertSame(ProposalInterface::STATUS_OPEN, $this->rawColumn($proposalId, 'status'));
    }

    /**
     * A proposal that does not exist is a 404, from the sales plane as much as from the customer plane.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     */
    public function testAMissingProposalIs404(): void
    {
        $token = $this->fullSalesToken();

        $response = $this->request('GET', '/V1/sales-proposals/99999999', null, $token);

        self::assertSame(404, $response['status']);
        self::assertStringContainsString('No sales proposal with ID', (string)($response['body']['message'] ?? ''));
    }

    /**
     * How many proposals the table holds for a customer.
     */
    private function countProposalsFor(int $customerId): int
    {
        return (int)$this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('sales_proposal'), ['COUNT(*)'])
                ->where('customer_id = ?', $customerId)
        );
    }
}
