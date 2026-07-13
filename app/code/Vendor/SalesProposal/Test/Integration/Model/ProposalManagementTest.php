<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Model;

use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Model\Event\ProposalActivatedPayload;
use Vendor\SalesProposal\Model\Event\ProposalCreatedPayload;
use Vendor\SalesProposal\Model\Event\ProposalExpiredPayload;
use Vendor\SalesProposal\Model\Event\ProposalOpenedPayload;
use Vendor\SalesProposal\Model\Event\ProposalOrderedPayload;
use Vendor\SalesProposal\Model\Event\ProposalRevokedPayload;
use Vendor\SalesProposal\Test\Integration\Support\ManagementIntegrationTestCase;
use Vendor\SalesProposal\Test\Integration\Support\PayloadSpyObserver;
use Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemRequestInterface;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\Exception\ProposalStateConflictException;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * The management service against the whole real stack: real database, real catalog, real customers,
 * real store configuration, real event manager, real audit file.
 *
 * The unit suite already proves the service's logic against mocks. Four things only this file can prove,
 * and they are the reason it exists:
 *
 * - **the columns**. status = draft, the store's own base currency, the resolved actor's created_by_*
 *   and the repository's grand_total are asserted by reading the row, not by asking the object that
 *   claims to have been saved. A mass-assignment defense (ADR-004) that is only asserted on the object
 *   is not asserted at all;
 * - **the audit hole bolt 004 closed**. Creation is not a transition, so the state machine never fired
 *   for it and, before this bolt, a proposal could be created leaving no audit record — a hole in FR-15.
 *   Proving it is closed means one new, parseable line in the real audit file, written by the real
 *   observer through the real Monolog channel;
 * - **the 409**. Item mutation outside draft is a conflict, not bad input (ADR-011), and the rows must
 *   be exactly as they were afterwards;
 * - **delegation**. open() and revoke() write no status and dispatch no event of their own: the audit
 *   line that appears is the state machine's, which is only visible when the state machine is real.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Customer/_files/customer.php
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class ProposalManagementTest extends ManagementIntegrationTestCase
{
    /**
     * Every event the module can emit, so a spy can prove that exactly one of them fired.
     */
    private const ALL_EVENTS = [
        ProposalCreatedPayload::EVENT_NAME,
        ProposalOpenedPayload::EVENT_NAME,
        ProposalActivatedPayload::EVENT_NAME,
        ProposalOrderedPayload::EVENT_NAME,
        ProposalRevokedPayload::EVENT_NAME,
        ProposalExpiredPayload::EVENT_NAME,
    ];

    /**
     * create() writes a draft whose every server-owned field came from the server.
     *
     * The request supplies a name, a customer, a store, a reference, an expiry and two fees. Everything
     * else on the row is derived: the status literal, the currency snapshot taken from the store, the
     * creator taken from the authenticated identity, and the grand total computed by the repository —
     * fees included, which is the only money a proposal has before it has items.
     */
    public function testCreatePersistsADraftWhoseDerivedFieldsAreAllServerOwned(): void
    {
        $customerId = $this->customerIdOf();
        $expiresAt = $this->utc('+30 days');

        $proposal = $this->management()->create($this->createRequest(
            [
                ProposalCreateRequestInterface::NAME => 'Q3 negotiated offer',
                ProposalCreateRequestInterface::CUSTOMER_ID => $customerId,
                ProposalCreateRequestInterface::STORE_ID => 1,
                ProposalCreateRequestInterface::CUSTOMER_REFERENCE => 'PO-4711',
                ProposalCreateRequestInterface::EXPIRES_AT => $expiresAt,
            ],
            [
                ['label' => 'Rush handling', 'amount' => 25.0, 'taxClassId' => $this->existingTaxClassId()],
                // Zero is a legal fee AMOUNT: a waived charge is a real negotiated outcome.
                ['label' => 'Waived pallet deposit', 'amount' => 0.0],
                ['label' => 'Freight', 'amount' => 5.5],
            ]
        ));

        $proposalId = (int)$proposal->getEntityId();
        self::assertGreaterThan(0, $proposalId, 'create() must return the persisted aggregate.');

        self::assertSame(ProposalInterface::STATUS_DRAFT, $this->rawColumn($proposalId, 'status'));
        self::assertSame((string)$customerId, $this->rawColumn($proposalId, 'customer_id'));
        self::assertSame('1', $this->rawColumn($proposalId, 'store_id'));
        self::assertSame('Q3 negotiated offer', $this->rawColumn($proposalId, 'name'));
        self::assertSame('PO-4711', $this->rawColumn($proposalId, 'customer_reference'));
        self::assertSame($expiresAt, $this->rawColumn($proposalId, 'expires_at'));

        // The currency is the store's, read from the store (CP1-D). The request has nowhere to put one.
        self::assertSame(
            $this->baseCurrencyOf(1),
            $this->rawColumn($proposalId, 'currency_code'),
            'currency_code must be the store base currency snapshot, never a client-supplied value.'
        );
        self::assertSame('USD', $this->rawColumn($proposalId, 'currency_code'));

        // The creator is the authenticated identity, not an argument: there is no argument (ADR-010).
        self::assertSame((string)self::ADMIN_ID, $this->rawColumn($proposalId, 'created_by_id'));
        self::assertSame(
            ProposalInterface::CREATED_BY_TYPE_ADMIN,
            $this->rawColumn($proposalId, 'created_by_type')
        );

        // 25.0 + 0.0 + 5.5, computed by the repository at decimal(20,4).
        self::assertSame('30.5000', $this->rawColumn($proposalId, 'grand_total'));

        self::assertSame([], $this->itemRows($proposalId), 'A new proposal has no items.');
        self::assertNotNull($this->rawColumn($proposalId, 'created_at'));
    }

    /**
     * The currency snapshot follows the STORE, not the installation default.
     *
     * Asserted on a store whose website has a different base currency, because a test on the default
     * store cannot tell "read from the store" apart from "hardcoded USD".
     *
     * @magentoDataFixture Magento/Store/_files/second_website_with_base_second_currency.php
     * @magentoDataFixture Magento/Customer/_files/customer_for_second_website.php
     */
    public function testCreateSnapshotsTheBaseCurrencyOfTheStoreItIsCreatedFor(): void
    {
        $storeId = $this->storeIdOf(self::SECOND_STORE_CODE);
        $customerId = $this->customerIdOf(self::FIXTURE_CUSTOMER_EMAIL, $this->websiteIdOfStore($storeId));

        self::assertSame('EUR', $this->baseCurrencyOf($storeId), 'Precondition: the store is a EUR store.');
        self::assertSame('USD', $this->baseCurrencyOf(1), 'Precondition: the default store is not.');

        $proposal = $this->management()->create($this->createRequest([
            ProposalCreateRequestInterface::CUSTOMER_ID => $customerId,
            ProposalCreateRequestInterface::STORE_ID => $storeId,
        ]));

        self::assertSame(
            'EUR',
            $this->rawColumn((int)$proposal->getEntityId(), 'currency_code'),
            'The snapshot must be the base currency of the proposal\'s own store.'
        );
    }

    /**
     * ADR-004, the hostile body: a request carrying server-owned fields persists none of them.
     *
     * The request object is a DataObject, so a field the contract does not expose can still be *put* on
     * it — which is exactly what a deserializer confronted with a hostile body would do if the contract
     * were the aggregate. What matters is that none of it reaches the row: status, grand_total,
     * created_by_*, currency_code and entity_id are all derived server-side, and the mapping in create()
     * simply never looks at them.
     */
    public function testAHostileCreateBodyPersistsNoneOfTheServerOwnedFields(): void
    {
        $customerId = $this->customerIdOf();

        $request = $this->createRequest(
            [
                ProposalCreateRequestInterface::NAME => 'Hostile body',
                ProposalCreateRequestInterface::CUSTOMER_ID => $customerId,
                ProposalCreateRequestInterface::STORE_ID => 1,
            ],
            [['label' => 'Handling', 'amount' => 10.0]]
        );
        $request->setData(ProposalInterface::STATUS, ProposalInterface::STATUS_ACTIVATED);
        $request->setData(ProposalInterface::GRAND_TOTAL, 0.01);
        $request->setData(ProposalInterface::CREATED_BY_ID, 999);
        $request->setData(ProposalInterface::CREATED_BY_TYPE, ProposalInterface::CREATED_BY_TYPE_CUSTOMER);
        $request->setData(ProposalInterface::CURRENCY_CODE, 'JPY');
        $request->setData(ProposalInterface::ENTITY_ID, 123456);
        $request->setData(ProposalInterface::MATERIALIZED_QUOTE_ID, 777);
        $request->setData(ProposalInterface::ORDER_ID, 888);
        $request->setData(ProposalInterface::TERMS_ACCEPTED_AT, '2020-01-01 00:00:00');

        $proposal = $this->management()->create($request);
        $proposalId = (int)$proposal->getEntityId();

        self::assertNotSame(123456, $proposalId, 'A client cannot choose the identifier of the row.');
        self::assertSame(ProposalInterface::STATUS_DRAFT, $this->rawColumn($proposalId, 'status'));
        self::assertSame('10.0000', $this->rawColumn($proposalId, 'grand_total'));
        self::assertSame((string)self::ADMIN_ID, $this->rawColumn($proposalId, 'created_by_id'));
        self::assertSame(
            ProposalInterface::CREATED_BY_TYPE_ADMIN,
            $this->rawColumn($proposalId, 'created_by_type')
        );
        self::assertSame('USD', $this->rawColumn($proposalId, 'currency_code'));
        self::assertNull($this->rawColumn($proposalId, 'materialized_quote_id'));
        self::assertNull($this->rawColumn($proposalId, 'order_id'));
        self::assertNull($this->rawColumn($proposalId, 'terms_accepted_at'));
    }

    /**
     * THE HOLE BOLT 004 CLOSED: creation announces itself, and the audit trail records it.
     *
     * Creation is not a transition — draft is the initial state, not the target of a move — so the state
     * machine never fires for it. The event, its payload class and its audit subscription all existed
     * before this bolt; nothing dispatched it. A proposal could therefore be created and leave no trace
     * of who created it, in a module whose whole compliance story is FR-15's "who did what, when".
     *
     * Proving the hole is closed needs the real stack end to end: the real event manager dispatching to
     * the real AuditTrailObserver, which writes through the real Monolog channel to the real file. One
     * new line, parseable on its own, naming the resolved actor.
     */
    public function testCreateDispatchesTheCreatedEventOnceAndWritesExactlyOneAuditLine(): void
    {
        $spy = new PayloadSpyObserver();
        $this->registerObserver(self::ALL_EVENTS, $spy);
        $customerId = $this->customerIdOf();

        $proposal = $this->management()->create($this->createRequest([
            ProposalCreateRequestInterface::NAME => 'Audited creation',
            ProposalCreateRequestInterface::CUSTOMER_ID => $customerId,
            ProposalCreateRequestInterface::STORE_ID => 1,
        ]));
        $proposalId = (int)$proposal->getEntityId();

        self::assertSame(
            [ProposalCreatedPayload::EVENT_NAME],
            $spy->getEventNames(),
            'Creation announces itself exactly once, and announces nothing else.'
        );

        $payload = $spy->getPayloadsFor(ProposalCreatedPayload::EVENT_NAME)[0];
        self::assertInstanceOf(ProposalCreatedPayload::class, $payload);
        self::assertSame($proposalId, $payload->getProposalId());
        self::assertSame($customerId, $payload->getCustomerId());
        self::assertSame(ProposalInterface::CREATED_BY_TYPE_ADMIN, $payload->getActorType());
        self::assertSame(self::ADMIN_ID, $payload->getActorId());

        $record = $this->singleAuditRecord();
        self::assertSame('admin:' . self::ADMIN_ID, $record['who'], 'The audit line names the resolved actor.');
        self::assertSame(ProposalCreatedPayload::EVENT_NAME, $record['what']['event']);
        self::assertSame($proposalId, $record['what']['proposal_id']);
        self::assertSame($customerId, $record['what']['customer_id']);
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/',
            $record['when'],
            'when must be ISO 8601 UTC.'
        );
        self::assertSame('cli', $record['ip'], 'There is no client behind a CLI action, and the record says so.');
        self::assertSame('success', $record['result']);
    }

    /**
     * The created event is dispatched AFTER the save: the proposal it names is already loadable.
     *
     * The same ordering the state machine owes its events (ADR-007), for the one event this service
     * dispatches itself. An observer told about a proposal it cannot load has been told a lie.
     */
    public function testTheCreatedEventNamesAProposalThatIsAlreadyInTheDatabase(): void
    {
        $spy = new PayloadSpyObserver();
        $this->registerObserver([ProposalCreatedPayload::EVENT_NAME], $spy);

        $proposal = $this->management()->create($this->createRequest([
            ProposalCreateRequestInterface::CUSTOMER_ID => $this->customerIdOf(),
            ProposalCreateRequestInterface::STORE_ID => 1,
        ]));

        $announcedId = $spy->getPayloadsFor(ProposalCreatedPayload::EVENT_NAME)[0]->getProposalId();
        self::assertSame((int)$proposal->getEntityId(), $announcedId);
        self::assertSame(
            ProposalInterface::STATUS_DRAFT,
            $this->rawStatus($announcedId),
            'The row the event named must exist: the event is dispatched after the save.'
        );
    }

    /**
     * addItems() persists the lines and lets the repository do the arithmetic.
     *
     * row_total is not on the item contract at all (ADR-004) — it cannot be sent, only computed. The
     * request object nevertheless carries a hostile row_total in its data bag, the way a deserialized
     * body would, and it is not merely rejected: it is never looked at.
     */
    public function testAddItemsPersistsTheLinesAndRecomputesEveryTotalServerSide(): void
    {
        self::assertFalse(
            method_exists(ProposalItemRequestInterface::class, 'setRowTotal'),
            'ADR-004: row_total is derived, so the item contract must not expose a setter for it.'
        );

        $this->createProduct('SP-INT-A');
        $this->createProduct('SP-INT-B');

        $proposal = $this->management()->create($this->createRequest(
            [
                ProposalCreateRequestInterface::CUSTOMER_ID => $this->customerIdOf(),
                ProposalCreateRequestInterface::STORE_ID => 1,
            ],
            [['label' => 'Freight', 'amount' => 12.0]]
        ));
        $proposalId = (int)$proposal->getEntityId();

        $hostile = $this->itemRequest([
            ProposalItemRequestInterface::SKU => 'SP-INT-A',
            ProposalItemRequestInterface::QTY => 2.5,
            ProposalItemRequestInterface::NEGOTIATED_PRICE => 100.0,
            ProposalItemRequestInterface::SORT_ORDER => 10,
        ]);
        $hostile->setData('row_total', 0.01);

        $this->management()->addItems($proposalId, [
            $hostile,
            $this->itemRequest([
                ProposalItemRequestInterface::SKU => 'SP-INT-B',
                // Zero is a legal negotiated price: a 100% discount is an outcome of a negotiation.
                ProposalItemRequestInterface::NEGOTIATED_PRICE => 0.0,
                ProposalItemRequestInterface::QTY => 3.0,
                ProposalItemRequestInterface::SORT_ORDER => 20,
            ]),
        ]);

        $rows = $this->itemRows($proposalId);
        self::assertCount(2, $rows);

        self::assertSame('SP-INT-A', $rows[0]['sku']);
        self::assertSame('2.5000', $rows[0]['qty']);
        self::assertSame('100.0000', $rows[0]['negotiated_price']);
        self::assertSame(10, (int)$rows[0]['sort_order']);
        self::assertSame(
            '250.0000',
            $rows[0]['row_total'],
            'row_total is qty x negotiated_price, computed by the repository — not the 0.01 the request carried.'
        );

        self::assertSame('SP-INT-B', $rows[1]['sku']);
        self::assertSame('3.0000', $rows[1]['qty']);
        self::assertSame('0.0000', $rows[1]['negotiated_price']);
        self::assertSame('0.0000', $rows[1]['row_total']);

        // 250 + 0 + the 12.0 fee.
        self::assertSame('262.0000', $this->rawColumn($proposalId, 'grand_total'));
    }

    /**
     * The same SKU twice is one line, and the last qty wins.
     *
     * Documented behaviour, and the only sane one: appending a duplicate line would make the grand total
     * double-count a correction a sales rep meant to replace.
     */
    public function testAddingTheSameSkuTwiceUpsertsToASingleLine(): void
    {
        $this->createProduct('SP-INT-UPSERT');

        $proposal = $this->management()->create($this->createRequest([
            ProposalCreateRequestInterface::CUSTOMER_ID => $this->customerIdOf(),
            ProposalCreateRequestInterface::STORE_ID => 1,
        ]));
        $proposalId = (int)$proposal->getEntityId();

        $this->management()->addItems($proposalId, [
            $this->itemRequest([
                ProposalItemRequestInterface::SKU => 'SP-INT-UPSERT',
                ProposalItemRequestInterface::QTY => 1.0,
                ProposalItemRequestInterface::NEGOTIATED_PRICE => 50.0,
            ]),
        ]);
        $firstItemId = (int)$this->itemRows($proposalId)[0]['item_id'];

        // Same SKU again, in a second call: a correction, not a second line.
        $this->management()->addItems($proposalId, [
            $this->itemRequest([
                ProposalItemRequestInterface::SKU => 'SP-INT-UPSERT',
                ProposalItemRequestInterface::QTY => 4.0,
                ProposalItemRequestInterface::NEGOTIATED_PRICE => 50.0,
                ProposalItemRequestInterface::SORT_ORDER => 3,
            ]),
        ]);

        $rows = $this->itemRows($proposalId);
        self::assertCount(1, $rows, 'The same SKU twice must upsert, never append.');
        self::assertSame(
            $firstItemId,
            (int)$rows[0]['item_id'],
            'The upsert updates the existing line; it does not replace it with a new one.'
        );
        self::assertSame('4.0000', $rows[0]['qty'], 'The last qty wins.');
        self::assertSame(3, (int)$rows[0]['sort_order']);
        self::assertSame('200.0000', $rows[0]['row_total']);
        self::assertSame('200.0000', $this->rawColumn($proposalId, 'grand_total'));

        // And within ONE call, too: the duplicate collapses before it is ever persisted.
        $this->management()->addItems($proposalId, [
            $this->itemRequest([
                ProposalItemRequestInterface::SKU => 'SP-INT-UPSERT',
                ProposalItemRequestInterface::QTY => 7.0,
                ProposalItemRequestInterface::NEGOTIATED_PRICE => 10.0,
            ]),
            $this->itemRequest([
                ProposalItemRequestInterface::SKU => 'SP-INT-UPSERT',
                ProposalItemRequestInterface::QTY => 9.0,
                ProposalItemRequestInterface::NEGOTIATED_PRICE => 10.0,
            ]),
        ]);

        $rows = $this->itemRows($proposalId);
        self::assertCount(1, $rows);
        self::assertSame('9.0000', $rows[0]['qty'], 'Within one call as well, the last qty wins.');
        self::assertSame('90.0000', $this->rawColumn($proposalId, 'grand_total'));
    }

    /**
     * removeItem() drops the line and the grand total loses exactly that line.
     */
    public function testRemoveItemDropsTheLineAndRecomputesTheGrandTotal(): void
    {
        $this->createProduct('SP-INT-KEEP');
        $this->createProduct('SP-INT-DROP');

        $proposal = $this->management()->create($this->createRequest(
            [
                ProposalCreateRequestInterface::CUSTOMER_ID => $this->customerIdOf(),
                ProposalCreateRequestInterface::STORE_ID => 1,
            ],
            [['label' => 'Freight', 'amount' => 8.0]]
        ));
        $proposalId = (int)$proposal->getEntityId();

        $this->management()->addItems($proposalId, [
            $this->itemRequest([
                ProposalItemRequestInterface::SKU => 'SP-INT-KEEP',
                ProposalItemRequestInterface::QTY => 1.0,
                ProposalItemRequestInterface::NEGOTIATED_PRICE => 20.0,
                ProposalItemRequestInterface::SORT_ORDER => 0,
            ]),
            $this->itemRequest([
                ProposalItemRequestInterface::SKU => 'SP-INT-DROP',
                ProposalItemRequestInterface::QTY => 2.0,
                ProposalItemRequestInterface::NEGOTIATED_PRICE => 30.0,
                ProposalItemRequestInterface::SORT_ORDER => 1,
            ]),
        ]);
        self::assertSame('88.0000', $this->rawColumn($proposalId, 'grand_total'), 'Precondition: 20 + 60 + 8.');

        $doomedItemId = (int)$this->itemRows($proposalId)[1]['item_id'];
        $this->management()->removeItem($proposalId, $doomedItemId);

        $rows = $this->itemRows($proposalId);
        self::assertCount(1, $rows, 'The removed row must be gone from the table.');
        self::assertSame('SP-INT-KEEP', $rows[0]['sku']);
        self::assertSame('28.0000', $this->rawColumn($proposalId, 'grand_total'), '20 + the 8.0 fee.');
    }

    /**
     * Removing an item the proposal does not have is a 404, not a silent no-op.
     */
    public function testRemoveItemOfAnUnknownItemIdThrowsNoSuchEntity(): void
    {
        $proposal = $this->createProposal(
            [ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT],
            [['sku' => 'SP-INT-X', 'qty' => 1.0, 'price' => 10.0]]
        );
        $proposalId = (int)$proposal->getEntityId();

        $this->expectException(NoSuchEntityException::class);

        try {
            $this->management()->removeItem($proposalId, 999999);
        } finally {
            self::assertCount(1, $this->itemRows($proposalId), 'The proposal keeps the item it does have.');
        }
    }

    /**
     * Items mutate only in draft: every other status is a 409 conflict, and the rows do not move.
     *
     * A conflict, not bad input (ADR-011): the payload here is perfect — a real SKU, a positive qty, a
     * legal price — and the proposal has simply moved on. That is the difference between "your
     * integration is broken" and "you lost a race", and it is why the code is proposal_not_draft rather
     * than a validation error.
     *
     * The refusal is itself audited, with result "blocked": "who tried to add a line after the customer
     * had already been sent the offer?" is exactly the question the trail exists to answer, and a
     * refusal that left no trace would be the one action nobody could look up afterwards.
     *
     * @dataProvider nonDraftStatusProvider
     */
    public function testAddItemsOutsideDraftIsAConflictAndChangesNothing(string $status): void
    {
        $this->createProduct('SP-INT-LATE');

        $proposal = $this->createProposal(
            [ProposalInterface::STATUS => $status],
            [['sku' => 'SP-INT-EXISTING', 'qty' => 2.0, 'price' => 25.0, 'sort' => 0]]
        );
        $proposalId = (int)$proposal->getEntityId();
        $rowsBefore = $this->itemRows($proposalId);
        $totalBefore = $this->rawColumn($proposalId, 'grand_total');

        try {
            $this->management()->addItems($proposalId, [
                $this->itemRequest([
                    ProposalItemRequestInterface::SKU => 'SP-INT-LATE',
                    ProposalItemRequestInterface::QTY => 1.0,
                    ProposalItemRequestInterface::NEGOTIATED_PRICE => 10.0,
                ]),
            ]);
            self::fail(sprintf('Adding an item to a %s proposal must be refused.', $status));
        } catch (ProposalStateConflictException $e) {
            self::assertSame(
                ErrorCode::PROPOSAL_NOT_DRAFT,
                $e->getErrorCode(),
                'The conflict must carry the code clients branch on (409, not 400).'
            );
            self::assertStringContainsString($status, $e->getMessage());
        }

        self::assertSame($rowsBefore, $this->itemRows($proposalId), 'A refused mutation touches no row.');
        self::assertSame($totalBefore, $this->rawColumn($proposalId, 'grand_total'));
        self::assertSame(
            $status,
            $this->rawStatus($proposalId),
            'A refused mutation is not a transition: the status stands.'
        );

        $record = $this->singleAuditRecord();
        self::assertSame('blocked', $record['result'], 'A blocked action is audited as blocked, not as success.');
        self::assertSame('salesproposal_modification_blocked', $record['what']['event']);
        self::assertSame($proposalId, $record['what']['proposal_id']);
        self::assertSame('add items to', $record['what']['operation']);
        self::assertNull($record['what']['quote_id'], 'Nothing has been materialized, so there is no quote to name.');
        self::assertSame('admin:' . self::ADMIN_ID, $record['who'], 'The refusal names who attempted it.');
    }

    /**
     * removeItem() is bound by the same rule, and refuses with the same code.
     *
     * @dataProvider nonDraftStatusProvider
     */
    public function testRemoveItemOutsideDraftIsAConflictAndChangesNothing(string $status): void
    {
        $proposal = $this->createProposal(
            [ProposalInterface::STATUS => $status],
            [['sku' => 'SP-INT-EXISTING', 'qty' => 2.0, 'price' => 25.0, 'sort' => 0]]
        );
        $proposalId = (int)$proposal->getEntityId();
        $rowsBefore = $this->itemRows($proposalId);
        $itemId = (int)$rowsBefore[0]['item_id'];

        try {
            $this->management()->removeItem($proposalId, $itemId);
            self::fail(sprintf('Removing an item from a %s proposal must be refused.', $status));
        } catch (ProposalStateConflictException $e) {
            self::assertSame(ErrorCode::PROPOSAL_NOT_DRAFT, $e->getErrorCode());
        }

        self::assertSame(
            $rowsBefore,
            $this->itemRows($proposalId),
            'The item the caller tried to remove is still there.'
        );
        self::assertSame($status, $this->rawStatus($proposalId));

        $record = $this->singleAuditRecord();
        self::assertSame('blocked', $record['result']);
        self::assertSame('remove items from', $record['what']['operation']);
        self::assertSame($proposalId, $record['what']['proposal_id']);
    }

    /**
     * Every status a proposal can be in that is not draft.
     *
     * @return array<string, array{0: string}>
     */
    public static function nonDraftStatusProvider(): array
    {
        return [
            'open' => [ProposalInterface::STATUS_OPEN],
            'activated' => [ProposalInterface::STATUS_ACTIVATED],
            'ordered' => [ProposalInterface::STATUS_ORDERED],
            'revoked' => [ProposalInterface::STATUS_REVOKED],
            'expired' => [ProposalInterface::STATUS_EXPIRED],
        ];
    }

    /**
     * open() delegates: the status the state machine wrote is in the column, and the audit line is the
     * state machine's, not this service's.
     *
     * The fixture proposal is written straight through the repository, so the only audit line that can
     * appear during this test is the one the transition produced — and it says salesproposal_opened,
     * which only the state machine dispatches. The service writes no status and dispatches no event.
     */
    public function testOpenDelegatesToTheStateMachineAndTheAuditLineProvesIt(): void
    {
        $spy = new PayloadSpyObserver();
        $this->registerObserver(self::ALL_EVENTS, $spy);

        $proposal = $this->createProposal([ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT]);
        $proposalId = (int)$proposal->getEntityId();

        $opened = $this->management()->open($proposalId);

        self::assertSame(ProposalInterface::STATUS_OPEN, $opened->getStatus());
        self::assertSame(ProposalInterface::STATUS_OPEN, $this->rawStatus($proposalId));
        self::assertSame([ProposalOpenedPayload::EVENT_NAME], $spy->getEventNames());

        $record = $this->singleAuditRecord();
        self::assertSame(ProposalOpenedPayload::EVENT_NAME, $record['what']['event']);
        self::assertSame($proposalId, $record['what']['proposal_id']);
        self::assertSame(
            'admin:' . self::ADMIN_ID,
            $record['who'],
            'The actor the service resolved is the actor the state machine recorded.'
        );
    }

    /**
     * revoke() delegates in the same way, from open.
     */
    public function testRevokeDelegatesToTheStateMachineAndTheAuditLineProvesIt(): void
    {
        $spy = new PayloadSpyObserver();
        $this->registerObserver(self::ALL_EVENTS, $spy);

        $proposal = $this->createProposal([ProposalInterface::STATUS => ProposalInterface::STATUS_OPEN]);
        $proposalId = (int)$proposal->getEntityId();

        $this->management()->revoke($proposalId);

        self::assertSame(ProposalInterface::STATUS_REVOKED, $this->rawStatus($proposalId));
        self::assertSame([ProposalRevokedPayload::EVENT_NAME], $spy->getEventNames());

        $record = $this->singleAuditRecord();
        self::assertSame(ProposalRevokedPayload::EVENT_NAME, $record['what']['event']);
        self::assertSame('admin:' . self::ADMIN_ID, $record['who']);
    }

    /**
     * An illegal transition is not swallowed by the service: revoking an ordered proposal is an error,
     * the row does not move, and nothing is announced.
     */
    public function testRevokingAnOrderedProposalThrowsAndLeavesTheRowUnchanged(): void
    {
        $spy = new PayloadSpyObserver();
        $this->registerObserver(self::ALL_EVENTS, $spy);

        $proposal = $this->createProposal([
            ProposalInterface::STATUS => ProposalInterface::STATUS_ORDERED,
            ProposalInterface::MATERIALIZED_QUOTE_ID => 7001,
            ProposalInterface::ORDER_ID => 9001,
        ]);
        $proposalId = (int)$proposal->getEntityId();

        try {
            $this->management()->revoke($proposalId);
            self::fail('ordered -> revoked is outside the matrix and must throw.');
        } catch (InvalidTransitionException $e) {
            self::assertStringContainsString(ProposalInterface::STATUS_ORDERED, $e->getMessage());
            self::assertStringContainsString(ProposalInterface::STATUS_REVOKED, $e->getMessage());
        }

        self::assertSame(ProposalInterface::STATUS_ORDERED, $this->rawStatus($proposalId));
        self::assertSame([], $spy->getEventNames(), 'A refused transition announces nothing.');
        self::assertSame([], $this->auditLinesAppendedByThisTest());
    }

    /**
     * Opening an already-open proposal is an error too, not an idempotent no-op (ADR-008).
     */
    public function testOpeningAnOpenProposalThrowsRatherThanPretending(): void
    {
        $proposal = $this->createProposal([ProposalInterface::STATUS => ProposalInterface::STATUS_OPEN]);
        $proposalId = (int)$proposal->getEntityId();

        $this->expectException(InvalidTransitionException::class);

        try {
            $this->management()->open($proposalId);
        } finally {
            self::assertSame(ProposalInterface::STATUS_OPEN, $this->rawStatus($proposalId));
        }
    }

    /**
     * open() on a proposal that does not exist is a 404 from the repository, before anything else.
     */
    public function testOpenOfAnUnknownProposalThrowsNoSuchEntity(): void
    {
        $this->expectException(NoSuchEntityException::class);

        $this->management()->open(999999);
    }

    /**
     * enable() end to end (bolt 009): the owning customer accepts an open proposal and the whole
     * bolt-007/008 machine runs behind the one service call — terms stamped, cart materialized and
     * active, status moved by the state machine.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testEnableActivatesAnOwnedOpenProposal(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        $proposal = $this->createProposal(
            [
                ProposalInterface::STATUS => ProposalInterface::STATUS_OPEN,
                ProposalInterface::CUSTOMER_ID => $customerId,
            ],
            [['sku' => 'sp-widget', 'qty' => 1.0, 'price' => 50.0]]
        );
        $proposalId = (int)$proposal->getEntityId();

        $enabled = $this->management()->enable($proposalId, true);

        self::assertSame(ProposalInterface::STATUS_ACTIVATED, $enabled->getStatus());
        self::assertSame(ProposalInterface::STATUS_ACTIVATED, $this->rawStatus($proposalId));
        self::assertNotNull(
            $this->rawColumn($proposalId, 'terms_accepted_at'),
            'Enabling constitutes acceptance, stamped before materialization (FR-6).'
        );

        $quoteId = (int)$this->rawColumn($proposalId, 'materialized_quote_id');
        self::assertGreaterThan(0, $quoteId);
        self::assertTrue(
            (bool)$this->objectManager->get(CartRepositoryInterface::class)->get($quoteId)->getIsActive(),
            'The materialized quote is the customer\'s active cart.'
        );
    }

    /**
     * The terms gate at the service layer: a false flag refuses with the stable code and writes
     * NOTHING — no timestamp, no status move, no cart, no audit line.
     */
    public function testEnableWithoutAcceptedTermsWritesNothing(): void
    {
        $this->actingAsCustomer(self::CUSTOMER_ID);
        $proposal = $this->createProposal([ProposalInterface::STATUS => ProposalInterface::STATUS_OPEN]);
        $proposalId = (int)$proposal->getEntityId();

        try {
            $this->management()->enable($proposalId, false);
            self::fail('Unaccepted terms must refuse the activation.');
        } catch (ProposalValidationException $e) {
            self::assertSame(ErrorCode::TERMS_NOT_ACCEPTED, $e->getErrorCode());
        }

        self::assertSame(ProposalInterface::STATUS_OPEN, $this->rawStatus($proposalId));
        self::assertNull($this->rawColumn($proposalId, 'terms_accepted_at'));
        self::assertNull($this->rawColumn($proposalId, 'materialized_quote_id'));
        self::assertSame([], $this->auditLinesAppendedByThisTest());
    }

    /**
     * The write plane keeps the existence oracle closed: another customer's enable is denied with the
     * byte-identical message a nonexistent proposal produces, and zero trace is left.
     */
    public function testEnableOfAForeignProposalIsIndistinguishableFromAMiss(): void
    {
        $this->actingAsCustomer(self::CUSTOMER_ID);
        $proposal = $this->createProposal([
            ProposalInterface::STATUS => ProposalInterface::STATUS_OPEN,
            ProposalInterface::CUSTOMER_ID => self::CUSTOMER_ID + 1,
        ]);
        $proposalId = (int)$proposal->getEntityId();

        try {
            $this->management()->enable($proposalId, true);
            self::fail('A foreign proposal must be denied.');
        } catch (NoSuchEntityException $e) {
            self::assertSame(
                (string)__('No sales proposal with ID "%1" exists.', $proposalId),
                $e->getMessage(),
                'The denial must be byte-identical to a genuine miss.'
            );
        }

        self::assertSame(ProposalInterface::STATUS_OPEN, $this->rawStatus($proposalId));
        self::assertNull($this->rawColumn($proposalId, 'terms_accepted_at'));
    }

    /**
     * Enabling is the customer's act — it constitutes THEIR acceptance — so the sales plane is refused
     * it, exactly as the customer plane is refused composition. The default acting identity of this
     * harness is an admin, which is precisely the caller that must bounce.
     */
    public function testEnableRefusesTheSalesPlane(): void
    {
        $proposal = $this->createProposal([ProposalInterface::STATUS => ProposalInterface::STATUS_OPEN]);
        $proposalId = (int)$proposal->getEntityId();

        try {
            $this->management()->enable($proposalId, true);
            self::fail('An admin must not accept terms on a customer\'s behalf.');
        } catch (AuthorizationException $e) {
            self::assertStringContainsString('enable a sales proposal', $e->getMessage());
        }

        self::assertSame(ProposalInterface::STATUS_OPEN, $this->rawStatus($proposalId));
        self::assertNull($this->rawColumn($proposalId, 'terms_accepted_at'));
    }
}
