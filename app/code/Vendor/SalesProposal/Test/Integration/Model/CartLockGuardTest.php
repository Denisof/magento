<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Model;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\ObjectManager\ConfigInterface;
use Vendor\SalesProposal\Model\Actor\BlockedAttemptActor;
use Vendor\SalesProposal\Model\CartLockGuard;
use Vendor\SalesProposal\Model\Event\ProposalModificationBlockedPayload;
use Vendor\SalesProposal\Test\Integration\Support\PayloadSpyObserver;
use Vendor\SalesProposal\Test\Integration\Support\QuoteTotalsIntegrationTestCase;
use Vendor\SalesProposal\Test\Integration\Support\StaticUserContext;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The decision service against real proposals, a real quote, the real repository and the real audit
 * stack — the ddd-02 verification items a mock cannot prove.
 *
 * Only `enabled` or `accepted` locks; the materialization window is open until it does; a zero id and an
 * unlinked quote cost the queries ADR-005 promises and no more (8); a block is one event and one audit
 * line (10), recorded even for a guest (11), and it still throws when the audit cannot be written (12).
 *
 * These tests exercise the guard directly; the end-to-end seam behavior (blocked service contracts,
 * the custom_price wipe) lives in Test\Integration\Plugin\CartLockSeamsTest and needs the di.xml
 * plugin wiring merged first.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class CartLockGuardTest extends QuoteTotalsIntegrationTestCase
{
    /**
     * FR-15's compliance artifact: exactly these five fields, no more, no fewer.
     */
    private const REQUIRED_FIELDS = ['who', 'what', 'when', 'ip', 'result'];

    /**
     * A quote id no fixture and no collector has touched, so its lookup is genuinely cold.
     */
    private const UNLINKED_QUOTE_ID = 987654;

    /**
     * The user-context shared instances registered during a test, to drop afterwards.
     *
     * @var string[]|null
     */
    private ?array $registeredContexts = null;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->registeredContexts = [];
    }

    /**
     * @inheritDoc
     */
    protected function tearDown(): void
    {
        foreach ($this->registeredContexts ?? [] as $type) {
            $this->objectManager->removeSharedInstance($type);
        }
        $this->objectManager->removeSharedInstance(BlockedAttemptActor::class);

        parent::tearDown();
    }

    /**
     * An enabled proposal locks its quote: the guard refuses the mutation with ProposalLockedException.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testAnEnabledProposalLocksItsQuote(): void
    {
        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal($quote, [['qty' => 2.0, 'price' => 80.0]]);

        $this->expectException(ProposalLockedException::class);

        $this->guardActingAs(42, UserContextInterface::USER_TYPE_CUSTOMER)
            ->assertMutable((int)$quote->getId(), CartLockOperation::CART_ITEM_SAVE);
    }

    /**
     * The revision-2 half of the lock set (ADR-015 as amended): an `accepted` proposal's kept,
     * DEACTIVATED cart still holds the negotiated custom prices and will be the active cart again on
     * re-enable — the guard must refuse mutations on it exactly as on an enabled one, or a single qty
     * change through core's Quote\Item\Updater wipes custom_price out of a binding offer.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testAnAcceptedProposalsKeptInactiveCartIsStillLocked(): void
    {
        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $proposal = $this->linkProposal($quote, [['qty' => 2.0, 'price' => 80.0]]);
        $this->forceStatus((int)$proposal->getEntityId(), ProposalInterface::STATUS_ACCEPTED);
        $quote->setIsActive(false);
        $this->objectManager->get(\Magento\Quote\Api\CartRepositoryInterface::class)->save($quote);

        $this->expectException(ProposalLockedException::class);

        $this->guardActingAs(42, UserContextInterface::USER_TYPE_CUSTOMER)
            ->assertMutable((int)$quote->getId(), CartLockOperation::CART_ITEM_SAVE);
    }

    /**
     * An `ordered` proposal does NOT lock: the transaction is placed, and the lock releases with it. The
     * guard's answer derives from proposal STATE, not from mere linkage.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testAnOrderedProposalStillLocksItsQuote(): void
    {
        // INVERTED by bolt 024 (defect B-1): the original claim — "ordered does not lock, the lock
        // releases with the transaction" — held only while the quote stayed consumed. Core's
        // restoreQuote() reactivates it after a failed payment, and in that retry window the
        // negotiated composition must refuse mutation exactly like an enabled cart.
        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $proposal = $this->linkProposal($quote, [['qty' => 2.0, 'price' => 80.0]]);
        $this->forceStatus((int)$proposal->getEntityId(), ProposalInterface::STATUS_ORDERED);

        $this->expectException(ProposalLockedException::class);

        $this->guardActingAs(42, UserContextInterface::USER_TYPE_CUSTOMER)
            ->assertMutable((int)$quote->getId(), CartLockOperation::CART_ITEM_SAVE);
    }

    /**
     * The materialization window: while the offer is still being turned into a cart — the proposal not
     * yet `enabled`, even with the quote already linked — the guard must NOT fire. It fires only after
     * enablement, never during the build.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testTheGuardDoesNotFireDuringTheMaterializationWindow(): void
    {
        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $proposal = $this->linkProposal($quote, [['qty' => 2.0, 'price' => 80.0]]);
        $proposalId = (int)$proposal->getEntityId();

        // Still being built — the offer not yet `enabled`, though the quote is already linked: mutable.
        $this->forceStatus($proposalId, ProposalInterface::STATUS_OPEN);
        $this->guardActingAs(42, UserContextInterface::USER_TYPE_CUSTOMER)
            ->assertMutable((int)$quote->getId(), CartLockOperation::CART_ITEM_SAVE);
        $this->addToAssertionCount(1);

        // Now enabled: locked. Same quote — only the status changed.
        $this->forceStatus($proposalId, ProposalInterface::STATUS_ENABLED);

        $this->expectException(ProposalLockedException::class);
        $this->guardActingAs(42, UserContextInterface::USER_TYPE_CUSTOMER)
            ->assertMutable((int)$quote->getId(), CartLockOperation::CART_ITEM_SAVE);
    }

    /**
     * A zero id — an unsaved cart — issues no lock query at all.
     */
    public function testAZeroIdIssuesNoLockQuery(): void
    {
        $guard = $this->guardActingAs(42, UserContextInterface::USER_TYPE_CUSTOMER);

        $queries = $this->captureQueries(
            static fn () => $guard->assertMutable(0, CartLockOperation::CART_ITEM_SAVE)
        );

        self::assertSame([], $this->lockQueries($queries), 'A zero id must not touch sales_proposal.');
    }

    /**
     * An unlinked quote costs exactly one cached negative answer: the first call queries, a second call
     * in the same request queries nothing (ADR-005 identity map, negatives included).
     */
    public function testAnUnlinkedQuoteIsQueriedOnceThenCached(): void
    {
        $guard = $this->guardActingAs(42, UserContextInterface::USER_TYPE_CUSTOMER);

        $first = $this->captureQueries(
            static fn () => $guard->assertMutable(self::UNLINKED_QUOTE_ID, CartLockOperation::CART_ITEM_SAVE)
        );
        $second = $this->captureQueries(
            static fn () => $guard->assertMutable(self::UNLINKED_QUOTE_ID, CartLockOperation::COUPON_SET)
        );

        self::assertCount(1, $this->lockQueries($first), 'The first lookup reads the table once.');
        self::assertSame([], $this->lockQueries($second), 'The second lookup is served from the map.');
    }

    /**
     * A block dispatches salesproposal_modification_blocked exactly once and writes exactly one audit
     * line carrying the five FR-15 fields, with the operation from the enum and result "blocked".
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testABlockIsOneEventAndOneAuditLine(): void
    {
        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $proposal = $this->linkProposal($quote, [['qty' => 2.0, 'price' => 80.0]]);

        $spy = new PayloadSpyObserver();
        $this->registerObserver([ProposalModificationBlockedPayload::EVENT_NAME], $spy);

        $this->assertBlocks(
            $this->guardActingAs(42, UserContextInterface::USER_TYPE_CUSTOMER),
            (int)$quote->getId(),
            CartLockOperation::COUPON_REMOVE
        );

        self::assertSame(1, $spy->countFor(ProposalModificationBlockedPayload::EVENT_NAME), 'Exactly one event.');

        $lines = $this->auditLinesAppendedByThisTest();
        self::assertCount(1, $lines, 'One block, one audit line.');

        $record = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(self::REQUIRED_FIELDS, array_keys($record));
        self::assertSame('customer:42', $record['who']);
        self::assertSame(ProposalModificationBlockedPayload::EVENT_NAME, $record['what']['event']);
        self::assertSame((int)$proposal->getEntityId(), $record['what']['proposal_id']);
        self::assertSame((int)$quote->getId(), $record['what']['quote_id']);
        self::assertSame(CartLockOperation::COUPON_REMOVE, $record['what']['operation']);
        self::assertSame('blocked', $record['result']);
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/',
            $record['when']
        );
    }

    /**
     * A guest block is RECORDED, never refused: no resolvable identity still yields the event and an
     * audit line whose "who" is "unknown" — a degraded record, not a dropped one, and not a fabricated id.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testAGuestBlockIsRecordedAsUnknown(): void
    {
        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal($quote, [['qty' => 2.0, 'price' => 80.0]]);

        $this->assertBlocks(
            $this->guardActingAs(null, UserContextInterface::USER_TYPE_GUEST),
            (int)$quote->getId(),
            CartLockOperation::STOREFRONT_REMOVE
        );

        $lines = $this->auditLinesAppendedByThisTest();
        self::assertCount(1, $lines);

        $record = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('unknown', $record['who'], 'A guest block is recorded as unknown, not dropped.');
        self::assertSame('blocked', $record['result']);
    }

    /**
     * Fail-soft on the log, fail-loud on the lock (ADR-007): with the audit file unwritable the block
     * still throws, and the failure is reported to the operational channel rather than swallowed silently.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testAnUnwritableAuditFileDoesNotStopTheLock(): void
    {
        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal($quote, [['qty' => 2.0, 'price' => 80.0]]);
        $this->makeAuditLogUnwritable();

        $this->assertBlocks(
            $this->guardActingAs(42, UserContextInterface::USER_TYPE_CUSTOMER),
            (int)$quote->getId(),
            CartLockOperation::CART_ITEM_SAVE
        );

        self::assertSame([], $this->auditLinesAppendedByThisTest(), 'Precondition: the line was unwritable.');
        self::assertStringContainsString(
            'Sales proposal audit line could not be written.',
            $this->exceptionLogAppendedByThisTest(),
            'A swallowed audit failure is still reported operationally.'
        );
    }

    /**
     * Assert the guard refuses the operation on the given quote, without letting the exception abort the
     * post-block assertions the caller still wants to make.
     */
    private function assertBlocks(CartLockGuard $guard, int $quoteId, string $operation): void
    {
        try {
            $guard->assertMutable($quoteId, $operation);
            self::fail('The guard was expected to refuse ' . $operation . ' on a locked cart.');
        } catch (ProposalLockedException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * Build a guard whose BlockedAttemptActor reads the given identity, the way DI would from a token.
     */
    private function guardActingAs(?int $userId, ?int $userType): CartLockGuard
    {
        $context = new StaticUserContext($userId, $userType);
        $preference = $this->objectManager->get(ConfigInterface::class)
            ->getPreference(UserContextInterface::class);

        $this->objectManager->addSharedInstance($context, $preference);
        $this->objectManager->addSharedInstance($context, UserContextInterface::class);
        $this->registeredContexts[] = $preference;
        $this->registeredContexts[] = UserContextInterface::class;

        $this->objectManager->removeSharedInstance(BlockedAttemptActor::class);

        return $this->objectManager->create(CartLockGuard::class);
    }

    /**
     * Force a proposal's stored status behind the domain's back — to manufacture the `open` (still
     * materializing) and `ordered` (transaction placed) states directly, without depending on a state
     * machine this bolt does not own — then drop the shared repository so the guard reads the new status
     * rather than the one cached when the row was linked (ADR-005 identity map).
     */
    private function forceStatus(int $proposalId, string $status): void
    {
        $this->forceColumn($proposalId, 'status', $status);
        // The direct DB write goes behind the repository's identity map (ADR-005), and the
        // ObjectManager caches shared instances under the preference-resolved CONCRETE class —
        // removing the interface key would evict nothing, and the guard already holds the shared
        // instance anyway. Reset the map on the instance itself, exactly as a new request would.
        $repository = $this->objectManager->get(ProposalRepositoryInterface::class);
        if ($repository instanceof \Magento\Framework\ObjectManager\ResetAfterRequestInterface) {
            $repository->_resetState();
        }
    }

    /**
     * The captured SQL statements that read the proposal table.
     *
     * @param string[] $queries
     * @return string[]
     */
    private function lockQueries(array $queries): array
    {
        return array_values(array_filter(
            $queries,
            static fn (string $sql): bool => stripos($sql, 'sales_proposal') !== false
        ));
    }

    /**
     * Make the audit file impossible to write, the way a full log partition would; skip where the test
     * user is unconstrained by permissions (root).
     */
    private function makeAuditLogUnwritable(): void
    {
        if (!file_exists(self::AUDIT_LOG_PATH)) {
            touch(self::AUDIT_LOG_PATH);
        }

        $this->closeAuditLogStream();
        chmod(self::AUDIT_LOG_PATH, 0444);
        clearstatcache(true, self::AUDIT_LOG_PATH);

        if (is_writable(self::AUDIT_LOG_PATH)) {
            self::markTestSkipped(
                'The audit log is still writable after chmod 0444 — the test process runs as root; '
                . 'fail-soft is covered by the guard unit test in that environment.'
            );
        }
    }
}
