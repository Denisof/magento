<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api\Exception;

use Magento\Framework\Phrase;

/**
 * Thrown when input rejected by the domain must be reported back to a caller that has to branch on
 * the reason rather than on the message.
 *
 * The message is a translated phrase for humans; the error code is a stable machine-readable token
 * (for instance "terms_not_accepted") that REST clients and callers switch on.
 *
 * @api
 */
class ProposalValidationException extends ProposalException
{
    /**
     * @var string
     */
    private string $errorCode;

    /**
     * @param Phrase $phrase Human-readable, translated reason.
     * @param string $errorCode Stable machine-readable reason, snake_case.
     * @param \Exception|null $cause Original exception, always chained when there is one.
     * @param int $code
     */
    public function __construct(Phrase $phrase, string $errorCode, ?\Exception $cause = null, int $code = 0)
    {
        $this->errorCode = $errorCode;

        parent::__construct($phrase, $cause, $code);
    }

    /**
     * Get the machine-readable reason the input was rejected.
     */
    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}
