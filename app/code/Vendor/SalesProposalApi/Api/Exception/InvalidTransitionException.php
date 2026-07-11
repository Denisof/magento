<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api\Exception;

/**
 * Thrown when a proposal is asked to move to a status its current status does not allow.
 *
 * Raised by the domain state machine, the sole writer of the status field.
 *
 * @api
 */
class InvalidTransitionException extends ProposalException
{
}
