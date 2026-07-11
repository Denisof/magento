<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api\Exception;

/**
 * Thrown when a mutation is attempted on a materialized quote that the cart lock guard refuses.
 *
 * It is thrown from inside core Magento methods this domain plugs into, which is why it must stay
 * in the LocalizedException family: those methods declare @throws LocalizedException, and an
 * exception outside that family would break their contract and escape their callers' handling.
 *
 * @api
 */
class ProposalLockedException extends ProposalException
{
}
