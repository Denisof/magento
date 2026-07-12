<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Support;

use Magento\Authorization\Model\UserContextInterface;

/**
 * A user context fixed at construction time: the authenticated identity, without a token to authenticate.
 *
 * The only thing an integration test cannot bring along for the ride is the token itself — there is no
 * HTTP request, no OAuth header and no session behind a PHPUnit process. So this stands in for exactly
 * one collaborator, the one the webapi framework would have populated from the token, and everything
 * downstream of it is real: the real ActorResolver reads it, the real ProposalManagement builds on that,
 * the real repository persists, and the real observer writes the audit line.
 *
 * Registered through the object manager under the preference UserContextInterface resolves to, so the
 * substitution happens where production DI does it, not by hand-wiring the class under test.
 */
class StaticUserContext implements UserContextInterface
{
    /**
     * @param int|null $userId Null models an unauthenticated caller.
     * @param int|null $userType One of the UserContextInterface::USER_TYPE_* constants.
     */
    public function __construct(
        private ?int $userId,
        private ?int $userType
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getUserId(): ?int
    {
        return $this->userId;
    }

    /**
     * @inheritDoc
     */
    public function getUserType(): ?int
    {
        return $this->userType;
    }
}
