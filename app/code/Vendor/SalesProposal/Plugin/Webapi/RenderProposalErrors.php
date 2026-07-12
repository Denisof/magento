<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Plugin\Webapi;

use Magento\Framework\App\State;
use Magento\Framework\Phrase;
use Magento\Framework\Webapi\ErrorProcessor;
use Magento\Framework\Webapi\Exception as WebapiException;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\Exception\ProposalException;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;
use Vendor\SalesProposalApi\Api\Exception\ProposalStateConflictException;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * Where a domain fact becomes an HTTP answer (ADR-011).
 *
 * The domain says what went wrong; the edge says what that means over HTTP. Domain exceptions carry a
 * stable error_code and know nothing about status codes, because the same services are called from
 * three worlds: REST wants 400/409, the storefront controller wants the translated message for
 * messageManager, and the CLI wants the message and the cause for a log. An exception that carried its
 * own HTTP status would force the other two consumers to unwrap it.
 *
 * So the mapping lives here, in an around-plugin on ErrorProcessor::maskException(), registered in the
 * webapi_rest and webapi_soap areas ONLY. The frontend area gets no plugin and keeps the raw domain
 * exception — which is exactly what the storefront controller wants.
 *
 * The 400/409 split is a real API commitment, not a formality: a client that gets 400 must not retry
 * (the request was wrong), and a client that gets 409 should re-read and retry (the request was fine
 * and the world had moved). Collapsing both into 400 tells an integrator to give up on a proposal that
 * was merely opened a second too early.
 *
 * WebapiException::getDetails() is what core surfaces as "parameters" in the REST error body, so
 * error_code reaches the client with no custom renderer. Core lets a WebapiException through
 * maskException() untouched, which is what makes this hook safe.
 *
 * A new domain exception without a line in MAPPING here would silently fall through to core's default
 * (400 for any LocalizedException). RenderProposalErrorsTest reflects over the whole Api\Exception
 * namespace and fails the build if one is missing, so the omission is caught at commit time, not by an
 * integrator.
 */
class RenderProposalErrors
{
    /**
     * HTTP 409. Magento's Webapi\Exception has no constant for it — the framework never needed one.
     */
    private const HTTP_CONFLICT = 409;

    /**
     * Every concrete domain exception, and the status it means. Order matters: most specific first.
     */
    private const MAPPING = [
        ProposalValidationException::class => WebapiException::HTTP_BAD_REQUEST,
        ProposalStateConflictException::class => self::HTTP_CONFLICT,
        InvalidTransitionException::class => self::HTTP_CONFLICT,
        ProposalLockedException::class => self::HTTP_CONFLICT,
    ];

    /**
     * @param State $appState
     */
    public function __construct(private State $appState)
    {
    }

    /**
     * Render a sales proposal exception as an HTTP answer; leave every other exception to core.
     *
     * @param ErrorProcessor $subject
     * @param callable $proceed
     * @param \Exception $exception
     * @return \Exception
     */
    public function aroundMaskException(
        ErrorProcessor $subject,
        callable $proceed,
        \Exception $exception
    ): \Exception {
        if (!$exception instanceof ProposalException) {
            return $proceed($exception);
        }

        $httpCode = $this->httpCodeOf($exception);
        if ($httpCode === null) {
            return $proceed($exception);
        }

        return new WebapiException(
            new Phrase($exception->getRawMessage(), $exception->getParameters()),
            $exception->getCode(),
            $httpCode,
            array_merge($exception->getParameters(), ['error_code' => $this->errorCodeOf($exception)]),
            '',
            null,
            // Core includes the trace in developer mode and withholds it otherwise; a domain exception
            // must not be the one kind that is harder to debug than everything else on the same API.
            $this->appState->getMode() === State::MODE_DEVELOPER ? $exception->getTraceAsString() : null
        );
    }

    /**
     * Get the status the given domain exception maps to, or null when it is not one we render.
     */
    private function httpCodeOf(ProposalException $exception): ?int
    {
        foreach (self::MAPPING as $class => $httpCode) {
            if ($exception instanceof $class) {
                return $httpCode;
            }
        }

        return null;
    }

    /**
     * Get the machine-readable code the client branches on.
     *
     * Validation and conflict exceptions carry their own; the state machine's and the guard's are
     * implicit in their type, and are named here so the vocabulary stays in ErrorCode.
     */
    private function errorCodeOf(ProposalException $exception): string
    {
        if (
            $exception instanceof ProposalValidationException
            || $exception instanceof ProposalStateConflictException
        ) {
            return $exception->getErrorCode();
        }

        if ($exception instanceof ProposalLockedException) {
            return ErrorCode::PROPOSAL_LOCKED;
        }

        return ErrorCode::INVALID_TRANSITION;
    }
}
