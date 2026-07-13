<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Plugin\Webapi;

use Magento\Framework\Phrase;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Framework\Webapi\Rest\Request as RestRequest;
use Magento\Webapi\Controller\Rest\RequestValidator;
use Magento\Webapi\Controller\Rest\Router;
use Magento\Webapi\Controller\Rest\Router\Route;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Backpressure\ThrottleResponder;
use Vendor\SalesProposal\Model\Backpressure\WebapiRequestTypeExtractor;
use Vendor\SalesProposal\Plugin\Webapi\AddRetryAfterHeader;

/**
 * The only lifecycle point that sees the 429. It reacts exactly when the throttled route is ours, and
 * otherwise gets out of the way — and it always rethrows the exception unchanged.
 */
class AddRetryAfterHeaderTest extends TestCase
{
    /**
     * @var Router&MockObject
     */
    private Router $router;

    /**
     * @var RestRequest&MockObject
     */
    private RestRequest $request;

    /**
     * @var WebapiRequestTypeExtractor&MockObject
     */
    private WebapiRequestTypeExtractor $extractor;

    /**
     * @var ThrottleResponder&MockObject
     */
    private ThrottleResponder $responder;

    /**
     * @var RequestValidator&MockObject
     */
    private RequestValidator $subject;

    private AddRetryAfterHeader $plugin;

    protected function setUp(): void
    {
        $this->router = $this->createMock(Router::class);
        $this->request = $this->createMock(RestRequest::class);
        $this->extractor = $this->createMock(WebapiRequestTypeExtractor::class);
        $this->responder = $this->createMock(ThrottleResponder::class);
        $this->subject = $this->createMock(RequestValidator::class);

        $this->plugin = new AddRetryAfterHeader(
            $this->router,
            $this->request,
            $this->extractor,
            $this->responder
        );
    }

    /**
     * A 429 on a module route triggers the header + audit, and the exception is rethrown unchanged.
     */
    public function testModule429TriggersTheResponderAndRethrows(): void
    {
        $this->routeResolvesTo('proposal-create');
        $exception = $this->tooManyRequests();

        $this->responder->expects(self::once())
            ->method('onThrottled')
            ->with('proposal-create', '/path');

        $this->expectExceptionObject($exception);
        $this->plugin->aroundValidate($this->subject, static function () use ($exception): void {
            throw $exception;
        });
    }

    /**
     * A 429 on a NON-module route (extractor returns null) is rethrown with no header and no audit —
     * a core quote-order 429 must not be annotated by this module.
     */
    public function testForeign429IsRethrownUntouched(): void
    {
        $this->routeResolvesTo(null);
        $exception = $this->tooManyRequests();

        $this->responder->expects(self::never())->method('onThrottled');

        $this->expectExceptionObject($exception);
        $this->plugin->aroundValidate($this->subject, static function () use ($exception): void {
            throw $exception;
        });
    }

    /**
     * A non-429 Webapi failure is not ours to touch: rethrown, no route re-match, no responder.
     */
    public function testNon429IsRethrownWithoutReMatching(): void
    {
        $this->router->expects(self::never())->method('match');
        $this->responder->expects(self::never())->method('onThrottled');
        $exception = new WebapiException(new Phrase('Bad Request'), 0, WebapiException::HTTP_BAD_REQUEST);

        $this->expectExceptionObject($exception);
        $this->plugin->aroundValidate($this->subject, static function () use ($exception): void {
            throw $exception;
        });
    }

    /**
     * The happy path is entirely transparent: proceed runs, nothing is thrown, the responder is idle.
     */
    public function testSuccessfulValidationIsTransparent(): void
    {
        $this->responder->expects(self::never())->method('onThrottled');
        $ran = false;

        $this->plugin->aroundValidate($this->subject, static function () use (&$ran): void {
            $ran = true;
        });

        self::assertTrue($ran);
    }

    /**
     * A failed route re-match must not degrade the 429: no responder, original exception rethrown.
     */
    public function testAFailedReMatchStillRethrowsThe429(): void
    {
        $this->router->method('match')->willThrowException(new \RuntimeException('no route'));
        $this->responder->expects(self::never())->method('onThrottled');
        $exception = $this->tooManyRequests();

        $this->expectExceptionObject($exception);
        $this->plugin->aroundValidate($this->subject, static function () use ($exception): void {
            throw $exception;
        });
    }

    private function routeResolvesTo(?string $typeId): void
    {
        $route = $this->createMock(Route::class);
        $route->method('getServiceClass')->willReturn('Svc');
        $route->method('getServiceMethod')->willReturn('method');
        $route->method('getRoutePath')->willReturn('/path');
        $this->router->method('match')->with($this->request)->willReturn($route);
        $this->extractor->method('extract')->willReturn($typeId);
    }

    private function tooManyRequests(): WebapiException
    {
        return new WebapiException(
            new Phrase('Too Many Requests'),
            0,
            WebapiException::HTTP_TOO_MANY_REQUESTS
        );
    }
}
