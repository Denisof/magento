<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Api;

use Vendor\SalesProposal\Test\Api\Support\ProposalApiTestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * Matrix 1 — every sales-plane route answers, over HTTP, with an admin-plane token.
 *
 * The invariant: the routes declared in webapi.xml are reachable, bound to the service methods they
 * claim, and drive the lifecycle the module promises — draft on create, open on open, revoked on
 * revoke. A green service test proves none of that: a route bound to the wrong method, a typo in a URL,
 * or a `<data>` parameter that never arrives all pass every unit and integration test in this repository
 * and fail the first client.
 *
 * The whole lifecycle is exercised in one test on purpose. Each step needs the state the previous step
 * left, and splitting it would either re-create that state through the same untested routes (proving
 * nothing extra) or reach behind them into the database (proving less).
 *
 * @magentoAppIsolation enabled
 */
class SalesPlaneRoutesTest extends ProposalApiTestCase
{
    /**
     * Create → add items → open → read → list → revoke, each over the wire.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testSalesPlaneLifecycleOverHttp(): void
    {
        $token = $this->fullSalesToken();
        $customerId = $this->customerIdOf(self::OWNER_EMAIL);

        // POST /V1/sales-proposals — a proposal is born a draft, and nothing else.
        $created = $this->request('POST', '/V1/sales-proposals', [
            'request' => [
                'name' => 'Q3 negotiated offer',
                'customer_id' => $customerId,
                'store_id' => 1,
                'customer_reference' => 'PO-4711',
                'expires_at' => $this->utc('+30 days'),
            ],
        ], $token);

        self::assertSame(200, $created['status']);
        self::assertSame(ProposalInterface::STATUS_DRAFT, $created['body']['status']);
        self::assertSame($customerId, $created['body']['customer_id']);
        self::assertSame('PO-4711', $created['body']['customer_reference']);
        $proposalId = (int)$created['body']['entity_id'];
        self::assertGreaterThan(0, $proposalId, 'The server assigns the identity.');

        // POST /V1/sales-proposals/:id/items — the total is computed here, never accepted.
        $withItems = $this->request('POST', "/V1/sales-proposals/{$proposalId}/items", [
            'items' => [
                ['sku' => self::PRODUCT_SKU, 'qty' => 3, 'negotiated_price' => 7.5, 'sort_order' => 1],
            ],
        ], $token);

        self::assertSame(200, $withItems['status']);
        self::assertCount(1, $withItems['body']['items']);
        self::assertSame(self::PRODUCT_SKU, $withItems['body']['items'][0]['sku']);
        self::assertEqualsWithDelta(22.5, $withItems['body']['items'][0]['row_total'], 0.001);
        self::assertEqualsWithDelta(22.5, $withItems['body']['grand_total'], 0.001, '3 x 7.50, server-computed.');
        self::assertSame(ProposalInterface::STATUS_DRAFT, $withItems['body']['status'], 'Adding items is not opening.');

        // POST /V1/sales-proposals/:id/open — the offer is published to the customer.
        $opened = $this->request('POST', "/V1/sales-proposals/{$proposalId}/open", [], $token);

        self::assertSame(200, $opened['status']);
        self::assertSame(ProposalInterface::STATUS_OPEN, $opened['body']['status']);
        self::assertSame(
            ProposalInterface::STATUS_OPEN,
            $this->rawColumn($proposalId, 'status'),
            'The status the client is told is the status the table holds.'
        );

        // GET /V1/sales-proposals/:id
        $fetched = $this->request('GET', "/V1/sales-proposals/{$proposalId}", null, $token);

        self::assertSame(200, $fetched['status']);
        self::assertSame($proposalId, (int)$fetched['body']['entity_id']);
        self::assertSame(ProposalInterface::STATUS_OPEN, $fetched['body']['status']);

        // GET /V1/sales-proposals?searchCriteria=... — the whole-catalogue read.
        $listed = $this->request(
            'GET',
            '/V1/sales-proposals?' . $this->filterQuery(ProposalInterface::CUSTOMER_ID, $customerId),
            null,
            $token
        );

        self::assertSame(200, $listed['status']);
        self::assertSame([$proposalId], $this->idsOf($listed['body']));
        self::assertSame(1, (int)$listed['body']['total_count']);

        // GET /V1/customers/:customerId/sales-proposals — the sales-plane equivalent of /mine.
        $openFilter = $this->filterQuery(ProposalInterface::STATUS, ProposalInterface::STATUS_OPEN);
        $forCustomer = $this->request(
            'GET',
            "/V1/customers/{$customerId}/sales-proposals?" . $openFilter,
            null,
            $token
        );

        self::assertSame(200, $forCustomer['status']);
        self::assertSame([$proposalId], $this->idsOf($forCustomer['body']));

        // DELETE /V1/sales-proposals/:id — revocation is a transition, not a deletion.
        $revoked = $this->request('DELETE', "/V1/sales-proposals/{$proposalId}", null, $token);

        self::assertSame(200, $revoked['status']);
        self::assertSame(ProposalInterface::STATUS_REVOKED, $revoked['body']['status']);
        self::assertSame(
            ProposalInterface::STATUS_REVOKED,
            $this->rawColumn($proposalId, 'status'),
            'The row survives revocation — an offer that was withdrawn still happened.'
        );
    }

    /**
     * DELETE /V1/sales-proposals/:id/items/:itemId — the fourth management route, and the only one the
     * lifecycle above does not reach (removing an item and then opening would prove less than opening
     * with it).
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testRemoveItemRecomputesTheTotal(): void
    {
        $token = $this->fullSalesToken();
        $proposalId = (int)$this->createDraft($token)['entity_id'];

        $withItem = $this->request('POST', "/V1/sales-proposals/{$proposalId}/items", [
            'items' => [['sku' => self::PRODUCT_SKU, 'qty' => 2, 'negotiated_price' => 4.0]],
        ], $token);
        self::assertSame(200, $withItem['status']);
        self::assertEqualsWithDelta(8.0, $withItem['body']['grand_total'], 0.001);

        $itemId = (int)$withItem['body']['items'][0]['item_id'];
        $removed = $this->request('DELETE', "/V1/sales-proposals/{$proposalId}/items/{$itemId}", null, $token);

        self::assertSame(200, $removed['status']);
        self::assertSame([], $removed['body']['items']);
        self::assertEqualsWithDelta(0.0, $removed['body']['grand_total'], 0.001, 'The total follows the items.');
    }
}
