<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Plugin\Webapi;

use Magento\Framework\App\State;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Webapi\ErrorProcessor;
use Magento\Framework\Webapi\Exception as WebapiException;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Plugin\Webapi\RenderProposalErrors;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\Exception\ProposalException;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;
use Vendor\SalesProposalApi\Api\Exception\ProposalStateConflictException;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * The edge of the module: where a domain fact becomes an HTTP answer (ADR-011).
 *
 * The leak-guard test at the bottom is the important one. The mapping lives away from the exceptions it
 * maps, so a new domain exception would silently fall through to core's default — a 409 conflict
 * rendered as a 400, telling an integrator its request was malformed when it had merely lost a race.
 * Reflecting over the whole Api\Exception namespace turns that omission into a failing build.
 */
class RenderProposalErrorsTest extends TestCase
{
    private const HTTP_CONFLICT = 409;

    /**
     * The plugin as it runs in the wild: a production-mode store, where nothing may leak.
     */
    private RenderProposalErrors $plugin;

    private ErrorProcessor $subject;

    protected function setUp(): void
    {
        $this->plugin = $this->pluginInMode(State::MODE_PRODUCTION);
        $this->subject = $this->createMock(ErrorProcessor::class);
    }

    /**
     * Each domain exception becomes its status, with its machine-readable code in the details — which
     * core surfaces as "parameters" in the REST body, so no custom renderer is needed.
     *
     * @dataProvider domainExceptionProvider
     */
    public function testEachDomainExceptionMapsToItsStatusAndErrorCode(
        \Exception $exception,
        int $expectedHttpCode,
        string $expectedErrorCode
    ): void {
        $masked = $this->plugin->aroundMaskException(
            $this->subject,
            static fn(\Exception $e): \Exception => self::fail('The domain exception must not reach core.'),
            $exception
        );

        self::assertInstanceOf(WebapiException::class, $masked);
        self::assertSame($expectedHttpCode, $masked->getHttpCode());
        self::assertArrayHasKey('error_code', $masked->getDetails());
        self::assertSame($expectedErrorCode, $masked->getDetails()['error_code']);
    }

    /**
     * @return array<string, array{\Exception, int, string}>
     */
    public static function domainExceptionProvider(): array
    {
        return [
            'validation is bad input' => [
                new ProposalValidationException(
                    __('No product with SKU "%1" exists.', 'GHOST'),
                    ErrorCode::SKU_NOT_FOUND
                ),
                WebapiException::HTTP_BAD_REQUEST,
                ErrorCode::SKU_NOT_FOUND,
            ],
            'a state conflict is not bad input' => [
                new ProposalStateConflictException(
                    __('The proposal is open, not a draft.'),
                    ErrorCode::PROPOSAL_NOT_DRAFT
                ),
                self::HTTP_CONFLICT,
                ErrorCode::PROPOSAL_NOT_DRAFT,
            ],
            'an illegal transition is a conflict' => [
                new InvalidTransitionException(__('A sales proposal cannot move from "open" to "open".')),
                self::HTTP_CONFLICT,
                ErrorCode::INVALID_TRANSITION,
            ],
            'a locked cart is a conflict' => [
                new ProposalLockedException(__('This cart is fixed and cannot be changed.')),
                self::HTTP_CONFLICT,
                ErrorCode::PROPOSAL_LOCKED,
            ],
        ];
    }

    /**
     * The translated message survives the mapping, placeholders and all: the code is for the machine,
     * the message is for the human, and neither replaces the other.
     */
    public function testTheTranslatedMessageSurvivesTheMapping(): void
    {
        $masked = $this->plugin->aroundMaskException(
            $this->subject,
            static fn(\Exception $e): \Exception => $e,
            new ProposalValidationException(
                __('No product with SKU "%1" exists.', 'GHOST'),
                ErrorCode::SKU_NOT_FOUND
            )
        );

        self::assertStringContainsString('GHOST', $masked->getMessage());
    }

    /**
     * A domain exception must be exactly as debuggable as any other exception on the same API — no more,
     * and no less.
     *
     * Core's own maskException() attaches the stack trace in developer mode and withholds it everywhere
     * else. Rendering our exceptions ourselves means opting out of that rule unless we restate it: get it
     * wrong one way and a proposal validation failure is the single endpoint on the whole REST surface
     * that hands an anonymous caller a stack trace; get it wrong the other way and it is the single one
     * an integrator cannot debug in developer mode.
     *
     * @dataProvider applicationModeProvider
     */
    public function testTheStackTraceIsCarriedInDeveloperModeAndWithheldOtherwise(
        string $mode,
        bool $expectsStackTrace
    ): void {
        $exception = new ProposalValidationException(
            __('No product with SKU "%1" exists.', 'GHOST'),
            ErrorCode::SKU_NOT_FOUND
        );

        $masked = $this->pluginInMode($mode)->aroundMaskException(
            $this->subject,
            static fn(\Exception $e): \Exception => self::fail('The domain exception must not reach core.'),
            $exception
        );

        self::assertInstanceOf(WebapiException::class, $masked);

        if (!$expectsStackTrace) {
            self::assertNull(
                $masked->getStackTrace(),
                sprintf('A stack trace must never leave the server in "%s" mode.', $mode)
            );

            return;
        }

        self::assertSame(
            $exception->getTraceAsString(),
            $masked->getStackTrace(),
            'In developer mode the trace of the original domain exception must survive the mapping.'
        );
    }

    /**
     * Developer mode is the ONLY mode that sees a trace: default mode is what an un-configured production
     * store actually runs in, so treating it like developer mode would leak on the majority of installs.
     *
     * @return array<string, array{string, bool}>
     */
    public static function applicationModeProvider(): array
    {
        return [
            'developer mode debugs' => [State::MODE_DEVELOPER, true],
            'production mode does not leak' => [State::MODE_PRODUCTION, false],
            'default mode does not leak either' => [State::MODE_DEFAULT, false],
        ];
    }

    /**
     * Everything that is not ours is core's business, untouched.
     *
     * @dataProvider foreignExceptionProvider
     */
    public function testAForeignExceptionIsPassedThroughToCore(\Exception $exception): void
    {
        $proceeded = false;

        $masked = $this->plugin->aroundMaskException(
            $this->subject,
            static function (\Exception $e) use (&$proceeded): \Exception {
                $proceeded = true;

                return $e;
            },
            $exception
        );

        self::assertTrue($proceeded, 'A foreign exception must be left to core.');
        self::assertSame($exception, $masked);
    }

    /**
     * @return array<string, array{\Exception}>
     */
    public static function foreignExceptionProvider(): array
    {
        return [
            'a core 404' => [new NoSuchEntityException(__('No such entity.'))],
            'a plain runtime failure' => [new \RuntimeException('the database is on fire')],
        ];
    }

    /**
     * LEAK GUARD (ADR-011): every concrete domain exception must have a mapping.
     *
     * Without this, adding a fifth exception type next year and forgetting the plugin would quietly
     * ship it as a 400 — and nothing else in the suite would notice. Here it fails the build instead.
     *
     * @dataProvider concreteDomainExceptionProvider
     */
    public function testEveryDomainExceptionHasAMapping(string $class): void
    {
        $exception = $this->instantiate($class);

        $masked = $this->plugin->aroundMaskException(
            $this->subject,
            static fn(\Exception $e): \Exception => self::fail(
                sprintf(
                    '%s has no mapping in RenderProposalErrors: it would silently become a 400 (ADR-011).',
                    $e::class
                )
            ),
            $exception
        );

        self::assertInstanceOf(WebapiException::class, $masked);
        self::assertArrayHasKey('error_code', $masked->getDetails());
        self::assertNotSame('', $masked->getDetails()['error_code']);
    }

    /**
     * Every concrete subclass of ProposalException that lives in the Api\Exception namespace.
     *
     * Discovered by scanning the directory rather than by listing them here, because a list is exactly
     * the thing someone forgets to update.
     *
     * @return array<string, array{string}>
     */
    public static function concreteDomainExceptionProvider(): array
    {
        $directory = dirname((string)(new \ReflectionClass(ProposalException::class))->getFileName());

        $classes = [];
        foreach ((array)glob($directory . '/*.php') as $file) {
            $class = ProposalException::class;
            $candidate = substr($class, 0, (int)strrpos($class, '\\') + 1)
                . basename((string)$file, '.php');

            if (!class_exists($candidate) || $candidate === ProposalException::class) {
                continue;
            }

            $reflection = new \ReflectionClass($candidate);
            if ($reflection->isAbstract() || !$reflection->isSubclassOf(ProposalException::class)) {
                continue;
            }

            $classes[$candidate] = [$candidate];
        }

        self::assertNotEmpty($classes, 'No domain exceptions were discovered: the guard is not guarding.');

        return $classes;
    }

    /**
     * Build the plugin as it behaves on a store running in the given application mode.
     */
    private function pluginInMode(string $mode): RenderProposalErrors
    {
        $appState = $this->createMock(State::class);
        $appState->method('getMode')->willReturn($mode);

        return new RenderProposalErrors($appState);
    }

    /**
     * Build a domain exception whatever its constructor shape: some carry an error code, some do not.
     */
    private function instantiate(string $class): ProposalException
    {
        $constructor = (new \ReflectionClass($class))->getConstructor();
        $needsErrorCode = $constructor !== null
            && count($constructor->getParameters()) > 1
            && ($constructor->getParameters()[1]->getType() instanceof \ReflectionNamedType)
            && $constructor->getParameters()[1]->getType()->getName() === 'string';

        return $needsErrorCode
            ? new $class(__('A domain failure.'), 'some_error_code')
            : new $class(__('A domain failure.'));
    }
}
