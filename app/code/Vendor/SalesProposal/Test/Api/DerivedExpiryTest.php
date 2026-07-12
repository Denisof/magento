<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Api;

use Vendor\SalesProposal\Test\Api\Support\ProposalApiTestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * Matrix 10 — FR-10's derived expiry, delivered without corrupting the aggregate.
 *
 * An `open` proposal past its `expires_at` is expired in fact long before the nightly sweep records it
 * (ADR-009: the stored column is for querying, the predicate is for deciding). A customer shown "Open"
 * will click Enable and get a 409 they cannot explain — so the read model has to tell the truth.
 *
 * The obvious way to deliver that is one line, and it is a **data-corruption bug**:
 *
 *     if ($expiryChecker->isExpired($proposal)) { $proposal->setStatus(STATUS_EXPIRED); }
 *
 * The repository hands out instances from a request-scope identity map (ADR-005), so the object a read
 * mutates is the same object the next caller in that request receives. Anything that later calls save()
 * on it — the enable flow, an observer, a plugin nobody has written yet — persists `expired` **without
 * passing through the state machine**: no event, no audit line, and a second writer of the status column,
 * which is the invariant (FR-3) the entire lifecycle rests on. Broken by a read.
 *
 * So the derived answer travels *beside* the stored one, as extension attributes, and this test asserts
 * both halves of that from outside the process:
 *
 *   - the client is told the truth (`effective_status: expired`, `is_expired: true`);
 *   - the database still says `open` **after** the read.
 *
 * The second assertion is the one that would have caught the bug. A unit test can assert the returned
 * instance was not mutated; only a real request can assert that nothing downstream of it wrote the
 * mutation back.
 *
 * The cron is deliberately not run: this is the window between the moment a proposal expires and the
 * moment the sweep notices, which is precisely where FR-10 lives.
 *
 * @magentoAppIsolation enabled
 */
class DerivedExpiryTest extends ProposalApiTestCase
{
    /**
     * A lapsed open proposal reads as expired and stays open in the table.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testALapsedOpenProposalRendersExpiredWithoutBeingWrittenExpired(): void
    {
        $salesToken = $this->fullSalesToken();
        $proposalId = (int)$this->createDraft($salesToken, ['expires_at' => $this->utc('+2 days')])['entity_id'];

        $this->request('POST', "/V1/sales-proposals/{$proposalId}/items", [
            'items' => [['sku' => self::PRODUCT_SKU, 'qty' => 1, 'negotiated_price' => 12.0]],
        ], $salesToken);
        self::assertSame(
            200,
            $this->request('POST', "/V1/sales-proposals/{$proposalId}/open", [], $salesToken)['status']
        );

        // Time passes. The expiry is moved into the past behind the domain's back, because the domain
        // rightly refuses to create one there (expiry_in_past), and the cron is NOT run — this is the
        // window FR-10 is about.
        $this->forceColumn($proposalId, ProposalInterface::EXPIRES_AT, $this->utc('-1 hour'));
        self::assertSame(
            ProposalInterface::STATUS_OPEN,
            $this->rawColumn($proposalId, 'status'),
            'Precondition: the sweep has not run, so the stored status is still open.'
        );

        $read = $this->request(
            'GET',
            "/V1/sales-proposals/mine/{$proposalId}",
            null,
            $this->customerToken(self::OWNER_EMAIL)
        );

        self::assertSame(200, $read['status']);

        // What the client is told.
        self::assertSame(
            ProposalInterface::STATUS_OPEN,
            $read['body']['status'],
            'The stored status is reported truthfully — it really is open.'
        );
        self::assertTrue(
            $read['body']['extension_attributes']['is_expired'],
            'And the predicate says it has lapsed.'
        );
        self::assertSame(
            ProposalInterface::STATUS_EXPIRED,
            $read['body']['extension_attributes']['effective_status'],
            'effective_status is what the client renders, so the customer is never invited to enable a dead offer.'
        );

        // What the database holds, *after* the read. This is the assertion the naive implementation fails.
        self::assertSame(
            ProposalInterface::STATUS_OPEN,
            $this->rawColumn($proposalId, 'status'),
            'A READ MUST NOT WRITE. If this is "expired", the read model mutated the aggregate and the '
            . 'state machine is no longer the sole writer of status (FR-3).'
        );
    }

    /**
     * The same derivation on the list route, and it costs no query.
     *
     * getList() must project every row of the page (the predicate is pure and in-memory, ADR-009), or a
     * customer's proposal list would contradict the detail page they clicked through to.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     */
    public function testTheListProjectsDerivedExpiryToo(): void
    {
        $salesToken = $this->fullSalesToken();

        $lapsedId = (int)$this->createDraft($salesToken, ['expires_at' => $this->utc('+2 days')])['entity_id'];
        $liveId = (int)$this->createDraft($salesToken, ['expires_at' => $this->utc('+2 days')])['entity_id'];

        foreach ([$lapsedId, $liveId] as $id) {
            $this->request('POST', "/V1/sales-proposals/{$id}/open", [], $salesToken);
        }
        $this->forceColumn($lapsedId, ProposalInterface::EXPIRES_AT, $this->utc('-1 minute'));

        $listed = $this->request(
            'GET',
            '/V1/sales-proposals/mine?searchCriteria[current_page]=1',
            null,
            $this->customerToken(self::OWNER_EMAIL)
        );

        self::assertSame(200, $listed['status']);

        $byId = [];
        foreach ($listed['body']['items'] as $item) {
            $byId[(int)$item['entity_id']] = $item;
        }

        self::assertArrayHasKey($lapsedId, $byId);
        self::assertArrayHasKey($liveId, $byId);

        self::assertTrue($byId[$lapsedId]['extension_attributes']['is_expired']);
        self::assertSame(
            ProposalInterface::STATUS_EXPIRED,
            $byId[$lapsedId]['extension_attributes']['effective_status']
        );

        self::assertFalse($byId[$liveId]['extension_attributes']['is_expired'], 'A live offer is not expired.');
        self::assertSame(
            ProposalInterface::STATUS_OPEN,
            $byId[$liveId]['extension_attributes']['effective_status'],
            'effective_status is the stored status verbatim when nothing has lapsed.'
        );

        self::assertSame(
            ProposalInterface::STATUS_OPEN,
            $this->rawColumn($lapsedId, 'status'),
            'A list is a read, and a read must not write either.'
        );
    }
}
