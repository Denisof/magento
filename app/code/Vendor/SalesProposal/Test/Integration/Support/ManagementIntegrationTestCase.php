<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Support;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Catalog\Api\Data\ProductAttributeInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\ObjectManager\ConfigInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Api\TaxClassRepositoryInterface;
use Vendor\SalesProposal\Model\Actor\ActorResolver;
use Vendor\SalesProposalApi\Api\Data\FeeInterface;
use Vendor\SalesProposalApi\Api\Data\FeeInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalItemRequestInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemRequestInterfaceFactory;
use Vendor\SalesProposalApi\Api\ProposalManagementInterface;

/**
 * Harness for the bolt-004 service tests: a real management service acting as a chosen identity.
 *
 * It adds three things to the lifecycle harness it extends, and nothing else is faked:
 *
 * - **an identity** — a StaticUserContext registered under the preference UserContextInterface resolves
 *   to, so the REAL ActorResolver, built by the REAL object manager, reads it exactly as it would read
 *   the identity the webapi framework derives from a token. Everything the tests then assert about
 *   created_by_* and about the audit line's "who" travels the production path (ADR-010);
 * - **request objects** — built through the contracts' generated factories, i.e. the same classes
 *   Magento's ServiceInputProcessor deserializes a REST body into (ADR-004);
 * - **catalog and customer fixtures** — real products and real customers, because the two validation
 *   rules a mocked ProductRepository can only pretend to prove (does this SKU exist? is it a simple
 *   product?) are precisely the ones a merchant's catalog will decide.
 *
 * ObjectManager use is the integration-test bootstrap exception to the constructor-injection rule.
 */
abstract class ManagementIntegrationTestCase extends ProposalIntegrationTestCase
{
    /**
     * The admin user the tests act as by default. Not a real admin row: nothing in this bolt loads the
     * user — created_by_id is a plain column, and the audit trail records the id it was handed.
     */
    protected const ADMIN_ID = 7;

    /**
     * The integration (an ERP, a middleware) the actor tests act as.
     */
    protected const INTEGRATION_ID = 5;

    /**
     * Email of the Magento\Customer\_files\customer.php fixture customer, on website 1.
     */
    protected const FIXTURE_CUSTOMER_EMAIL = 'customer@example.com';

    /**
     * Store code of the store the second-website fixtures create.
     */
    protected const SECOND_STORE_CODE = 'fixture_second_store';

    /**
     * The service under test, rebuilt whenever the acting identity changes.
     */
    private ?ProposalManagementInterface $management = null;

    /**
     * A tax class that really exists in this installation, resolved once.
     */
    private ?int $taxClassId = null;

    /**
     * Shared instances this test registered, to be removed afterwards.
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
        $this->actingAsAdmin();
    }

    /**
     * @inheritDoc
     */
    protected function tearDown(): void
    {
        foreach ($this->registeredContexts ?? [] as $registeredType) {
            $this->objectManager->removeSharedInstance($registeredType);
        }
        $this->objectManager->removeSharedInstance(ActorResolver::class);

        parent::tearDown();
    }

    /**
     * The management service, built by DI for the identity currently acting.
     */
    protected function management(): ProposalManagementInterface
    {
        return $this->management;
    }

    /**
     * Act as an authenticated admin user.
     */
    protected function actingAsAdmin(int $adminId = self::ADMIN_ID): void
    {
        $this->actingAs($adminId, UserContextInterface::USER_TYPE_ADMIN);
    }

    /**
     * Act as an authenticated integration.
     */
    protected function actingAsIntegration(int $integrationId = self::INTEGRATION_ID): void
    {
        $this->actingAs($integrationId, UserContextInterface::USER_TYPE_INTEGRATION);
    }

    /**
     * Act as an authenticated customer.
     */
    protected function actingAsCustomer(int $customerId): void
    {
        $this->actingAs($customerId, UserContextInterface::USER_TYPE_CUSTOMER);
    }

    /**
     * Put the given identity behind every UserContextInterface the object manager hands out, and rebuild
     * the service so that its ActorResolver — a real one — reads it.
     *
     * Registered under the type the preference resolves to, because that is the key the object manager
     * looks a shared instance up by after applying preferences; registering under the interface alone
     * would be silently ignored. The ActorResolver's own shared instance is dropped so that switching
     * identity inside one test cannot be served a resolver built for the previous one.
     *
     * @param int|null $userId Null models a caller with no authenticated user at all.
     * @param int|null $userType One of the UserContextInterface::USER_TYPE_* constants.
     */
    protected function actingAs(?int $userId, ?int $userType): void
    {
        $context = new StaticUserContext($userId, $userType);
        $preference = $this->objectManager->get(ConfigInterface::class)
            ->getPreference(UserContextInterface::class);

        $this->objectManager->addSharedInstance($context, $preference);
        $this->objectManager->addSharedInstance($context, UserContextInterface::class);
        $this->registeredContexts[] = $preference;
        $this->registeredContexts[] = UserContextInterface::class;

        $this->objectManager->removeSharedInstance(ActorResolver::class);

        $this->management = $this->objectManager->create(ProposalManagementInterface::class);
    }

    /**
     * Build a create request, the way the webapi layer would deserialize one.
     *
     * @param array<string, mixed> $data Field values, keyed by ProposalCreateRequestInterface constant.
     * @param array<int, array<string, mixed>> $fees Fee specs: label, amount, taxClassId.
     */
    protected function createRequest(array $data = [], array $fees = []): ProposalCreateRequestInterface
    {
        /** @var ProposalCreateRequestInterface $request */
        $request = $this->objectManager->get(ProposalCreateRequestInterfaceFactory::class)->create();
        $request->setName($data[ProposalCreateRequestInterface::NAME] ?? 'Negotiated offer');
        $request->setCustomerId($data[ProposalCreateRequestInterface::CUSTOMER_ID] ?? 0);
        $request->setStoreId($data[ProposalCreateRequestInterface::STORE_ID] ?? 1);
        $request->setCustomerReference($data[ProposalCreateRequestInterface::CUSTOMER_REFERENCE] ?? null);
        $request->setExpiresAt($data[ProposalCreateRequestInterface::EXPIRES_AT] ?? null);
        $request->setFees(array_map(
            fn (array $spec): FeeInterface => $this->objectManager->get(FeeInterfaceFactory::class)->create([
                'label' => (string)$spec['label'],
                'amount' => (float)$spec['amount'],
                // A fee's tax class is validated against the real tax class repository, so a fee in an
                // integration test must name a class the installation actually has.
                'taxClassId' => (int)($spec['taxClassId'] ?? $this->existingTaxClassId()),
            ]),
            $fees
        ));

        return $request;
    }

    /**
     * The id of a tax class this installation really has.
     *
     * Resolved from the repository rather than hardcoded as 2: the validator asks the real
     * TaxClassRepository whether a fee's class exists, so the tests have to ask it the same question.
     */
    protected function existingTaxClassId(): int
    {
        if ($this->taxClassId !== null) {
            return $this->taxClassId;
        }

        $searchCriteria = $this->objectManager->create(SearchCriteriaBuilder::class)->create();
        $taxClasses = $this->objectManager->get(TaxClassRepositoryInterface::class)
            ->getList($searchCriteria)
            ->getItems();

        self::assertNotSame([], $taxClasses, 'The installation must have at least one tax class.');
        $this->taxClassId = (int)reset($taxClasses)->getClassId();

        return $this->taxClassId;
    }

    /**
     * The real ActorResolver, built by DI for the identity currently acting.
     */
    protected function actorResolver(): ActorResolver
    {
        return $this->objectManager->create(ActorResolver::class);
    }

    /**
     * Build one item request.
     *
     * @param array<string, mixed> $data Field values, keyed by ProposalItemRequestInterface constant.
     */
    protected function itemRequest(array $data): ProposalItemRequestInterface
    {
        /** @var ProposalItemRequestInterface $request */
        $request = $this->objectManager->get(ProposalItemRequestInterfaceFactory::class)->create();
        $request->setSku((string)$data[ProposalItemRequestInterface::SKU]);
        $request->setQty((float)($data[ProposalItemRequestInterface::QTY] ?? 1.0));
        $request->setNegotiatedPrice((float)($data[ProposalItemRequestInterface::NEGOTIATED_PRICE] ?? 0.0));
        $request->setSortOrder((int)($data[ProposalItemRequestInterface::SORT_ORDER] ?? 0));

        return $request;
    }

    /**
     * Create a real product of the given type, so that the SKU and type rules are decided by a catalog.
     */
    protected function createProduct(
        string $sku,
        string $typeId = Type::TYPE_SIMPLE,
        float $price = 10.0
    ): ProductInterface {
        /** @var ProductInterface $product */
        $product = $this->objectManager->create(ProductInterfaceFactory::class)->create();
        $product->setTypeId($typeId);
        $product->setAttributeSetId($this->defaultAttributeSetId());
        $product->setSku($sku);
        $product->setName('Product ' . $sku);
        $product->setPrice($price);
        $product->setVisibility(Visibility::VISIBILITY_BOTH);
        $product->setStatus(Status::STATUS_ENABLED);
        $product->setData('website_ids', [1]);
        $product->setData('stock_data', ['qty' => 100, 'is_in_stock' => 1, 'manage_stock' => 1]);

        return $this->objectManager->create(ProductRepositoryInterface::class)->save($product);
    }

    /**
     * The identifier of a fixture customer, looked up by email so that no test depends on an auto id.
     */
    protected function customerIdOf(string $email = self::FIXTURE_CUSTOMER_EMAIL, ?int $websiteId = null): int
    {
        return (int)$this->objectManager->get(CustomerRepositoryInterface::class)
            ->get($email, $websiteId)
            ->getId();
    }

    /**
     * The identifier of a store, by code.
     */
    protected function storeIdOf(string $code): int
    {
        return (int)$this->objectManager->get(StoreRepositoryInterface::class)->get($code)->getId();
    }

    /**
     * The website a store belongs to — the website a customer must belong to as well.
     */
    protected function websiteIdOfStore(int $storeId): int
    {
        return (int)$this->objectManager->get(StoreRepositoryInterface::class)
            ->getById($storeId)
            ->getWebsiteId();
    }

    /**
     * The base currency the given store actually has, read the same way the service reads it.
     */
    protected function baseCurrencyOf(int $storeId): string
    {
        return (string)$this->objectManager->get(StoreManagerInterface::class)
            ->getStore($storeId)
            ->getBaseCurrencyCode();
    }

    /**
     * Every item row a proposal owns, straight from the table, in the repository's own order.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function itemRows(int $proposalId): array
    {
        return $this->connection->fetchAll(
            $this->connection->select()
                ->from($this->resource->getTableName('sales_proposal_item'))
                ->where('proposal_id = ?', $proposalId)
                ->order('sort_order ASC')
                ->order('item_id ASC')
        );
    }

    /**
     * How many proposals the table holds for a customer — the "nothing was persisted" assertion.
     */
    protected function countProposalsFor(int $customerId): int
    {
        return (int)$this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('sales_proposal'), ['COUNT(*)'])
                ->where('customer_id = ?', $customerId)
        );
    }

    /**
     * Decode the single audit line this test produced, asserting there is exactly one.
     *
     * @return array<string, mixed>
     */
    protected function singleAuditRecord(): array
    {
        $lines = $this->auditLinesAppendedByThisTest();
        self::assertCount(1, $lines, 'One action, one audit line.');

        $record = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($record, 'The audit line must be standalone-parseable JSON.');
        self::assertSame(
            ['who', 'what', 'when', 'ip', 'result'],
            array_keys($record),
            'The audit record carries exactly who/what/when/ip/result (FR-15).'
        );

        return $record;
    }

    /**
     * The default product attribute set, resolved rather than hardcoded as 4.
     */
    private function defaultAttributeSetId(): int
    {
        return (int)$this->objectManager->get(EavConfig::class)
            ->getEntityType(ProductAttributeInterface::ENTITY_TYPE_CODE)
            ->getDefaultAttributeSetId();
    }
}
