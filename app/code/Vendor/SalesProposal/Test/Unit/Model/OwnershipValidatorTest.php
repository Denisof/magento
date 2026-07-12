<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model;

use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\OwnershipValidator;
use Vendor\SalesProposal\Model\Proposal;
use Vendor\SalesProposal\Model\ProposalFactory;
use Vendor\SalesProposal\Model\ProposalRepository;
use Vendor\SalesProposal\Model\ResourceModel\Proposal as ProposalResource;
use Vendor\SalesProposal\Model\ResourceModel\Proposal\CollectionFactory as ProposalCollectionFactory;
use Vendor\SalesProposal\Model\ResourceModel\ProposalItem as ProposalItemResource;
use Vendor\SalesProposal\Model\ResourceModel\ProposalItem\CollectionFactory as ProposalItemCollectionFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterfaceFactory;

/**
 * The validator has one branch, so the interesting test is not "does it throw" — it is "does it throw
 * something an attacker cannot tell apart from a genuine miss".
 *
 * A 403 on a foreign proposal would be an existence oracle: walk the ids, and every 403 is a real
 * proposal, every 404 is a gap. That leaks how many negotiated offers the business carries. So the
 * oracle-closure test below does not check for a hardcoded string — it obtains the message a REAL
 * ProposalRepository::get() produces on a miss and asserts byte-for-byte equality with the message the
 * validator produces on a foreign proposal. If either side is ever reworded, this fails.
 */
class OwnershipValidatorTest extends TestCase
{
    private const PROPOSAL_ID = 404;
    private const OWNER_ID = 7;
    private const ATTACKER_ID = 9;

    private OwnershipValidator $ownershipValidator;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->ownershipValidator = new OwnershipValidator();
    }

    /**
     * The owner is let through, silently. Nothing is thrown, nothing is mutated.
     */
    public function testTheOwnerPasses(): void
    {
        $this->ownershipValidator->assertOwnedBy(
            $this->proposalOwnedBy(self::OWNER_ID),
            self::OWNER_ID
        );

        $this->expectNotToPerformAssertions();
    }

    /**
     * A foreign customer is told the proposal does not exist — the type says so.
     */
    public function testAForeignCustomerIsRefusedWithNoSuchEntity(): void
    {
        $this->expectException(NoSuchEntityException::class);

        $this->ownershipValidator->assertOwnedBy(
            $this->proposalOwnedBy(self::OWNER_ID),
            self::ATTACKER_ID
        );
    }

    /**
     * THE ORACLE-CLOSURE TEST.
     *
     * "Not yours" and "does not exist" must be the same answer, down to the last character, or the id
     * space becomes enumerable. The expectation is not a literal here on purpose: it is whatever the
     * repository really says when a row is missing, so a future reword of either message breaks this
     * test instead of quietly reopening the oracle.
     */
    public function testAForeignProposalIsIndistinguishableFromOneThatDoesNotExist(): void
    {
        $this->assertSame(
            $this->messageOfAGenuineMiss(self::PROPOSAL_ID),
            $this->messageOfAForeignProposal(self::PROPOSAL_ID),
            'A foreign proposal and a nonexistent one must be byte-for-byte indistinguishable.'
        );
    }

    /**
     * The message the repository produces when the row genuinely is not there.
     *
     * Built from a real ProposalRepository on mocked plumbing: the point of this test is that the
     * string is not restated anywhere, so it cannot drift.
     */
    private function messageOfAGenuineMiss(int $proposalId): string
    {
        $unloaded = $this->createMock(Proposal::class);
        $unloaded->method('getEntityId')->willReturn(null);

        $proposalFactory = $this->createMock(ProposalFactory::class);
        $proposalFactory->method('create')->willReturn($unloaded);

        $repository = new ProposalRepository(
            $this->createMock(ProposalResource::class),
            $proposalFactory,
            $this->createMock(ProposalItemResource::class),
            $this->createMock(ProposalCollectionFactory::class),
            $this->createMock(ProposalItemCollectionFactory::class),
            $this->createMock(CollectionProcessorInterface::class),
            $this->createMock(ProposalSearchResultsInterfaceFactory::class),
            $this->createMock(CartRepositoryInterface::class)
        );

        try {
            $repository->get($proposalId);
        } catch (NoSuchEntityException $e) {
            return $e->getMessage();
        }

        self::fail('The repository was expected to refuse a proposal that does not exist.');
    }

    /**
     * The message the validator produces when the proposal exists but belongs to somebody else.
     */
    private function messageOfAForeignProposal(int $proposalId): string
    {
        $proposal = $this->proposalOwnedBy(self::OWNER_ID, $proposalId);

        try {
            $this->ownershipValidator->assertOwnedBy($proposal, self::ATTACKER_ID);
        } catch (NoSuchEntityException $e) {
            return $e->getMessage();
        }

        self::fail('The validator was expected to refuse a proposal owned by another customer.');
    }

    /**
     * A persisted proposal addressed to the given customer.
     */
    private function proposalOwnedBy(int $customerId, int $proposalId = self::PROPOSAL_ID): ProposalInterface
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getEntityId')->willReturn($proposalId);
        $proposal->method('getCustomerId')->willReturn($customerId);

        return $proposal;
    }
}
