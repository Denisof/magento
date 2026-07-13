<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Plugin\Webapi;

use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Webapi\Controller\Rest\RequestValidator;
use Magento\Webapi\Controller\Rest\Router;
use Vendor\SalesProposal\Model\Backpressure\ThrottleResponder;
use Vendor\SalesProposal\Model\Backpressure\WebapiRequestTypeExtractor;

/**
 * The only lifecycle point that sees the 429, and therefore the only place Retry-After and the
 * throttle audit can be attached.
 *
 * Core throws the rate-limit 429 inside RequestValidator's private checkBackpressure(), before the
 * controller dispatches — so no service runs and no header or audit can be added downstream. The
 * private method is not interceptable; the public validate() that calls it is. This around-plugin,
 * registered in the webapi_rest area only, catches that 429 and, only when the throttled route is one
 * of ours, delegates the two reactions to ThrottleResponder in a single line. It never mutates the
 * subject and always rethrows the exception unchanged.
 *
 * "Ours" is decided by re-matching the current route through the same Router the validator used and
 * asking the extractor: a non-null typeId means this module. A core 429 (e.g. quote-order) re-matches
 * to null and is rethrown with no header — the same plugin, the opposite outcome.
 */
class AddRetryAfterHeader
{
    /**
     * @param Router $router
     * @param \Magento\Framework\Webapi\Rest\Request $request
     * @param WebapiRequestTypeExtractor $extractor
     * @param ThrottleResponder $responder
     */
    public function __construct(
        private readonly Router $router,
        private readonly \Magento\Framework\Webapi\Rest\Request $request,
        private readonly WebapiRequestTypeExtractor $extractor,
        private readonly ThrottleResponder $responder
    ) {
    }

    /**
     * Annotate a rate-limit 429 for a module route; leave every other outcome untouched.
     *
     * @param RequestValidator $subject
     * @param callable $proceed
     * @return void
     * @throws WebapiException
     */
    public function aroundValidate(RequestValidator $subject, callable $proceed): void
    {
        try {
            $proceed();
        } catch (WebapiException $e) {
            if ($e->getHttpCode() === WebapiException::HTTP_TOO_MANY_REQUESTS) {
                $match = $this->matchModuleRoute();
                if ($match !== null) {
                    [$typeId, $endpoint] = $match;
                    $this->responder->onThrottled($typeId, $endpoint);
                }
            }

            throw $e;
        }
    }

    /**
     * The module typeId and route path of the current route, or null when the route is not this module's.
     *
     * Never throws: a failed re-match degrades to null (no header, no audit), never to a masked 429. The
     * route path is carried alongside the typeId so the audit line can record which endpoint was
     * throttled (ddd-02's `what.endpoint`), not just which bucket.
     *
     * @return array{0: string, 1: string}|null
     */
    private function matchModuleRoute(): ?array
    {
        try {
            $route = $this->router->match($this->request);
            $endpoint = $route->getRoutePath();
            $typeId = $this->extractor->extract(
                $route->getServiceClass(),
                $route->getServiceMethod(),
                $endpoint
            );

            return $typeId !== null ? [$typeId, $endpoint] : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
