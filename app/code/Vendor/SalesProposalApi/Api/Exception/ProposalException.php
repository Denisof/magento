<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api\Exception;

use Magento\Framework\Exception\LocalizedException;

/**
 * Base type of every exception the sales proposal domain throws.
 *
 * It stays inside the LocalizedException family on purpose: proposal exceptions surface through
 * core Magento methods this domain plugs into, whose contracts declare @throws LocalizedException.
 * Catching this type catches the whole domain and nothing else.
 *
 * @api
 */
class ProposalException extends LocalizedException
{
}
