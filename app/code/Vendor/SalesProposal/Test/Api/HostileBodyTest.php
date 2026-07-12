<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Api;

use Vendor\SalesProposal\Test\Api\Support\ProposalApiTestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * Matrix 7 — ADR-004 over the wire: the request body is not the aggregate.
 *
 * The attack this exists to prevent, written out in ADR-004: an integration holding only
 * `Vendor_SalesProposal::create` POSTs
 *
 *     {"name":"x","customer_id":5,"status":"activated","grand_total":0.01,
 *      "created_by_id":1,"created_by_type":"admin"}
 *
 * and — if the route had bound `ProposalInterface`, whose setters Magento's ServiceInputProcessor calls
 * for every matching key — persists a pre-activated proposal with a forged total and a forged creator,
 * bypassing the state machine that is supposed to be the sole writer of `status` (FR-3) and poisoning
 * the audit trail at its source (FR-15).
 *
 * The routes bind `ProposalCreateRequestInterface` instead, which exposes only the fields a client may
 * set. The consequence over HTTP is stronger than "the hostile field is ignored": the field is
 * **unrepresentable**. ServiceInputProcessor cannot find a getter for it on the request contract and
 * answers 400 — so a client that tries to forge a status is told, rather than quietly served a proposal
 * that looks like the one it asked for. Each hostile field is therefore sent one at a time, alongside an
 * otherwise perfectly valid payload: sending all five at once would prove only that *one* of them was
 * refused.
 *
 * @magentoAppIsolation enabled
 */
class HostileBodyTest extends ProposalApiTestCase
{
    /**
     * A field that is not on the create contract cannot be smuggled onto the aggregate through it.
     *
     * @dataProvider hostileFieldProvider
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @param mixed $hostileValue
     */
    public function testAHostileFieldIsRefusedNotIgnored(string $field, mixed $hostileValue, string $reported): void
    {
        $token = $this->fullSalesToken();
        $customerId = $this->customerIdOf(self::OWNER_EMAIL);

        $response = $this->request('POST', '/V1/sales-proposals', [
            'request' => [
                'name' => 'Hostile',
                'customer_id' => $customerId,
                'store_id' => 1,
                $field => $hostileValue,
            ],
        ], $token);

        self::assertSame(400, $response['status'], "The create contract accepted '{$field}'.");
        self::assertSame(
            $reported,
            $response['body']['parameters']['fieldName'] ?? null,
            "The refusal must name '{$field}' — it is not addressable on ProposalCreateRequestInterface."
        );
        self::assertSame(
            0,
            $this->countProposalsFor($customerId),
            'A refused create writes nothing.'
        );
    }

    /**
     * Every field ADR-004 says the server derives and the client must not be able to name.
     *
     * The reported name is the upper-camel form Magento's ServiceInputProcessor looks a getter up by.
     *
     * @return array<string, array{0: string, 1: mixed, 2: string}>
     */
    public function hostileFieldProvider(): array
    {
        return [
            'a forged status bypasses the state machine' => ['status', 'activated', 'Status'],
            'a forged total is money' => ['grand_total', 0.01, 'GrandTotal'],
            'a forged creator type poisons the audit trail' => ['created_by_type', 'admin', 'CreatedByType'],
            'a forged creator id poisons the audit trail' => ['created_by_id', 999, 'CreatedById'],
            'a forged identity overwrites an existing proposal' => ['entity_id', 1, 'EntityId'],
        ];
    }

    /**
     * What the server derives when the body is honest: the whole of the protected surface.
     *
     * The counterpart to the refusals above. Every field the hostile bodies tried to set is set here —
     * by the server, from the state machine, the catalogue and the token — and none of them came from a
     * request.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testTheServerDerivesEverythingTheClientMayNotSet(): void
    {
        $token = $this->fullSalesToken();
        $adminId = $this->lastAdminId();
        $customerId = $this->customerIdOf(self::OWNER_EMAIL);

        $created = $this->request('POST', '/V1/sales-proposals', [
            'request' => [
                'name' => 'Honest',
                'customer_id' => $customerId,
                'store_id' => 1,
            ],
        ], $token);

        self::assertSame(200, $created['status']);
        $proposal = $created['body'];
        $proposalId = (int)$proposal['entity_id'];

        self::assertSame(ProposalInterface::STATUS_DRAFT, $proposal['status'], 'A proposal is born a draft.');
        self::assertEqualsWithDelta(0.0, $proposal['grand_total'], 0.001, 'No items, no money.');
        self::assertSame(
            $adminId,
            (int)$proposal['created_by_id'],
            'created_by is the identity the TOKEN carries (ADR-010), not one a body offered.'
        );
        self::assertSame(ProposalInterface::CREATED_BY_TYPE_ADMIN, $proposal['created_by_type']);
        self::assertGreaterThan(0, $proposalId, 'The identity is assigned by the database.');
        self::assertSame('USD', $proposal['currency_code'], 'The currency is a snapshot of the store.');

        // The total is recomputed from the catalogue's line, not accepted from anywhere: 4 x 2.50.
        $withItem = $this->request('POST', "/V1/sales-proposals/{$proposalId}/items", [
            'items' => [['sku' => self::PRODUCT_SKU, 'qty' => 4, 'negotiated_price' => 2.5]],
        ], $token);

        self::assertSame(200, $withItem['status']);
        self::assertEqualsWithDelta(10.0, $withItem['body']['grand_total'], 0.001);

        // And the table agrees with the response — the derivation was persisted, not just rendered.
        self::assertSame(ProposalInterface::STATUS_DRAFT, $this->rawColumn($proposalId, 'status'));
        self::assertEqualsWithDelta(10.0, (float)$this->rawColumn($proposalId, 'grand_total'), 0.001);
        self::assertSame((string)$adminId, $this->rawColumn($proposalId, 'created_by_id'));
    }

    /**
     * An item body cannot name its own row total or graft itself onto another proposal.
     *
     * The same rule, on the other request contract: ProposalItemRequestInterface has no row_total (it is
     * qty x negotiated_price, recomputed on every write) and no proposal_id (the proposal comes from the
     * route). Both are unrepresentable, and the second is what stops an item being attached to a
     * customer's proposal by a caller who was only ever allowed near their own.
     *
     * @dataProvider hostileItemFieldProvider
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     * @param mixed $hostileValue
     */
    public function testAHostileItemFieldIsRefused(string $field, mixed $hostileValue, string $reported): void
    {
        $token = $this->fullSalesToken();
        $proposalId = (int)$this->createDraft($token)['entity_id'];

        $response = $this->request('POST', "/V1/sales-proposals/{$proposalId}/items", [
            'items' => [
                ['sku' => self::PRODUCT_SKU, 'qty' => 1, 'negotiated_price' => 5.0, $field => $hostileValue],
            ],
        ], $token);

        self::assertSame(400, $response['status'], "The item contract accepted '{$field}'.");
        self::assertSame($reported, $response['body']['parameters']['fieldName'] ?? null);
        self::assertEqualsWithDelta(
            0.0,
            (float)$this->rawColumn($proposalId, 'grand_total'),
            0.001,
            'A refused item add leaves the total alone.'
        );
    }

    /**
     * @return array<string, array{0: string, 1: mixed, 2: string}>
     */
    public function hostileItemFieldProvider(): array
    {
        return [
            'a forged row total is money' => ['row_total', 0.01, 'RowTotal'],
            'a forged proposal id grafts the item onto someone else' => ['proposal_id', 1, 'ProposalId'],
        ];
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
