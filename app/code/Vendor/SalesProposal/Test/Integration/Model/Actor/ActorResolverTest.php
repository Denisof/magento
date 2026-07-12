<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Model\Actor;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\AuthorizationException;
use Vendor\SalesProposal\Model\Event\ProposalCreatedPayload;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposal\Test\Integration\Support\ManagementIntegrationTestCase;
use Vendor\SalesProposal\Test\Integration\Support\PayloadSpyObserver;
use Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * The trust boundary, exercised through the whole stack (ADR-010).
 *
 * The unit suite proves the mapping from UserContextInterface to TransitionContext against a mock. What
 * it cannot prove — and what an audit trail is worth nothing without — is that the identity the framework
 * resolved is the identity that lands in the created_by_* columns AND in the audit line's "who", with no
 * way for a caller to influence either. So these tests put an identity behind the object manager's own
 * UserContextInterface, call the real service, and then read the row and the log file.
 *
 * The service takes no actor argument, and that is the whole defense: there is nothing here to forge.
 * The only way these tests can change who is acting is by changing the authenticated identity itself.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Customer/_files/customer.php
 */
class ActorResolverTest extends ManagementIntegrationTestCase
{
    /**
     * The resolved identity lands in the row and in the audit line, and the two can never disagree.
     *
     * Only the two sales-plane identities can be asserted this way, because only they may create: the
     * service refuses a customer the operation outright (see below). The customer mapping is asserted
     * against the resolver itself, which is where it is decided.
     *
     * @dataProvider salesPlaneIdentityProvider
     */
    public function testTheAuthenticatedIdentityIsStampedOnTheRowAndOnTheAuditLine(
        int $userType,
        int $userId,
        string $expectedCreatedByType,
        string $expectedWho
    ): void {
        $spy = new PayloadSpyObserver();
        $this->registerObserver([ProposalCreatedPayload::EVENT_NAME], $spy);

        $this->actingAs($userId, $userType);

        $proposal = $this->management()->create($this->createRequest([
            ProposalCreateRequestInterface::CUSTOMER_ID => $this->customerIdOf(),
            ProposalCreateRequestInterface::STORE_ID => 1,
        ]));
        $proposalId = (int)$proposal->getEntityId();

        self::assertSame(
            $expectedCreatedByType,
            $this->rawColumn($proposalId, 'created_by_type'),
            'created_by_type comes from the authenticated user type, and from nowhere else.'
        );
        self::assertSame((string)$userId, $this->rawColumn($proposalId, 'created_by_id'));

        $record = $this->singleAuditRecord();
        self::assertSame($expectedWho, $record['who'], 'The audit line names the same actor as the row.');
        self::assertSame(ProposalCreatedPayload::EVENT_NAME, $record['what']['event']);
        self::assertSame($proposalId, $record['what']['proposal_id']);
    }

    /**
     * A customer-typed context resolves to a CUSTOMER actor — never an admin one — and the sales plane
     * is then closed to it.
     *
     * Two rules, and they compose: the resolver decides *who* you are (and a customer context can no
     * more become an admin record than it can pick its own user type), and the service decides *whose
     * operation this is* (composing a proposal belongs to the sales side). The first is ADR-010; the
     * second is the defense in depth behind the route ACL, which is a configuration file one careless
     * `self` away from letting a customer draw up proposals for other customers.
     */
    public function testACustomerContextResolvesToACustomerActorAndIsRefusedOnTheSalesPlane(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);

        $actor = $this->actorResolver()->resolve();
        self::assertSame(TransitionContext::ACTOR_CUSTOMER, $actor->getActorType());
        self::assertSame($customerId, $actor->getActorId());
        self::assertSame(
            ['id' => $customerId, 'type' => ProposalInterface::CREATED_BY_TYPE_CUSTOMER],
            $this->actorResolver()->createdBy(),
            'A customer-typed user context cannot produce an admin created_by pair.'
        );

        $before = $this->countProposalsFor($customerId);

        try {
            $this->management()->create($this->createRequest([
                ProposalCreateRequestInterface::CUSTOMER_ID => $customerId,
                ProposalCreateRequestInterface::STORE_ID => 1,
            ]));
            self::fail('A customer must not be able to compose a proposal.');
        } catch (AuthorizationException $e) {
            self::assertStringContainsString('customer', $e->getMessage());
        }

        self::assertSame(
            $before,
            $this->countProposalsFor($customerId),
            'A refused creation leaves no row — not even one attributed to the customer.'
        );
    }

    /**
     * Every sales-plane operation is closed to a customer, not merely create().
     *
     * Asserted operation by operation because the rule is only worth anything if it holds on all of
     * them: an ACL protecting four routes and forgetting the fifth is the classic way this fails.
     */
    public function testACustomerIsRefusedEverySalesPlaneOperation(): void
    {
        $customerId = $this->customerIdOf();
        $proposal = $this->createProposal(
            [
                ProposalInterface::CUSTOMER_ID => $customerId,
                ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT,
            ],
            [['sku' => 'SP-ACL-1', 'qty' => 1.0, 'price' => 10.0]]
        );
        $proposalId = (int)$proposal->getEntityId();
        $itemId = (int)$this->itemRows($proposalId)[0]['item_id'];

        $this->actingAsCustomer($customerId);

        $operations = [
            'create' => fn () => $this->management()->create($this->createRequest([
                ProposalCreateRequestInterface::CUSTOMER_ID => $customerId,
                ProposalCreateRequestInterface::STORE_ID => 1,
            ])),
            'addItems' => fn () => $this->management()->addItems($proposalId, []),
            'removeItem' => fn () => $this->management()->removeItem($proposalId, $itemId),
            'open' => fn () => $this->management()->open($proposalId),
            'revoke' => fn () => $this->management()->revoke($proposalId),
        ];

        foreach ($operations as $name => $operation) {
            try {
                $operation();
                self::fail(sprintf('A customer must not be able to call %s().', $name));
            } catch (AuthorizationException $e) {
                self::assertStringContainsString('not allowed', $e->getMessage());
            }
        }

        self::assertSame(
            ProposalInterface::STATUS_DRAFT,
            $this->rawStatus($proposalId),
            'None of the refused operations may have moved the proposal.'
        );
        self::assertCount(1, $this->itemRows($proposalId), 'Nor removed its item.');
    }

    /**
     * An unattributable identity is REFUSED, and nothing at all is persisted.
     *
     * FR-15 wants "who" on every record, so a creation nobody can be held responsible for is not a
     * record with a missing field — it is a creation that must not happen. The request here is
     * perfectly valid, so what is asserted is precisely that a well-formed request from an unnameable
     * caller still writes no row and no audit line.
     *
     * @dataProvider unresolvableIdentityProvider
     */
    public function testAnUnresolvableIdentityIsRefusedAndNothingIsPersisted(?int $userId, ?int $userType): void
    {
        $customerId = $this->customerIdOf();
        $before = $this->countProposalsFor($customerId);

        $this->actingAs($userId, $userType);

        try {
            $this->management()->create($this->createRequest([
                ProposalCreateRequestInterface::NAME => 'Created by nobody',
                ProposalCreateRequestInterface::CUSTOMER_ID => $customerId,
                ProposalCreateRequestInterface::STORE_ID => 1,
            ]));
            self::fail('A state change that cannot be attributed to anybody must be refused.');
        } catch (AuthorizationException $e) {
            self::assertStringContainsString('authenticated user', $e->getMessage());
        }

        self::assertSame(
            $before,
            $this->countProposalsFor($customerId),
            'A refused creation must leave no row behind.'
        );
        self::assertSame(
            [],
            $this->auditLinesAppendedByThisTest(),
            'And no audit line either: there is no "who" to write, which is exactly why it was refused.'
        );
    }

    /**
     * The identities allowed to compose a proposal.
     *
     * @return array<string, array{0: int, 1: int, 2: string, 3: string}>
     */
    public static function salesPlaneIdentityProvider(): array
    {
        return [
            'admin' => [
                UserContextInterface::USER_TYPE_ADMIN,
                self::ADMIN_ID,
                ProposalInterface::CREATED_BY_TYPE_ADMIN,
                'admin:' . self::ADMIN_ID,
            ],
            'integration' => [
                UserContextInterface::USER_TYPE_INTEGRATION,
                self::INTEGRATION_ID,
                ProposalInterface::CREATED_BY_TYPE_INTEGRATION,
                'integration:' . self::INTEGRATION_ID,
            ],
        ];
    }

    /**
     * Every identity that names nobody.
     *
     * @return array<string, array{0: int|null, 1: int|null}>
     */
    public static function unresolvableIdentityProvider(): array
    {
        return [
            'no user at all' => [null, UserContextInterface::USER_TYPE_ADMIN],
            'a user id of zero' => [0, UserContextInterface::USER_TYPE_ADMIN],
            'a guest' => [1, UserContextInterface::USER_TYPE_GUEST],
            'an unauthenticated guest' => [null, UserContextInterface::USER_TYPE_GUEST],
            'a user type nobody recognises' => [1, 99],
            'no type at all' => [1, null],
        ];
    }
}
