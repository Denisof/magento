<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api\Exception;

use Magento\Framework\Phrase;

/**
 * Thrown when the request was perfectly well-formed and the world was simply in the wrong state.
 *
 * The distinction from ProposalValidationException is not cosmetic: it is the difference a client
 * needs between "you sent nonsense — do not retry" (400) and "you lost a race — re-read and retry"
 * (409). Adding an item to a proposal a colleague opened a second earlier is the archetype: the
 * payload is fine, the SKUs exist, the prices are sane, and the proposal is simply no longer a draft.
 *
 * The HTTP status itself is decided at the edge, never here (ADR-011).
 *
 * @api
 */
class ProposalStateConflictException extends ProposalException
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
     * Get the machine-readable reason the operation conflicted with the proposal's state.
     */
    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}
