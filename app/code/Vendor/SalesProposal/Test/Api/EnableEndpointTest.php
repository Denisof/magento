<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Api;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\CatalogInventory\Model\Indexer\Stock\Processor as StockIndexerProcessor;
use Vendor\SalesProposal\Test\Api\Support\ProposalApiTestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * The enable endpoint, proven from the outside (bolt 009): POST /V1/sales-proposals/mine/:id/enable
 * over real HTTP, authenticated by Magento's own token stack, answered by the route in
 * SalesProposalApi/etc/webapi.xml and the materializer behind it.
 *
 * What only this suite can prove: that the route is really closed to the anonymous and the foreign,
 * that the terms gate and the materializer's refusals reach a client with their stable error codes and
 * correct statuses (ADR-011), and that FR-6's idempotence holds over the wire — a double POST is two
 * 200s and ONE cart.
 *
 * Quotes created here are made by the web server's process and are therefore committed: no fixture
 * rollback will take them back, so the class watermarks the quote table the same way the base class
 * watermarks proposals, scoped to the fixture customers.
 *
 * @magentoAppIsolation enabled
 */
class EnableEndpointTest extends ProposalApiTestCase
{
    /**
     * The highest quote id that existed before this test ran; everything above it that belongs to a
     * fixture customer was created by this test and is deleted afterwards.
     */
    private ?int $quoteWatermark = null;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->quoteWatermark = (int)$this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('quote'), ['MAX(entity_id)'])
        );
    }

    /**
     * @inheritDoc
     */
    protected function tearDown(): void
    {
        $fixtureCustomerIds = array_filter([
            $this->customerIdIfExists(self::OWNER_EMAIL),
            $this->customerIdIfExists(self::OTHER_EMAIL),
        ]);
        if ($fixtureCustomerIds !== []) {
            $this->connection->delete(
                $this->resource->getTableName('quote'),
                [
                    'entity_id > ?' => (int)$this->quoteWatermark,
                    'customer_id IN (?)' => $fixtureCustomerIds,
                ]
            );
        }

        parent::tearDown();
    }

    /**
     * The happy path, wire to table: the owner enables an open proposal with accepted terms and gets
     * 200 with the proposal activated — and the table agrees on every fact the response claims:
     * status, terms_accepted_at, activated_at, and an active quote row linked by materialized_quote_id.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testTheOwnerEnablesAnOpenProposal(): void
    {
        $proposalId = $this->openProposalFor(self::OWNER_EMAIL);
        $ownerToken = $this->customerToken(self::OWNER_EMAIL);

        $response = $this->request(
            'POST',
            "/V1/sales-proposals/mine/{$proposalId}/enable",
            ['accept_terms' => true],
            $ownerToken
        );

        self::assertSame(200, $response['status'], json_encode($response['body']));
        self::assertSame(ProposalInterface::STATUS_ACTIVATED, $response['body']['status']);

        self::assertSame(ProposalInterface::STATUS_ACTIVATED, $this->rawColumn($proposalId, 'status'));
        self::assertNotNull($this->rawColumn($proposalId, 'terms_accepted_at'), 'Enabling constitutes acceptance.');
        self::assertNotNull($this->rawColumn($proposalId, 'activated_at'));

        $quoteId = (int)$this->rawColumn($proposalId, 'materialized_quote_id');
        self::assertGreaterThan(0, $quoteId, 'The proposal must point at its materialized quote.');
        self::assertSame(
            '1',
            $this->quoteColumn($quoteId, 'is_active'),
            'The materialized quote is the customer\'s active cart.'
        );
    }

    /**
     * Double-enable is idempotent over the wire (FR-6): the second POST is another 200, the linkage is
     * unchanged, and not a single quote row was added — the materializer switched, it did not rebuild.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testDoubleEnableIsIdempotentAndCreatesNoSecondQuote(): void
    {
        $proposalId = $this->openProposalFor(self::OWNER_EMAIL);
        $ownerToken = $this->customerToken(self::OWNER_EMAIL);
        $path = "/V1/sales-proposals/mine/{$proposalId}/enable";

        $first = $this->request('POST', $path, ['accept_terms' => true], $ownerToken);
        self::assertSame(200, $first['status'], json_encode($first['body']));
        $quoteId = (int)$this->rawColumn($proposalId, 'materialized_quote_id');
        $quoteRowsAfterFirst = $this->countCustomerQuotesAboveWatermark(self::OWNER_EMAIL);

        $second = $this->request('POST', $path, ['accept_terms' => true], $ownerToken);

        self::assertSame(200, $second['status'], 'The second enable is a success, not a conflict.');
        self::assertSame(ProposalInterface::STATUS_ACTIVATED, $second['body']['status']);
        self::assertSame(
            (string)$quoteId,
            $this->rawColumn($proposalId, 'materialized_quote_id'),
            'The linkage must not move.'
        );
        self::assertSame(
            $quoteRowsAfterFirst,
            $this->countCustomerQuotesAboveWatermark(self::OWNER_EMAIL),
            'The second enable must not add a single quote row.'
        );
    }

    /**
     * No token, no activation: the route is on the customer plane and an anonymous caller gets 401
     * before any service code runs.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testAnonymousIsRefusedWith401(): void
    {
        $proposalId = $this->openProposalFor(self::OWNER_EMAIL);

        $response = $this->request(
            'POST',
            "/V1/sales-proposals/mine/{$proposalId}/enable",
            ['accept_terms' => true]
        );

        self::assertSame(401, $response['status']);
        self::assertSame(
            ProposalInterface::STATUS_OPEN,
            $this->rawColumn($proposalId, 'status'),
            'An anonymous attempt must change nothing.'
        );
    }

    /**
     * The existence oracle stays closed on the write plane: another customer's enable answers with the
     * byte-identical 404 a nonexistent proposal produces (trace excluded — the developer-mode trace is
     * core's affordance, not the contract; see CustomerPlaneTest), and nothing changes: no status
     * move, no terms stamp, no cart.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testAForeignEnableIsIndistinguishableFromAMissingProposal(): void
    {
        $foreignId = $this->openProposalFor(self::OWNER_EMAIL);
        $imaginaryId = $foreignId + 999_000;
        $intruder = $this->customerToken(self::OTHER_EMAIL);

        $foreign = $this->request(
            'POST',
            "/V1/sales-proposals/mine/{$foreignId}/enable",
            ['accept_terms' => true],
            $intruder
        );
        $imaginary = $this->request(
            'POST',
            "/V1/sales-proposals/mine/{$imaginaryId}/enable",
            ['accept_terms' => true],
            $intruder
        );

        self::assertSame(404, $foreign['status'], 'Someone else\'s proposal does not exist, as far as you know.');
        self::assertSame(404, $imaginary['status']);

        $foreignBody = $this->withoutTrace($foreign['body']);
        $imaginaryBody = $this->withoutTrace($imaginary['body']);
        $foreignBody['parameters'] = array_diff($foreignBody['parameters'] ?? [], [(string)$foreignId]);
        $imaginaryBody['parameters'] = array_diff($imaginaryBody['parameters'] ?? [], [(string)$imaginaryId]);
        self::assertSame($foreignBody, $imaginaryBody, 'Only the id the caller supplied may differ.');

        self::assertSame(ProposalInterface::STATUS_OPEN, $this->rawColumn($foreignId, 'status'));
        self::assertNull($this->rawColumn($foreignId, 'terms_accepted_at'), 'A foreign caller leaves zero trace.');
        self::assertNull($this->rawColumn($foreignId, 'materialized_quote_id'));
    }

    /**
     * The terms gate over the wire: accept_terms: false is a 400 carrying the stable terms_not_accepted
     * code, and nothing is persisted — no stamp, no status change, no cart. An ABSENT flag is refused
     * by the framework itself (a required scalar with no default cannot be omitted), which is a 400
     * without the module's code: the field is unrepresentable-as-absent, the same shape-of-the-contract
     * defense ADR-004 relies on.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testUnacceptedTermsAreA400AndWriteNothing(): void
    {
        $proposalId = $this->openProposalFor(self::OWNER_EMAIL);
        $ownerToken = $this->customerToken(self::OWNER_EMAIL);
        $path = "/V1/sales-proposals/mine/{$proposalId}/enable";

        $refused = $this->request('POST', $path, ['accept_terms' => false], $ownerToken);
        self::assertSame(400, $refused['status']);
        self::assertSame('terms_not_accepted', $this->errorCodeOf($refused['body']));

        $absent = $this->request('POST', $path, [], $ownerToken);
        self::assertSame(400, $absent['status'], 'An absent flag cannot pass the contract.');

        self::assertSame(ProposalInterface::STATUS_OPEN, $this->rawColumn($proposalId, 'status'));
        self::assertNull($this->rawColumn($proposalId, 'terms_accepted_at'), 'No timestamp on refusal.');
        self::assertNull($this->rawColumn($proposalId, 'materialized_quote_id'));
    }

    /**
     * A proposal the lifecycle forbids enabling: a draft answers 409 (the payload was fine, the world
     * is in the wrong state — ADR-011's conflict semantics, via InvalidTransitionException).
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testEnablingADraftIsA409(): void
    {
        $draftId = $this->draftProposalFor(self::OWNER_EMAIL);
        $ownerToken = $this->customerToken(self::OWNER_EMAIL);

        $response = $this->request(
            'POST',
            "/V1/sales-proposals/mine/{$draftId}/enable",
            ['accept_terms' => true],
            $ownerToken
        );

        self::assertSame(self::HTTP_CONFLICT, $response['status']);
        self::assertSame(ProposalInterface::STATUS_DRAFT, $this->rawColumn($draftId, 'status'));
        self::assertNull($this->rawColumn($draftId, 'materialized_quote_id'));
    }

    /**
     * The read-time expiry rule over the wire (ADR-009): an open proposal whose expires_at has passed
     * — before the sweep has recorded it — is refused with 400 proposal_expired, and nothing is built.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_product.php
     */
    public function testAnExpiredButUnsweptProposalIsA400(): void
    {
        $proposalId = $this->openProposalFor(self::OWNER_EMAIL);
        $this->forceColumn($proposalId, 'expires_at', $this->utc('-1 hour'));
        $ownerToken = $this->customerToken(self::OWNER_EMAIL);

        $response = $this->request(
            'POST',
            "/V1/sales-proposals/mine/{$proposalId}/enable",
            ['accept_terms' => true],
            $ownerToken
        );

        self::assertSame(400, $response['status']);
        self::assertSame('proposal_expired', $this->errorCodeOf($response['body']));
        self::assertSame(ProposalInterface::STATUS_OPEN, $this->rawColumn($proposalId, 'status'));
        self::assertNull($this->rawColumn($proposalId, 'materialized_quote_id'));
    }

    /**
     * Compose an OPEN proposal for the given customer over the sales plane: draft, one negotiated
     * line, published.
     */
    private function openProposalFor(string $email): int
    {
        $proposalId = $this->draftProposalFor($email);

        $opened = $this->request('POST', "/V1/sales-proposals/{$proposalId}/open", [], $this->fullSalesToken());
        self::assertSame(200, $opened['status'], 'Fixture proposal could not be opened: ' . json_encode($opened));

        return $proposalId;
    }

    /**
     * Compose a DRAFT proposal with one negotiated line for the given customer, over the sales plane.
     */
    private function draftProposalFor(string $email): int
    {
        $this->ensureFixtureProductIsIndexed();
        $token = $this->fullSalesToken();
        $proposalId = (int)$this->createDraft($token, [
            'customer_id' => $this->customerIdOf($email),
        ])['entity_id'];

        $withItems = $this->request('POST', "/V1/sales-proposals/{$proposalId}/items", [
            'items' => [
                ['sku' => self::PRODUCT_SKU, 'qty' => 2, 'negotiated_price' => 7.5, 'sort_order' => 1],
            ],
        ], $token);
        self::assertSame(200, $withItems['status'], 'Fixture items could not be added: ' . json_encode($withItems));

        return $proposalId;
    }

    /**
     * Materialize the stock index rows the enable pre-flight reads for the fixture product.
     *
     * The installed store keeps every indexer on Update by Schedule, and no cron runs during a test —
     * so a product created by the fixture has no cataloginventory_stock_status row, MSI's default-stock
     * view resolves it to nothing, and the salability gate would refuse a perfectly stocked product.
     * The test process shares the web server's database, so a row-scoped legacy stock reindex here is
     * exactly what the schedule's consumer would eventually have done (the MSI default stock is a VIEW
     * over the legacy index on a single-source installation — no second index to build).
     */
    private function ensureFixtureProductIsIndexed(): void
    {
        $productId = (int)$this->objectManager->get(ProductRepositoryInterface::class)
            ->get(self::PRODUCT_SKU)
            ->getId();
        $this->objectManager->get(StockIndexerProcessor::class)->reindexRow($productId, true);
    }

    /**
     * Read one column of one quote straight from the table.
     */
    private function quoteColumn(int $quoteId, string $column): ?string
    {
        $value = $this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('quote'), [$column])
                ->where('entity_id = ?', $quoteId)
        );

        return $value === false || $value === null ? null : (string)$value;
    }

    /**
     * How many quote rows above the watermark belong to the given fixture customer.
     */
    private function countCustomerQuotesAboveWatermark(string $email): int
    {
        return (int)$this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('quote'), ['COUNT(*)'])
                ->where('entity_id > ?', (int)$this->quoteWatermark)
                ->where('customer_id = ?', $this->customerIdOf($email))
        );
    }

    /**
     * The fixture customer's id, or null when the fixture has already been rolled back at teardown.
     */
    private function customerIdIfExists(string $email): ?int
    {
        try {
            return $this->customerIdOf($email);
        } catch (\Throwable) {
            return null;
        }
    }
}
