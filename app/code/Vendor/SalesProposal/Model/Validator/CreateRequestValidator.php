<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Validator;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestInterface;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * Guards the create request before a single field of it reaches the aggregate.
 *
 * Rules are evaluated in a fixed, documented order and the FIRST violation throws:
 *
 *   1. the store exists                    -> store_not_found
 *   2. the customer exists                 -> customer_not_found
 *   3. the customer belongs to the store's website -> customer_not_found
 *   4. expires_at is strictly in the future (UTC)  -> expiry_in_past
 *   5. every fee amount is >= 0            -> fee_negative
 *
 * The order is part of the contract, not an accident of the code: a caller fixing errors one at a time
 * must not see them reshuffle between attempts. The store is checked first because rule 3 needs its
 * website, and a missing store would otherwise be reported as a customer problem.
 *
 * Two boundaries are deliberate. `expires_at` exactly equal to now is REJECTED — an offer that expires
 * at the instant it is created is not an offer, and ExpiryChecker treats that same boundary as already
 * expired, so accepting it here would create a proposal the domain considers dead. A fee of exactly 0
 * is ACCEPTED — a waived shipping charge is a real, and common, negotiated outcome; only a negative
 * fee is nonsense.
 */
class CreateRequestValidator
{
    /**
     * @param StoreRepositoryInterface $storeRepository
     * @param CustomerRepositoryInterface $customerRepository
     * @param DateTime $dateTime
     */
    public function __construct(
        private StoreRepositoryInterface $storeRepository,
        private CustomerRepositoryInterface $customerRepository,
        private DateTime $dateTime
    ) {
    }

    /**
     * Validate the whole create request, throwing on the first violation.
     *
     * @throws ProposalValidationException
     */
    public function validate(ProposalCreateRequestInterface $request): void
    {
        $store = $this->requireStore($request->getStoreId());
        $customer = $this->requireCustomer($request->getCustomerId());
        $this->assertCustomerBelongsToStoreWebsite($customer, $store);
        $this->assertExpiryIsInTheFuture($request->getExpiresAt());
        $this->assertFeesAreNotNegative($request);
    }

    /**
     * Load the store the proposal is for, or reject the request.
     *
     * @throws ProposalValidationException
     */
    private function requireStore(int $storeId): StoreInterface
    {
        try {
            return $this->storeRepository->getById($storeId);
        } catch (NoSuchEntityException $e) {
            throw new ProposalValidationException(
                __('No store with ID "%1" exists.', $storeId),
                ErrorCode::STORE_NOT_FOUND,
                $e
            );
        }
    }

    /**
     * Load the customer the proposal is addressed to, or reject the request.
     *
     * Any LocalizedException from the customer repository — NoSuchEntityException, or a corrupt row —
     * is reported as "customer not found": the caller's request is unfulfillable either way, and the
     * cause is chained so the real failure is never lost from the log.
     *
     * @throws ProposalValidationException
     */
    private function requireCustomer(int $customerId): CustomerInterface
    {
        try {
            return $this->customerRepository->getById($customerId);
        } catch (LocalizedException $e) {
            throw new ProposalValidationException(
                __('No customer with ID "%1" exists.', $customerId),
                ErrorCode::CUSTOMER_NOT_FOUND,
                $e
            );
        }
    }

    /**
     * Refuse a customer who does not shop on the store's website.
     *
     * Same error code as a missing customer, and deliberately: from the caller's side the customer is
     * not addressable on this store, and a distinct code would confirm that the id exists somewhere
     * else in the installation.
     *
     * @throws ProposalValidationException
     */
    private function assertCustomerBelongsToStoreWebsite(CustomerInterface $customer, StoreInterface $store): void
    {
        if ((int)$customer->getWebsiteId() === (int)$store->getWebsiteId()) {
            return;
        }

        throw new ProposalValidationException(
            __('Customer "%1" does not belong to the website of store "%2".', $customer->getId(), $store->getId()),
            ErrorCode::CUSTOMER_NOT_FOUND
        );
    }

    /**
     * Refuse an expiry that has already passed — or that is exactly now.
     *
     * A null expiry means "never expires" and is legal. An unparseable value cannot be shown to lie in
     * the future, so it is refused under the same code rather than being silently stored.
     *
     * @throws ProposalValidationException
     */
    private function assertExpiryIsInTheFuture(?string $expiresAt): void
    {
        if ($expiresAt === null || $expiresAt === '') {
            return;
        }

        $utc = new \DateTimeZone('UTC');
        try {
            $expiry = new \DateTimeImmutable($expiresAt, $utc);
        } catch (\Exception $e) {
            throw new ProposalValidationException(
                __('The expiry date "%1" is not a valid UTC date and time.', $expiresAt),
                ErrorCode::EXPIRY_IN_PAST,
                $e
            );
        }

        $now = new \DateTimeImmutable((string)$this->dateTime->gmtDate(), $utc);
        if ($expiry > $now) {
            return;
        }

        throw new ProposalValidationException(
            __('The expiry date "%1" must be in the future.', $expiresAt),
            ErrorCode::EXPIRY_IN_PAST
        );
    }

    /**
     * Refuse a negative fee. Zero is a legal amount.
     *
     * @throws ProposalValidationException
     */
    private function assertFeesAreNotNegative(ProposalCreateRequestInterface $request): void
    {
        foreach ($request->getFees() as $fee) {
            if ($fee->getAmount() < 0.0) {
                throw new ProposalValidationException(
                    __('The fee "%1" cannot be negative.', $fee->getLabel()),
                    ErrorCode::FEE_NEGATIVE
                );
            }
        }
    }
}
