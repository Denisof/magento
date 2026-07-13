<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Plugin;

use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\BillingAddressManagementInterface;
use Magento\Quote\Api\Data\AddressInterface;
use Magento\Quote\Api\Data\AddressInterfaceFactory;
use Magento\Quote\Api\Data\PaymentInterfaceFactory;
use Magento\Quote\Api\PaymentMethodManagementInterface;
use Magento\Checkout\Api\Data\ShippingInformationInterfaceFactory;
use Magento\Checkout\Api\ShippingInformationManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Vendor\SalesProposal\Test\Integration\Support\QuoteTotalsIntegrationTestCase;

/**
 * Story 004, as reversed at the design gate (ADR-012): the checkout contracts are the TRANSACTION and
 * are never plugged. This test is the tripwire that keeps them that way — the plausible-sounding
 * "hardening" that blocks saveAddressInformation or assign() because they "write to the quote" would
 * strand every accepted offer as a cart that can never be paid for, and it fails here first.
 *
 * The proof runs the real checkout, step by step, on a LOCKED quote: shipping information (address +
 * carrier), billing assignment, payment method, place order. Every step must SUCCEED, and after every
 * step the negotiated custom_price must still be on the item — the offer immutable, the transaction
 * free — until the order exists and carries the negotiated price itself.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class LockedCheckoutCompletionTest extends QuoteTotalsIntegrationTestCase
{
    private const NEGOTIATED_PRICE = 80.0;
    private const NEGOTIATED_QTY = 2.0;

    /**
     * Every checkout step in order, on a locked quote: all succeed, the negotiated price survives each
     * one, and the order that comes out the other end carries it.
     *
     * @magentoConfigFixture current_store payment/checkmo/active 1
     * @magentoConfigFixture current_store carriers/flatrate/active 1
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testCheckoutCompletesOnALockedQuoteWithTheNegotiatedPriceIntact(): void
    {
        $locked = $this->createCart([['qty' => self::NEGOTIATED_QTY, 'price' => self::NEGOTIATED_PRICE]]);
        $this->linkProposal($locked, [['qty' => self::NEGOTIATED_QTY, 'price' => self::NEGOTIATED_PRICE]]);
        $cartId = (int)$locked->getId();

        // Shipping information: address AND carrier choice, the exact contract FR-7 originally listed
        // for blocking and ADR-012 struck from the list.
        $shippingInformation = $this->objectManager->get(ShippingInformationInterfaceFactory::class)->create();
        $shippingInformation->setShippingAddress($this->checkoutAddress())
            ->setBillingAddress($this->checkoutAddress())
            ->setShippingCarrierCode('flatrate')
            ->setShippingMethodCode('flatrate');
        $this->objectManager->get(ShippingInformationManagementInterface::class)
            ->saveAddressInformation($cartId, $shippingInformation);
        $this->assertNegotiatedPriceIntact($cartId, 'saving shipping information');

        // Billing assignment: the other struck contract.
        $this->objectManager->get(BillingAddressManagementInterface::class)
            ->assign($cartId, $this->checkoutAddress());
        $this->assertNegotiatedPriceIntact($cartId, 'assigning the billing address');

        // Payment method: never intercepted, by design.
        $payment = $this->objectManager->get(PaymentInterfaceFactory::class)->create();
        $payment->setMethod('checkmo');
        $this->objectManager->get(PaymentMethodManagementInterface::class)->set($cartId, $payment);
        $this->assertNegotiatedPriceIntact($cartId, 'setting the payment method');

        // Place the order. A locked cart whose owner cannot complete this step is broken, not immutable.
        $orderId = (int)$this->objectManager->get(CartManagementInterface::class)->placeOrder($cartId);
        self::assertGreaterThan(0, $orderId, 'The order must be placed on the locked quote.');

        $order = $this->objectManager->get(OrderRepositoryInterface::class)->get($orderId);
        $orderItems = array_values($order->getItems());
        self::assertCount(1, $orderItems, 'The order carries the negotiated line, no more, no fewer.');
        self::assertEqualsWithDelta(
            self::NEGOTIATED_PRICE,
            (float)$orderItems[0]->getBasePrice(),
            0.001,
            'The negotiated price must reach the order untouched.'
        );
        self::assertEqualsWithDelta(
            self::NEGOTIATED_QTY,
            (float)$orderItems[0]->getQtyOrdered(),
            0.001,
            'The negotiated quantity must reach the order untouched.'
        );
    }

    /**
     * Reload the quote through a FRESH repository instance — past every in-request cache — and assert
     * the negotiated price and quantity are exactly what the proposal fixed.
     */
    private function assertNegotiatedPriceIntact(int $cartId, string $afterStep): void
    {
        $quote = $this->objectManager->create(CartRepositoryInterface::class)->get($cartId);
        $items = $quote->getAllVisibleItems();
        self::assertCount(1, $items, sprintf('The locked cart must still carry its one line after %s.', $afterStep));
        self::assertEqualsWithDelta(
            self::NEGOTIATED_PRICE,
            (float)$items[0]->getCustomPrice(),
            0.001,
            sprintf('custom_price must survive %s.', $afterStep)
        );
        self::assertEqualsWithDelta(
            self::NEGOTIATED_QTY,
            (float)$items[0]->getQty(),
            0.001,
            sprintf('The negotiated quantity must survive %s.', $afterStep)
        );
    }

    /**
     * A checkout-plane address: the same US/California data the cart fixture uses, as the API receives it.
     */
    private function checkoutAddress(): AddressInterface
    {
        /** @var AddressInterface $address */
        $address = $this->objectManager->get(AddressInterfaceFactory::class)->create();
        $address->setFirstname('Negotiated')
            ->setLastname('Buyer')
            ->setStreet(['1 Market Street'])
            ->setCity('Los Angeles')
            ->setRegionId(12)
            ->setRegion('California')
            ->setPostcode('90210')
            ->setCountryId('US')
            ->setTelephone('5550100')
            ->setEmail('negotiated.buyer@example.com');

        return $address;
    }
}
