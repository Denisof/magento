<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Actor\ActorResolver;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Model\Event\ProposalCreatedPayload;
use Vendor\SalesProposal\Model\Proposal;
use Vendor\SalesProposal\Model\Proposal\StateMachine;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposal\Model\ProposalCreateRequest;
use Vendor\SalesProposal\Model\ProposalFactory;
use Vendor\SalesProposal\Model\ProposalItem;
use Vendor\SalesProposal\Model\ProposalItemRequest;
use Vendor\SalesProposal\Model\ProposalManagement;
use Vendor\SalesProposal\Model\ResourceModel\Proposal as ProposalResource;
use Vendor\SalesProposal\Model\ResourceModel\ProposalItem as ProposalItemResource;
use Vendor\SalesProposal\Model\Validator\CreateRequestValidator;
use Vendor\SalesProposal\Model\Validator\ItemRequestValidator;
use Vendor\SalesProposalApi\Api\Data\FeeInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalItemRequestInterface;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\Exception\ProposalStateConflictException;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;
use Vendor\SalesProposalApi\Api\ProposalManagementInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The use-case layer's job is to hand the domain trustworthy inputs, so what is asserted here is mostly
 * what the service REFUSES to take from the caller: the status, the money, and above all the actor.
 */
class ProposalManagementTest extends TestCase
{
    private const NOW = '2026-07-12 10:00:00';
    private const NOW_ISO = '2026-07-12T10:00:00+00:00';
    private const PROPOSAL_ID = 11;
    private const STORE_ID = 1;
    private const CUSTOMER_ID = 5;

    /**
     * @var ProposalRepositoryInterface&MockObject
     */
    private ProposalRepositoryInterface $proposalRepository;

    /**
     * @var CreateRequestValidator&MockObject
     */
    private CreateRequestValidator $createRequestValidator;

    /**
     * @var ItemRequestValidator&MockObject
     */
    private ItemRequestValidator $itemRequestValidator;

    /**
     * @var StateMachine&MockObject
     */
    private StateMachine $stateMachine;

    /**
     * @var ManagerInterface&MockObject
     */
    private ManagerInterface $eventManager;

    /**
     * @var UserContextInterface&MockObject
     */
    private UserContextInterface $userContext;

    /**
     * Everything the repository has been asked to save, in call order.
     *
     * @var ProposalInterface[]
     */
    private array $saved = [];

    /**
     * The grand total each proposal carried at the moment it was handed to the repository.
     *
     * @var float[]
     */
    private array $grandTotalsAtSaveTime = [];

    private ProposalManagement $management;

    protected function setUp(): void
    {
        $this->proposalRepository = $this->createMock(ProposalRepositoryInterface::class);
        $this->createRequestValidator = $this->createMock(CreateRequestValidator::class);
        $this->itemRequestValidator = $this->createMock(ItemRequestValidator::class);
        $this->stateMachine = $this->createMock(StateMachine::class);
        $this->eventManager = $this->createMock(ManagerInterface::class);
        $this->userContext = $this->createMock(UserContextInterface::class);

        $this->proposalRepository->method('save')->willReturnCallback(
            function (ProposalInterface $proposal): ProposalInterface {
                $this->saved[] = $proposal;
                $this->grandTotalsAtSaveTime[] = $proposal->getGrandTotal();
                if ($proposal->getEntityId() === null) {
                    $proposal->setEntityId(self::PROPOSAL_ID);
                }
                // The repository owns the money (ADR-004): whatever it computes is what comes back.
                $proposal->setGrandTotal(999.0);

                return $proposal;
            }
        );

        $proposalFactory = $this->createMock(ProposalFactory::class);
        $proposalFactory->method('create')->willReturnCallback(fn(): Proposal => $this->makeProposal());

        $itemFactory = $this->createMock(ProposalItemInterfaceFactory::class);
        $itemFactory->method('create')->willReturnCallback(fn(): ProposalItem => $this->makeItem());

        $store = $this->createMock(Store::class);
        $store->method('getBaseCurrencyCode')->willReturn('EUR');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->with(self::STORE_ID)->willReturn($store);

        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturn(self::NOW);

        $this->management = new ProposalManagement(
            $this->proposalRepository,
            $proposalFactory,
            $itemFactory,
            $this->createRequestValidator,
            $this->itemRequestValidator,
            new ActorResolver($this->userContext),
            $this->stateMachine,
            $storeManager,
            $this->eventManager,
            $dateTime
        );
    }

    /**
     * A created proposal is a draft, made by the authenticated actor, in the store's currency, with a
     * total the repository — not the caller — decided.
     *
     * The hostile-body attack of ADR-004 cannot even be spelled here: the create contract has no
     * status, grand_total, created_by_* or entity_id field to carry (asserted separately below). So what
     * is proven instead is where each of those values actually comes from.
     */
    public function testCreateDerivesStatusActorCurrencyAndTotalsServerSide(): void
    {
        $this->authenticateAdmin(7);

        $proposal = $this->management->create($this->createRequest());

        self::assertSame(ProposalInterface::STATUS_DRAFT, $proposal->getStatus());
        self::assertSame(7, $proposal->getCreatedById());
        self::assertSame(ProposalInterface::CREATED_BY_TYPE_ADMIN, $proposal->getCreatedByType());
        self::assertSame('EUR', $proposal->getCurrencyCode());
        self::assertSame(999.0, $proposal->getGrandTotal());
        self::assertSame('Q3 pricing', $proposal->getName());
        self::assertSame(self::CUSTOMER_ID, $proposal->getCustomerId());
        self::assertSame('PO-1234', $proposal->getCustomerReference());
    }

    /**
     * The service never invents a total: what it hands the repository carries none, and the value that
     * comes back is the repository's. A client-supplied total is not validated — it is unrepresentable.
     */
    public function testCreateHandsTheRepositoryAProposalWithNoTotalOfItsOwn(): void
    {
        $this->authenticateAdmin(7);

        $proposal = $this->management->create($this->createRequest());

        self::assertSame([0.0], $this->grandTotalsAtSaveTime);
        self::assertSame(999.0, $proposal->getGrandTotal());
    }

    /**
     * The created event closes the FR-15 hole: it is dispatched exactly once, and only AFTER the save,
     * so an observer that hears it can always load the proposal it names.
     */
    public function testCreateDispatchesTheCreatedEventExactlyOnceAfterTheSave(): void
    {
        $this->authenticateAdmin(7);

        $this->eventManager->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(function (string $eventName, array $data): void {
                self::assertSame(ProposalCreatedPayload::EVENT_NAME, $eventName);
                self::assertCount(1, $this->saved, 'The event was dispatched before the proposal was saved.');

                $payload = $data['payload'];
                self::assertInstanceOf(ProposalCreatedPayload::class, $payload);
                self::assertSame(self::PROPOSAL_ID, $payload->getProposalId());
                self::assertSame(TransitionContext::ACTOR_ADMIN, $payload->getActorType());
                self::assertSame(7, $payload->getActorId());
                self::assertSame(self::CUSTOMER_ID, $payload->getCustomerId());
                self::assertSame(self::NOW_ISO, $payload->getOccurredAt());
            });

        $this->management->create($this->createRequest());
    }

    /**
     * ACTOR SPOOFING (ADR-010): a customer-typed user context produces a customer actor. There is no
     * argument, anywhere, through which a caller could make it produce an admin one.
     */
    public function testACustomerContextCannotProduceAnAdminActor(): void
    {
        $this->userContext->method('getUserId')->willReturn(42);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->proposalRepository->method('get')->willReturn($this->makeProposal([
            ProposalInterface::ENTITY_ID => self::PROPOSAL_ID,
            ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT,
        ]));

        $captured = null;
        $this->stateMachine->method('transition')->willReturnCallback(
            function (
                ProposalInterface $proposal,
                string $target,
                TransitionContext $context
            ) use (&$captured): ProposalInterface {
                $captured = $context;

                return $proposal;
            }
        );

        $this->management->open(self::PROPOSAL_ID);

        self::assertInstanceOf(TransitionContext::class, $captured);
        self::assertSame(TransitionContext::ACTOR_CUSTOMER, $captured->getActorType());
        self::assertSame(42, $captured->getActorId());
    }

    /**
     * The strongest form of the same guarantee, and the one thing here that would actually regress: the
     * contract has no actor parameter to fill. If someone adds `?TransitionContext $actor = null` "just
     * for testability", ADR-010 is void and this test is what says so.
     */
    public function testTheManagementContractHasNoActorParameter(): void
    {
        $open = new \ReflectionMethod(ProposalManagementInterface::class, 'open');
        self::assertCount(1, $open->getParameters());

        $reflection = new \ReflectionClass(ProposalManagementInterface::class);
        foreach ($reflection->getMethods() as $method) {
            foreach ($method->getParameters() as $parameter) {
                $type = $parameter->getType();
                $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : '';

                self::assertNotSame(
                    TransitionContext::class,
                    $typeName,
                    sprintf('%s() accepts an actor: it can therefore be forged (ADR-010).', $method->getName())
                );
                self::assertStringNotContainsStringIgnoringCase(
                    'actor',
                    $parameter->getName(),
                    sprintf('%s() accepts an actor: it can therefore be forged (ADR-010).', $method->getName())
                );
            }
        }
    }

    /**
     * HOSTILE BODY (ADR-004): the fields an attacker would want are not on the request contracts at all,
     * so no service code has to remember to strip them. A field added to the aggregate in a year's time
     * stays un-settable by default — that is the whole value of the split.
     *
     * @dataProvider forbiddenRequestSetterProvider
     */
    public function testRequestContractsCannotCarryServerDerivedFields(string $contract, string $setter): void
    {
        self::assertFalse(
            method_exists($contract, $setter),
            sprintf('%s::%s() would make a server-derived field client-settable (ADR-004).', $contract, $setter)
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function forbiddenRequestSetterProvider(): array
    {
        $create = ProposalCreateRequestInterface::class;
        $item = ProposalItemRequestInterface::class;

        return [
            'create: status' => [$create, 'setStatus'],
            'create: grand total' => [$create, 'setGrandTotal'],
            'create: created by id' => [$create, 'setCreatedById'],
            'create: created by type' => [$create, 'setCreatedByType'],
            'create: entity id' => [$create, 'setEntityId'],
            'create: currency code' => [$create, 'setCurrencyCode'],
            'create: materialized quote id' => [$create, 'setMaterializedQuoteId'],
            'create: order id' => [$create, 'setOrderId'],
            'create: activated at' => [$create, 'setActivatedAt'],
            'create: terms accepted at' => [$create, 'setTermsAcceptedAt'],
            'item: row total' => [$item, 'setRowTotal'],
            'item: proposal id' => [$item, 'setProposalId'],
            'item: item id' => [$item, 'setItemId'],
        ];
    }

    /**
     * A caller with no resolvable identity creates nothing — the refusal comes before any persistence.
     */
    public function testCreateRefusesAnUnattributableCaller(): void
    {
        $this->userContext->method('getUserId')->willReturn(null);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_GUEST);
        $this->proposalRepository->expects(self::never())->method('save');

        $this->expectException(AuthorizationException::class);

        $this->management->create($this->createRequest());
    }

    /**
     * open() and revoke() do exactly one thing: delegate to the sole writer of the status field.
     *
     * @dataProvider transitionProvider
     */
    public function testTransitionsAreDelegatedToTheStateMachine(string $method, string $expectedTarget): void
    {
        $this->authenticateAdmin(7);
        $proposal = $this->makeProposal([
            ProposalInterface::ENTITY_ID => self::PROPOSAL_ID,
            ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT,
        ]);
        $this->proposalRepository->expects(self::once())
            ->method('get')
            ->with(self::PROPOSAL_ID)
            ->willReturn($proposal);

        $this->stateMachine->expects(self::once())
            ->method('transition')
            ->with(
                self::identicalTo($proposal),
                self::identicalTo($expectedTarget),
                self::callback(
                    static fn(TransitionContext $context): bool
                        => $context->getActorType() === TransitionContext::ACTOR_ADMIN
                        && $context->getActorId() === 7
                )
            )
            ->willReturn($proposal);

        // The service must not write the status itself, nor dispatch: both belong to the state machine.
        $this->eventManager->expects(self::never())->method('dispatch');
        $this->proposalRepository->expects(self::never())->method('save');

        self::assertSame($proposal, $this->management->{$method}(self::PROPOSAL_ID));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function transitionProvider(): array
    {
        return [
            'open' => ['open', ProposalInterface::STATUS_OPEN],
            'revoke' => ['revoke', ProposalInterface::STATUS_REVOKED],
        ];
    }

    /**
     * An illegal move is an error, and the service does not soften it (ADR-008): opening an open
     * proposal must not become a no-op on its way through here.
     *
     * @dataProvider transitionProvider
     */
    public function testInvalidTransitionsPropagateUnswallowed(string $method): void
    {
        $this->authenticateAdmin(7);
        $this->proposalRepository->method('get')->willReturn($this->makeProposal([
            ProposalInterface::ENTITY_ID => self::PROPOSAL_ID,
            ProposalInterface::STATUS => ProposalInterface::STATUS_ORDERED,
        ]));
        $this->stateMachine->method('transition')->willThrowException(
            new InvalidTransitionException(__('A sales proposal cannot move from "ordered" to "open".'))
        );

        $this->expectException(InvalidTransitionException::class);

        $this->management->{$method}(self::PROPOSAL_ID);
    }

    /**
     * Items are added to a draft, and the same SKU sent twice is one line with the last values winning
     * — an appended duplicate would silently double-count the correction in the grand total.
     */
    public function testAddItemsUpsertsBySkuOnADraft(): void
    {
        $this->authenticateAdmin(7);
        $existing = $this->makeItem([
            'item_id' => 3,
            'sku' => 'SKU-A',
            'qty' => 1.0,
            'negotiated_price' => 10.0,
        ]);
        $this->proposalRepository->method('get')->willReturn($this->makeProposal([
            ProposalInterface::ENTITY_ID => self::PROPOSAL_ID,
            ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT,
            ProposalInterface::ITEMS => [$existing],
        ]));

        $proposal = $this->management->addItems(self::PROPOSAL_ID, [
            $this->itemRequest('SKU-A', 4.0, 8.0, 1),
            $this->itemRequest('SKU-B', 2.0, 5.0, 2),
            $this->itemRequest('SKU-B', 3.0, 4.0, 2),
        ]);

        $items = $proposal->getItems();
        self::assertCount(2, $items, 'A repeated SKU must upsert, never append a second line.');
        self::assertSame('SKU-A', $items[0]->getSku());
        self::assertSame(3, $items[0]->getItemId(), 'The existing line must be updated, not replaced.');
        self::assertSame(4.0, $items[0]->getQty());
        self::assertSame(8.0, $items[0]->getNegotiatedPrice());
        self::assertSame('SKU-B', $items[1]->getSku());
        self::assertSame(3.0, $items[1]->getQty(), 'The last qty for a SKU wins.');
        self::assertSame(4.0, $items[1]->getNegotiatedPrice());
    }

    /**
     * Items are validated before they touch the aggregate, and a rejection saves nothing.
     */
    public function testAddItemsValidatesBeforeItSaves(): void
    {
        $this->authenticateAdmin(7);
        $this->proposalRepository->method('get')->willReturn($this->makeProposal([
            ProposalInterface::ENTITY_ID => self::PROPOSAL_ID,
            ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT,
        ]));
        $this->itemRequestValidator->expects(self::once())
            ->method('validate')
            ->willThrowException(
                new ProposalValidationException(
                    __('No product with SKU "%1" exists.', 'GHOST'),
                    ErrorCode::SKU_NOT_FOUND
                )
            );
        $this->proposalRepository->expects(self::never())->method('save');

        $this->expectException(ProposalValidationException::class);

        $this->management->addItems(self::PROPOSAL_ID, [$this->itemRequest('GHOST', 1.0, 1.0, 1)]);
    }

    /**
     * One item leaves, the rest stay, and the repository recomputes the total.
     */
    public function testRemoveItemDropsOnlyTheNamedItem(): void
    {
        $this->authenticateAdmin(7);
        $this->proposalRepository->method('get')->willReturn($this->makeProposal([
            ProposalInterface::ENTITY_ID => self::PROPOSAL_ID,
            ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT,
            ProposalInterface::ITEMS => [
                $this->makeItem(['item_id' => 3, 'sku' => 'SKU-A']),
                $this->makeItem(['item_id' => 4, 'sku' => 'SKU-B']),
            ],
        ]));

        $proposal = $this->management->removeItem(self::PROPOSAL_ID, 3);

        $items = $proposal->getItems();
        self::assertCount(1, $items);
        self::assertSame('SKU-B', $items[0]->getSku());
    }

    /**
     * Removing an item that is not on the proposal is a 404, not a silent success.
     */
    public function testRemoveItemRejectsAnUnknownItemId(): void
    {
        $this->authenticateAdmin(7);
        $this->proposalRepository->method('get')->willReturn($this->makeProposal([
            ProposalInterface::ENTITY_ID => self::PROPOSAL_ID,
            ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT,
            ProposalInterface::ITEMS => [$this->makeItem(['item_id' => 3, 'sku' => 'SKU-A'])],
        ]));
        $this->proposalRepository->expects(self::never())->method('save');

        $this->expectException(NoSuchEntityException::class);

        $this->management->removeItem(self::PROPOSAL_ID, 99);
    }

    /**
     * Items change in draft and nowhere else. Every other status is a CONFLICT — the payload was fine,
     * the proposal had simply moved on (ADR-011), and a client can tell a lost race from a bad request.
     *
     * @dataProvider nonDraftStatusProvider
     */
    public function testItemMutationIsRefusedOutsideDraft(string $status): void
    {
        $this->authenticateAdmin(7);
        $this->proposalRepository->method('get')->willReturn($this->makeProposal([
            ProposalInterface::ENTITY_ID => self::PROPOSAL_ID,
            ProposalInterface::STATUS => $status,
            ProposalInterface::ITEMS => [$this->makeItem(['item_id' => 3, 'sku' => 'SKU-A'])],
        ]));
        $this->proposalRepository->expects(self::never())->method('save');

        try {
            $this->management->addItems(self::PROPOSAL_ID, [$this->itemRequest('SKU-A', 1.0, 1.0, 1)]);
            self::fail('Adding an item to a ' . $status . ' proposal must be refused.');
        } catch (ProposalStateConflictException $e) {
            self::assertSame(ErrorCode::PROPOSAL_NOT_DRAFT, $e->getErrorCode());
        }

        try {
            $this->management->removeItem(self::PROPOSAL_ID, 3);
            self::fail('Removing an item from a ' . $status . ' proposal must be refused.');
        } catch (ProposalStateConflictException $e) {
            self::assertSame(ErrorCode::PROPOSAL_NOT_DRAFT, $e->getErrorCode());
        }
    }

    /**
     * @return array<string, array{string}>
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
     * Activation ships in bolt 009. Until then the method refuses loudly: half-activating a proposal —
     * stamping terms acceptance with no materialized cart behind it — would be worse than not trying.
     */
    public function testEnableIsNotAvailableYet(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Proposal activation is not available yet.');

        $this->management->enable(self::PROPOSAL_ID, true);
    }

    /**
     * Populate the user context the way the webapi framework does from an authenticated admin token.
     */
    private function authenticateAdmin(int $adminId): void
    {
        $this->userContext->method('getUserId')->willReturn($adminId);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_ADMIN);
    }

    /**
     * Build the create request a well-behaved client sends.
     */
    private function createRequest(): ProposalCreateRequest
    {
        $request = new ProposalCreateRequest(
            $this->createMock(Context::class),
            $this->createMock(Registry::class),
            $this->createMock(ExtensionAttributesFactory::class),
            $this->createMock(AttributeValueFactory::class)
        );
        $request->setName('Q3 pricing');
        $request->setCustomerId(self::CUSTOMER_ID);
        $request->setStoreId(self::STORE_ID);
        $request->setCustomerReference('PO-1234');
        $request->setExpiresAt('2026-12-31 00:00:00');

        return $request;
    }

    /**
     * Build one item request.
     */
    private function itemRequest(string $sku, float $qty, float $price, int $sortOrder): ProposalItemRequest
    {
        $request = new ProposalItemRequest(
            $this->createMock(Context::class),
            $this->createMock(Registry::class),
            $this->createMock(ExtensionAttributesFactory::class),
            $this->createMock(AttributeValueFactory::class)
        );
        $request->setSku($sku);
        $request->setQty($qty);
        $request->setNegotiatedPrice($price);
        $request->setSortOrder($sortOrder);

        return $request;
    }

    /**
     * Build a proposal with a mocked framework context and a real JSON serializer.
     *
     * @param array<string, mixed> $data
     */
    private function makeProposal(array $data = []): Proposal
    {
        $resource = $this->createMock(ProposalResource::class);
        $resource->method('getIdFieldName')->willReturn('entity_id');

        return new Proposal(
            $this->createMock(Context::class),
            $this->createMock(Registry::class),
            $this->createMock(ExtensionAttributesFactory::class),
            $this->createMock(AttributeValueFactory::class),
            new Json(),
            $this->createMock(FeeInterfaceFactory::class),
            $resource,
            null,
            $data
        );
    }

    /**
     * Build a line item with a mocked framework context and resource.
     *
     * @param array<string, mixed> $data
     */
    private function makeItem(array $data = []): ProposalItem
    {
        $resource = $this->createMock(ProposalItemResource::class);
        $resource->method('getIdFieldName')->willReturn('item_id');

        return new ProposalItem(
            $this->createMock(Context::class),
            $this->createMock(Registry::class),
            $this->createMock(ExtensionAttributesFactory::class),
            $this->createMock(AttributeValueFactory::class),
            $resource,
            null,
            $data
        );
    }
}
