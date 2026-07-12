<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Api;

use Vendor\SalesProposal\Test\Api\Support\ProposalApiTestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * Matrix 3 and 8 — the four ACL children are load-bearing, and the sales plane is not the customer's.
 *
 * The invariant: `acl.xml` carves the sales plane into four permissions, and each one really is the
 * only key to its routes. A single `Vendor_SalesProposal::proposal` catch-all — which is what this
 * degrades into the first time someone "simplifies" the file — would let a read-only reporting
 * integration revoke a customer's offer. Nothing but a request over HTTP with a deliberately narrow
 * role can tell the two configurations apart: every unit and integration test in this repository passes
 * either way.
 *
 * A role holding only ::view_all is therefore given the whole sales plane to try. It must succeed at
 * exactly the two read routes and be refused at the four that change something.
 *
 * The refusal is **401**, not 403 (see AuthenticationTest): core's RequestValidator throws
 * HTTP_UNAUTHORIZED for both "no token" and "insufficient token", and the implementation plan's 403 is
 * simply wrong about Magento. It is asserted as 401 because that is what a client receives.
 *
 * @magentoAppIsolation enabled
 */
class AclGranularityTest extends ProposalApiTestCase
{
    /**
     * A ::view_all role reads, and is refused everything else.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testViewAllRoleMayReadButMayNotWrite(): void
    {
        $customerId = $this->customerIdOf(self::OWNER_EMAIL);
        $proposalId = (int)$this->createDraft($this->fullSalesToken())['entity_id'];

        $viewer = $this->salesToken([self::ACL_VIEW_ALL]);

        // The permission it holds. If these were refused, the four refusals below would prove nothing —
        // they would only prove the token was broken.
        self::assertSame(
            200,
            $this->request('GET', "/V1/sales-proposals/{$proposalId}", null, $viewer)['status'],
            '::view_all must be able to read one proposal.'
        );
        self::assertSame(
            200,
            $this->request(
                'GET',
                '/V1/sales-proposals?' . $this->filterQuery(ProposalInterface::CUSTOMER_ID, $customerId),
                null,
                $viewer
            )['status'],
            '::view_all must be able to list proposals.'
        );

        // The four it does not hold.
        $refusals = [
            'create (::create)' => $this->request('POST', '/V1/sales-proposals', [
                'request' => ['name' => 'Forbidden', 'customer_id' => $customerId, 'store_id' => 1],
            ], $viewer),
            'add items (::manage_items)' => $this->request('POST', "/V1/sales-proposals/{$proposalId}/items", [
                'items' => [['sku' => self::PRODUCT_SKU, 'qty' => 1, 'negotiated_price' => 1.0]],
            ], $viewer),
            'open (::create)' => $this->request('POST', "/V1/sales-proposals/{$proposalId}/open", [], $viewer),
            'revoke (::revoke)' => $this->request('DELETE', "/V1/sales-proposals/{$proposalId}", null, $viewer),
        ];

        foreach ($refusals as $operation => $response) {
            self::assertSame(401, $response['status'], "A ::view_all role was allowed to {$operation}.");
        }

        // And the refusals were refusals, not silent failures: the draft is untouched.
        self::assertSame(ProposalInterface::STATUS_DRAFT, $this->rawColumn($proposalId, 'status'));
    }

    /**
     * ::manage_items is not ::create — the two are separate keys, and holding one is not holding the other.
     *
     * Without this, a single "manage proposals" resource split into four names but granted as a block
     * would still pass the test above.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testManageItemsRoleMayNotCreateOrRevoke(): void
    {
        $customerId = $this->customerIdOf(self::OWNER_EMAIL);
        $proposalId = (int)$this->createDraft($this->fullSalesToken())['entity_id'];

        $itemsOnly = $this->salesToken([self::ACL_MANAGE_ITEMS]);

        self::assertSame(
            200,
            $this->request('POST', "/V1/sales-proposals/{$proposalId}/items", [
                'items' => [['sku' => self::PRODUCT_SKU, 'qty' => 1, 'negotiated_price' => 2.0]],
            ], $itemsOnly)['status'],
            '::manage_items must be able to add an item.'
        );

        self::assertSame(401, $this->request('POST', '/V1/sales-proposals', [
            'request' => ['name' => 'Forbidden', 'customer_id' => $customerId, 'store_id' => 1],
        ], $itemsOnly)['status'], '::manage_items must not be able to create.');

        self::assertSame(
            401,
            $this->request('DELETE', "/V1/sales-proposals/{$proposalId}", null, $itemsOnly)['status'],
            '::manage_items must not be able to revoke.'
        );
    }

    /**
     * Matrix 8 — a customer token is not a sales-plane token.
     *
     * `self` is the customer plane's key and it opens nothing on the sales plane. Bolt 004 also asserts
     * this inside the service (ProposalManagement::assertSalesPlane), and that layer matters — it is what
     * still holds when the caller is the storefront controller. But the ACL is the layer a REST client
     * meets first, and this is the test that says so.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     */
    public function testCustomerTokenIsRefusedOnTheSalesPlane(): void
    {
        $customerToken = $this->customerToken(self::OWNER_EMAIL);
        $customerId = $this->customerIdOf(self::OWNER_EMAIL);

        $response = $this->request('POST', '/V1/sales-proposals', [
            'request' => ['name' => 'Self-issued', 'customer_id' => $customerId, 'store_id' => 1],
        ], $customerToken);

        self::assertSame(401, $response['status'], 'A customer must not be able to create proposals.');
        self::assertSame(
            0,
            $this->countProposalsFor($customerId),
            'A refused create writes nothing — not even for the customer who asked.'
        );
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
