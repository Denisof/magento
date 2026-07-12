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
use Magento\Tax\Model\ClassModel;
use Magento\Tax\Api\TaxClassRepositoryInterface;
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
 *   4. customer_reference fits the column   -> customer_reference_too_long
 *   5. expires_at is strictly in the future (UTC)  -> expiry_in_past
 *   6. every fee amount is >= 0            -> fee_negative
 *   7. every fee's tax class is usable      -> fee_tax_class_not_found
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
     * The schema's column width (db_schema.xml), restated as a request rule so an over-long value is a
     * clean 400 rather than a driver exception surfacing as a 500.
     */
    private const CUSTOMER_REFERENCE_MAX_LENGTH = 255;

    /**
     * Magento's "None" tax class. There is no such row in tax_class, on purpose: zero is the absence of
     * a class, not a reference to one, and it is what an untaxed fee carries.
     */
    private const TAX_CLASS_NONE = 0;

    /**
     * @param StoreRepositoryInterface $storeRepository
     * @param CustomerRepositoryInterface $customerRepository
     * @param TaxClassRepositoryInterface $taxClassRepository
     * @param DateTime $dateTime
     */
    public function __construct(
        private StoreRepositoryInterface $storeRepository,
        private CustomerRepositoryInterface $customerRepository,
        private TaxClassRepositoryInterface $taxClassRepository,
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
        $this->assertCustomerReferenceFits($request);
        $this->assertExpiryIsInTheFuture($request->getExpiresAt());
        $this->assertFeesAreNotNegative($request);
        $this->assertFeeTaxClassesAreUsable($request);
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
     * The same error code AND the same message as a missing customer, deliberately. From the caller's
     * side the customer is simply not addressable on this store, and any difference between the two
     * answers — a distinct code, or merely a distinct sentence — is an oracle: a sales actor scoped to
     * one website could walk the id space and learn exactly which customers exist on the others. The
     * message must not say more than the code does.
     *
     * @throws ProposalValidationException
     */
    private function assertCustomerBelongsToStoreWebsite(CustomerInterface $customer, StoreInterface $store): void
    {
        if ((int)$customer->getWebsiteId() === (int)$store->getWebsiteId()) {
            return;
        }

        throw new ProposalValidationException(
            __('No customer with ID "%1" exists.', $customer->getId()),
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

    /**
     * Refuse a fee whose tax class does not exist, or is not a class a fee can be taxed under.
     *
     * The tax class is not decoration: unit 005's totals collector hands the fee to Magento's tax
     * calculation under this class (FR-11). An id that does not exist is accepted quietly here and
     * then surfaces, much later, as a broken total on a proposal a customer is trying to accept.
     *
     * Two rules, and the first is a trap worth naming. **Zero means "no tax"** — it is Magento's
     * canonical "None", it is what Fee itself defaults to, and there is deliberately no row with
     * class_id 0 in the tax_class table. Looking it up would reject a waived, untaxed fee: a pallet
     * deposit, a handling charge the merchant does not tax. An untaxed fee is a normal negotiated
     * outcome and must stay expressible, so zero short-circuits before the repository is ever asked.
     *
     * The second: the class must be a PRODUCT class. Magento's tax classes come in two kinds, and a
     * fee taxed under a *customer* class (id 3, "Retail Customer", in a stock install) is nonsense
     * that CommonTaxCollector cannot act on — an easy id to pass by accident, and a silent one.
     *
     * @throws ProposalValidationException
     */
    private function assertFeeTaxClassesAreUsable(ProposalCreateRequestInterface $request): void
    {
        foreach ($request->getFees() as $fee) {
            $taxClassId = $fee->getTaxClassId();

            if ($taxClassId === self::TAX_CLASS_NONE) {
                continue;
            }

            try {
                $taxClass = $this->taxClassRepository->get($taxClassId);
            } catch (LocalizedException $e) {
                throw new ProposalValidationException(
                    __('The fee "%1" refers to tax class "%2", which does not exist.', $fee->getLabel(), $taxClassId),
                    ErrorCode::FEE_TAX_CLASS_NOT_FOUND,
                    $e
                );
            }

            if ($taxClass->getClassType() !== ClassModel::TAX_CLASS_TYPE_PRODUCT) {
                throw new ProposalValidationException(
                    __(
                        'The fee "%1" must be taxed under a product tax class; "%2" is a %3 class.',
                        $fee->getLabel(),
                        $taxClass->getClassName(),
                        $taxClass->getClassType()
                    ),
                    ErrorCode::FEE_TAX_CLASS_NOT_FOUND
                );
            }
        }
    }

    /**
     * Refuse a customer reference longer than the column that has to hold it.
     *
     * Without this the value reaches the database and comes back as a driver exception — a 500, and a
     * stack trace, for what is plainly a bad request. The schema's 255 is the contract; say so.
     *
     * @throws ProposalValidationException
     */
    private function assertCustomerReferenceFits(ProposalCreateRequestInterface $request): void
    {
        $reference = $request->getCustomerReference();

        if ($reference !== null && mb_strlen($reference) > self::CUSTOMER_REFERENCE_MAX_LENGTH) {
            throw new ProposalValidationException(
                __(
                    'The customer reference may be at most %1 characters long.',
                    self::CUSTOMER_REFERENCE_MAX_LENGTH
                ),
                ErrorCode::CUSTOMER_REFERENCE_TOO_LONG
            );
        }
    }
}
