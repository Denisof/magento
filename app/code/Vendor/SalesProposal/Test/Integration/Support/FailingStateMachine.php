<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Support;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Vendor\SalesProposal\Model\Expiry\ExpiryChecker;
use Vendor\SalesProposal\Model\Proposal\StateMachine;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The real state machine, with one nominated proposal rigged to fail persistence.
 *
 * The sweep's "one bad row never aborts it" guarantee (story 009) needs a row that genuinely cannot be
 * transitioned. There is no way to manufacture one from the database side: the candidate query selects
 * status = 'open', so a corrupt status simply removes the row from the candidate set instead of failing
 * inside it, and every other column of a row the domain itself wrote is by definition saveable.
 *
 * So the failure is injected at the one seam the cron actually depends on. Everything else stays real:
 * the other candidates go through parent::transition() — the real matrix, the real repository, the real
 * database, the real event dispatch — and the assertion is about what the cron does when one of them
 * throws.
 */
class FailingStateMachine extends StateMachine
{
    /**
     * The proposal whose transition will fail; 0 means none.
     */
    private int $failingProposalId;

    /**
     * @param ProposalRepositoryInterface $proposalRepository
     * @param ManagerInterface $eventManager
     * @param DateTime $dateTime
     * @param ExpiryChecker $expiryChecker
     * @param int $failingProposalId
     */
    public function __construct(
        ProposalRepositoryInterface $proposalRepository,
        ManagerInterface $eventManager,
        DateTime $dateTime,
        ExpiryChecker $expiryChecker,
        int $failingProposalId = 0
    ) {
        parent::__construct($proposalRepository, $eventManager, $dateTime, $expiryChecker);

        $this->failingProposalId = $failingProposalId;
    }

    /**
     * Fail for the nominated proposal exactly as a persistence failure would, and behave normally
     * for every other one.
     *
     * @throws CouldNotSaveException
     */
    public function transition(
        ProposalInterface $proposal,
        string $target,
        TransitionContext $context
    ): ProposalInterface {
        if ((int)$proposal->getEntityId() === $this->failingProposalId) {
            throw new CouldNotSaveException(
                __('The sales proposal could not be saved.'),
                new \RuntimeException('Simulated storage failure')
            );
        }

        return parent::transition($proposal, $target, $context);
    }
}
