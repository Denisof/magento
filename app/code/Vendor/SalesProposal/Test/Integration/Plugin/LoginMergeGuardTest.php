<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Plugin;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote;
use Vendor\SalesProposal\Test\Integration\Support\QuoteTotalsIntegrationTestCase;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;

/**
 * The login seam end-to-end (story 005): a guest cart NEVER merges into a locked quote, the login
 * itself never fails, and the merge plugin backstops every programmatic caller.
 *
 * Both fixture carts carry the same SKU on purpose: core's merge sums quantities for matching items,
 * so "did the merge happen" is a single number — the locked line's qty. 2 means the offer survived;
 * 5 would mean the guest cart leaked in.
 *
 * The area is frontend because that is where core dispatches load_customer_quote_before (the
 * customer_login observer chain) and where etc/frontend/events.xml registers the skip observer.
 *
 * @magentoAppArea frontend
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class LoginMergeGuardTest extends QuoteTotalsIntegrationTestCase
{
    /**
     * The customer created by the core fixture Magento/Customer/_files/customer.php.
     */
    private const FIXTURE_CUSTOMER_ID = 1;

    /**
     * The real login flow: customer_login -> loadCustomerQuote() -> the skip observer. The locked
     * quote survives byte for byte, the session lands on it, the login does not error, and the
     * skipped merge is audited as one cart_merge block with the just-logged-in customer as actor.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testLoginNeverMergesAGuestCartIntoALockedQuote(): void
    {
        $locked = $this->lockedCustomerCart();
        $guest = $this->createCart([['qty' => 3.0, 'price' => 100.0]]);

        $checkoutSession = $this->objectManager->get(CheckoutSession::class);
        $checkoutSession->setQuoteId((int)$guest->getId());

        $this->objectManager->get(CustomerSession::class)->loginById(self::FIXTURE_CUSTOMER_ID);

        self::assertSame(
            (int)$locked->getId(),
            (int)$checkoutSession->getQuoteId(),
            'After login the session must sit on the locked quote, not the guest cart.'
        );
        $this->assertLockedQuoteUntouched((int)$locked->getId());

        $blocked = $this->blockedAuditRecords();
        self::assertCount(1, $blocked, 'The skipped merge is exactly one audited block.');
        self::assertSame(CartLockOperation::CART_MERGE, $blocked[0]['what']['operation']);
        self::assertSame((int)$locked->getId(), $blocked[0]['what']['quote_id']);
        self::assertSame(
            'customer:' . self::FIXTURE_CUSTOMER_ID,
            $blocked[0]['who'],
            'The just-established customer identity is the actor of the blocked merge.'
        );
    }

    /**
     * The guest cart's disposition, pinned: detached — never merged, and never destroyed by US. Core
     * deletes it only on the path where the session had already loaded it; invoked as the login flow
     * invokes it (quote id in storage, quote object not yet loaded), the guest cart is left behind
     * intact for core's ordinary abandoned-quote lifecycle.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testTheGuestCartIsDetachedIntactNotMergedAndNotDestroyedByUs(): void
    {
        $locked = $this->lockedCustomerCart();
        $guest = $this->createCart([['qty' => 3.0, 'price' => 100.0]]);

        $checkoutSession = $this->objectManager->get(CheckoutSession::class);
        $checkoutSession->setQuoteId((int)$guest->getId());
        $this->objectManager->get(CustomerSession::class)->setCustomerId(self::FIXTURE_CUSTOMER_ID);

        $checkoutSession->loadCustomerQuote();

        $this->assertLockedQuoteUntouched((int)$locked->getId());

        $reloadedGuest = $this->freshQuote((int)$guest->getId());
        self::assertNotNull($reloadedGuest, 'The detached guest cart still exists — we destroy nothing.');
        $items = $reloadedGuest->getAllVisibleItems();
        self::assertCount(1, $items, 'The detached guest cart keeps its own line.');
        self::assertEqualsWithDelta(3.0, (float)$items[0]->getQty(), 0.001);
        self::assertNotSame(
            (int)$guest->getId(),
            (int)$checkoutSession->getQuoteId(),
            'The guest cart is no longer the session quote.'
        );
    }

    /**
     * The observer is invisible to the whole ordinary shop: with an UNLOCKED saved quote, core's stock
     * merge proceeds and the guest quantity folds into the customer's line exactly as core does it.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testAnUnlockedSavedQuoteStillMergesExactlyAsStockMagento(): void
    {
        $saved = $this->customerCart([['qty' => 1.0, 'price' => 100.0]]);
        $guest = $this->createCart([['qty' => 3.0, 'price' => 100.0]]);

        $checkoutSession = $this->objectManager->get(CheckoutSession::class);
        $checkoutSession->setQuoteId((int)$guest->getId());

        $this->objectManager->get(CustomerSession::class)->loginById(self::FIXTURE_CUSTOMER_ID);

        $merged = $this->freshQuote((int)$saved->getId());
        self::assertNotNull($merged, 'The customer quote survives the merge as its target.');
        $items = $merged->getAllVisibleItems();
        self::assertCount(1, $items, 'Same SKU: core merges by summing quantities into one line.');
        self::assertEqualsWithDelta(
            4.0,
            (float)$items[0]->getQty(),
            0.001,
            'Guest qty 3 folds into saved qty 1 — the stock merge must be untouched for unlocked carts.'
        );
    }

    /**
     * An empty guest cart at login with a locked saved quote: nothing to protect against, and nothing
     * errors — the login lands on the intact locked quote (the story's empty-cart edge case).
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testAnEmptyGuestCartOnALockedQuoteLoginSucceeds(): void
    {
        $locked = $this->lockedCustomerCart();
        $emptyGuest = $this->createCart([]);

        $checkoutSession = $this->objectManager->get(CheckoutSession::class);
        $checkoutSession->setQuoteId((int)$emptyGuest->getId());

        $this->objectManager->get(CustomerSession::class)->loginById(self::FIXTURE_CUSTOMER_ID);

        self::assertSame((int)$locked->getId(), (int)$checkoutSession->getQuoteId());
        $this->assertLockedQuoteUntouched((int)$locked->getId());
    }

    /**
     * The backstop: a programmatic merge() with a locked TARGET is refused loudly, whoever calls, and
     * the locked quote is unchanged afterwards.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testAProgrammaticMergeIntoALockedQuoteThrows(): void
    {
        $locked = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal($locked, [['qty' => 2.0, 'price' => 80.0]]);
        $ordinary = $this->createCart([['qty' => 3.0, 'price' => 100.0]]);

        try {
            $locked->merge($ordinary);
            self::fail('Merging into a locked quote must be refused.');
        } catch (ProposalLockedException) {
            $this->addToAssertionCount(1);
        }

        $this->assertLockedQuoteUntouched((int)$locked->getId());
    }

    /**
     * A locked SOURCE does not block: core's merge only reads the source, so merging a locked quote
     * into an unlocked target proceeds — and the locked source is proven unchanged afterwards rather
     * than assumed (the story's locked-source edge case).
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testALockedSourceMergesIntoAnUnlockedTargetAndSurvivesUnchanged(): void
    {
        $locked = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal($locked, [['qty' => 2.0, 'price' => 80.0]]);
        $targetId = (int)$this->createCart([['qty' => 1.0, 'price' => 100.0]])->getId();

        // The target is repository-loaded, as every production merge target is: the repository's save
        // path persists item changes through the loaded items, not through a hand-built collection.
        $target = $this->freshQuote($targetId);
        $target->merge($locked);
        $this->cartRepository->save($target);

        $items = $this->freshQuote((int)$target->getId())?->getAllVisibleItems() ?? [];
        self::assertCount(1, $items, 'Same SKU: the merge folds into the target\'s one line.');
        self::assertEqualsWithDelta(3.0, (float)$items[0]->getQty(), 0.001, 'Target got the merged qty.');

        $this->assertLockedQuoteUntouched((int)$locked->getId());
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
     * A persisted cart assigned to the fixture customer, so getForCustomer() finds it at login.
     *
     * Assignment goes through assignCustomer() with the real customer entity: the quote re-derives
     * customer_id from its customer data object on save, so a bare setCustomerId() silently persists
     * NULL and the login flow would never find the cart.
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
     * The locked quote as the database knows it right now: one line, negotiated qty 2 at 80.00.
     */
    private function assertLockedQuoteUntouched(int $quoteId): void
    {
        $quote = $this->freshQuote($quoteId);
        self::assertNotNull($quote, 'The locked quote must still exist.');

        $items = $quote->getAllVisibleItems();
        self::assertCount(1, $items, 'The locked quote must keep exactly its negotiated line.');
        self::assertEqualsWithDelta(2.0, (float)$items[0]->getQty(), 0.001, 'The negotiated qty is unchanged.');
        self::assertEqualsWithDelta(
            80.0,
            (float)$items[0]->getCustomPrice(),
            0.001,
            'The negotiated custom_price is unchanged.'
        );
    }

    /**
     * Load a quote through a FRESH repository instance, past every in-request cache; null when deleted.
     */
    private function freshQuote(int $quoteId): ?Quote
    {
        try {
            /** @var Quote $quote */
            $quote = $this->objectManager->create(\Magento\Quote\Api\CartRepositoryInterface::class)
                ->get($quoteId);

            return $quote;
        } catch (NoSuchEntityException) {
            return null;
        }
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
