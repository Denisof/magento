<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Plugin;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Backend\Model\Session\Quote as BackendQuoteSession;
use Magento\Framework\ObjectManager\ConfigInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\AdminOrder\Create;
use Vendor\SalesProposal\Model\Actor\BlockedAttemptActor;
use Vendor\SalesProposal\Model\CartLockGuard;
use Vendor\SalesProposal\Plugin\AdminOrder\GuardCustomerCart;
use Vendor\SalesProposal\Test\Integration\Support\QuoteTotalsIntegrationTestCase;
use Vendor\SalesProposal\Test\Integration\Support\StaticUserContext;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;

/**
 * The admin plane end-to-end (story 006): AdminOrder\Create cannot mutate a customer's locked active
 * quote, while ordering FOR that customer stays fully possible — the working order quote is fresh by
 * construction, and pulling the locked cart's items into it degrades to a copy.
 *
 * The three sidebar verbs are exercised through the real interceptor with the real guard behind it:
 * remove-from-cart, empty-cart and move-into-cart are refused with the locked cart proven unchanged
 * and the block audited under the ADMIN actor through the same pipeline as every customer block; the
 * same verbs on an unlocked cart behave exactly as stock Magento.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class AdminOrderCreateSeamTest extends QuoteTotalsIntegrationTestCase
{
    /**
     * The customer created by the core fixture Magento/Customer/_files/customer.php.
     */
    private const FIXTURE_CUSTOMER_ID = 1;

    /**
     * The admin user id the static context stamps on the block.
     */
    private const ADMIN_ID = 7;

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
        $this->objectManager->removeSharedInstance(CartLockGuard::class);
        $this->objectManager->removeSharedInstance(CartLockGuardInterface::class);
        $this->objectManager->removeSharedInstance(GuardCustomerCart::class);

        parent::tearDown();
    }

    /**
     * Removing an item from a locked customer cart through the sidebar is refused, the cart keeps its
     * line, and the block is audited with the ADMIN actor through the unchanged FR-15 pipeline.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testRemovingFromALockedCustomerCartIsRefusedAndAuditedAsTheAdmin(): void
    {
        $locked = $this->lockedCustomerCart();
        $itemId = (int)$locked->getAllVisibleItems()[0]->getId();
        $create = $this->adminOrderCreateActingAsAdmin();

        try {
            $create->removeItem($itemId, 'cart');
            self::fail('Removing an item from a locked customer cart must be refused.');
        } catch (ProposalLockedException) {
            $this->addToAssertionCount(1);
        }

        $this->assertLockedCartUntouched((int)$locked->getId());

        $blocked = $this->blockedAuditRecords();
        self::assertCount(1, $blocked, 'One refused admin verb, one audit line.');
        self::assertSame(CartLockOperation::ADMIN_CART_REMOVE, $blocked[0]['what']['operation']);
        self::assertSame(
            'admin:' . self::ADMIN_ID,
            $blocked[0]['who'],
            'The admin user is the actor of the block — same pipeline, no separate admin logging path.'
        );
        self::assertSame('blocked', $blocked[0]['result']);
    }

    /**
     * The Clear Shopping Cart action on a locked customer cart is refused before anything is wiped.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testEmptyingALockedCustomerCartIsRefused(): void
    {
        $locked = $this->lockedCustomerCart();
        $create = $this->adminOrderCreateActingAsAdmin();

        try {
            $create->applySidebarData(['empty_customer_cart' => 1]);
            self::fail('Emptying a locked customer cart must be refused.');
        } catch (ProposalLockedException) {
            $this->addToAssertionCount(1);
        }

        $this->assertLockedCartUntouched((int)$locked->getId());
    }

    /**
     * Moving an item INTO a locked customer cart is refused before the cart gains a line.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testMovingAnItemIntoALockedCustomerCartIsRefused(): void
    {
        $locked = $this->lockedCustomerCart();
        $item = $locked->getAllVisibleItems()[0];
        $create = $this->adminOrderCreateActingAsAdmin();

        try {
            $create->moveQuoteItem($item, 'cart', 1);
            self::fail('Moving an item into a locked customer cart must be refused.');
        } catch (ProposalLockedException) {
            $this->addToAssertionCount(1);
        }

        $this->assertLockedCartUntouched((int)$locked->getId());
    }

    /**
     * The over-block tripwire: with an UNLOCKED customer cart the same verbs behave exactly as stock
     * Magento — the sidebar removal really removes, proving the plugin adds nothing but the lock.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testAnUnlockedCustomerCartBehavesExactlyAsStock(): void
    {
        $cart = $this->customerCart([['qty' => 2.0, 'price' => 80.0]]);
        $itemId = (int)$cart->getAllVisibleItems()[0]->getId();
        $create = $this->adminOrderCreate();

        $create->removeItem($itemId, 'cart');
        $create->recollectCart();

        $reloaded = $this->freshQuote((int)$cart->getId());
        self::assertCount(
            0,
            $reloaded->getAllVisibleItems(),
            'On an unlocked cart the sidebar removal must actually remove — no over-block.'
        );
    }

    /**
     * Ordering FOR the customer stays possible: pulling the locked cart's line into the admin order is
     * a read of the cart, not a write — the working quote gains the line and the locked cart keeps it.
     * (At order submit, core removes transferred items inside its own catch-and-log; the guarded
     * removal is refused there and the pull degrades to a copy — the locked cart survives that too.)
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testPullingLockedCartItemsIntoTheOrderIsNotBlocked(): void
    {
        $locked = $this->lockedCustomerCart();
        $itemId = (int)$locked->getAllVisibleItems()[0]->getId();
        $create = $this->adminOrderCreate();

        $create->applySidebarData(['add_cart_item' => [$itemId => 2]]);

        self::assertCount(
            1,
            $create->getQuote()->getAllVisibleItems(),
            'The fresh working quote gains the pulled line — admin ordering is never blocked.'
        );
        $this->assertLockedCartUntouched((int)$locked->getId());
    }

    /**
     * A persisted cart owned by the fixture customer, locked by an activated proposal: qty 2 at 80.00.
     */
    private function lockedCustomerCart(): Quote
    {
        $quote = $this->customerCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal($quote, [['qty' => 2.0, 'price' => 80.0]]);

        return $quote;
    }

    /**
     * A persisted active cart assigned to the fixture customer, so getCustomerCart() finds it.
     *
     * Assignment goes through assignCustomer() with the real customer entity: the quote re-derives
     * customer_id from its customer data object on save, so a bare setCustomerId() silently persists
     * NULL and getCustomerCart() would never find the cart.
     *
     * @param array<int, array{sku?: string, qty: float, price: float}> $items
     */
    private function customerCart(array $items): Quote
    {
        $quote = $this->createCart($items);
        $customer = $this->objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class)
            ->getById(self::FIXTURE_CUSTOMER_ID);
        $quote->assignCustomer($customer);
        $quote->setCustomerIsGuest(false);
        $this->cartRepository->save($quote);

        return $quote;
    }

    /**
     * The real order-create model over a backend session pointed at the fixture customer and store.
     */
    private function adminOrderCreate(): Create
    {
        $session = $this->objectManager->get(BackendQuoteSession::class);
        $session->setCustomerId(self::FIXTURE_CUSTOMER_ID);
        $session->setStoreId(1);

        return $this->objectManager->create(Create::class);
    }

    /**
     * The same model, with the blocked-attempt actor reading an ADMIN identity the way the adminhtml
     * composite user context would from the logged-in admin session. The guard, the actor and the
     * plugin are re-resolved so the whole chain reads the substituted context.
     */
    private function adminOrderCreateActingAsAdmin(): Create
    {
        $context = new StaticUserContext(self::ADMIN_ID, UserContextInterface::USER_TYPE_ADMIN);
        $preference = $this->objectManager->get(ConfigInterface::class)
            ->getPreference(UserContextInterface::class);

        $this->objectManager->addSharedInstance($context, $preference);
        $this->objectManager->addSharedInstance($context, UserContextInterface::class);
        $this->registeredContexts[] = $preference;
        $this->registeredContexts[] = UserContextInterface::class;

        $this->objectManager->removeSharedInstance(BlockedAttemptActor::class);
        $this->objectManager->removeSharedInstance(CartLockGuard::class);
        $this->objectManager->removeSharedInstance(CartLockGuardInterface::class);
        $this->objectManager->removeSharedInstance(GuardCustomerCart::class);

        return $this->adminOrderCreate();
    }

    /**
     * The locked cart as the database knows it right now: one line, negotiated qty 2 at 80.00.
     */
    private function assertLockedCartUntouched(int $quoteId): void
    {
        $quote = $this->freshQuote($quoteId);

        $items = $quote->getAllVisibleItems();
        self::assertCount(1, $items, 'The locked cart must keep exactly its negotiated line.');
        self::assertEqualsWithDelta(2.0, (float)$items[0]->getQty(), 0.001, 'The negotiated qty is unchanged.');
        self::assertEqualsWithDelta(
            80.0,
            (float)$items[0]->getCustomPrice(),
            0.001,
            'The negotiated custom_price is unchanged.'
        );
    }

    /**
     * Load a quote through a FRESH repository instance, past every in-request cache.
     */
    private function freshQuote(int $quoteId): Quote
    {
        /** @var Quote $quote */
        $quote = $this->objectManager->create(\Magento\Quote\Api\CartRepositoryInterface::class)->get($quoteId);

        return $quote;
    }

    /**
     * The audit records this test appended whose result is "blocked", decoded.
     *
     * @return array<int, array<string, mixed>>
     */
    private function blockedAuditRecords(): array
    {
        $records = [];
        foreach ($this->auditLinesAppendedByThisTest() as $line) {
            $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if (($record['result'] ?? null) === 'blocked') {
                $records[] = $record;
            }
        }

        return $records;
    }
}
