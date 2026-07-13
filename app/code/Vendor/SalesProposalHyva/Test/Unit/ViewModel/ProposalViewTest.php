<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Test\Unit\ViewModel;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalQueryInterface;
use Vendor\SalesProposalHyva\ViewModel\CurrencyFormatter;
use Vendor\SalesProposalHyva\ViewModel\ProposalView;
use Vendor\SalesProposalHyva\ViewModel\StatusPresenter;

/**
 * The detail ViewModel is the one ownership-checked load: the session supplies the customer id, the
 * request only the proposal id, and getMine() answers a missing/foreign id identically as
 * NoSuchEntityException, which must reach the controller unswallowed. It also owns the ADR-012 total
 * label and tax/shipping note.
 */
class ProposalViewTest extends TestCase
{
    private const CUSTOMER_ID = 42;
    private const PROPOSAL_ID = 7;

    private CustomerSession&MockObject $customerSession;

    private ProposalQueryInterface&MockObject $proposalQuery;

    private RequestInterface&MockObject $request;

    private StatusPresenter&MockObject $statusPresenter;

    private CurrencyFormatter&MockObject $currencyFormatter;

    private ProposalView $viewModel;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->customerSession = $this->createMock(CustomerSession::class);
        $this->proposalQuery = $this->createMock(ProposalQueryInterface::class);
        $this->request = $this->createMock(RequestInterface::class);
        $this->statusPresenter = $this->createMock(StatusPresenter::class);
        $this->currencyFormatter = $this->createMock(CurrencyFormatter::class);

        $this->viewModel = new ProposalView(
            $this->customerSession,
            $this->proposalQuery,
            $this->request,
            $this->statusPresenter,
            $this->currencyFormatter
        );
    }

    /**
     * @return void
     */
    public function testLoadsWithTheSessionIdAndRequestProposalIdAndCachesTheResult(): void
    {
        $this->customerSession->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $this->request->method('getParam')->with('proposal_id')->willReturn((string) self::PROPOSAL_ID);

        $proposal = $this->createMock(ProposalInterface::class);
        $this->proposalQuery->expects(self::once())
            ->method('getMine')
            ->with(self::CUSTOMER_ID, self::PROPOSAL_ID)
            ->willReturn($proposal);

        self::assertSame($proposal, $this->viewModel->getProposal());
        self::assertSame($proposal, $this->viewModel->getProposal());
    }

    /**
     * @return void
     */
    public function testSurfacesNoSuchEntityForAForeignOrMissingProposal(): void
    {
        $this->customerSession->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $this->request->method('getParam')->willReturn((string) self::PROPOSAL_ID);

        $this->proposalQuery->method('getMine')->willThrowException(new NoSuchEntityException(__('nope')));

        $this->expectException(NoSuchEntityException::class);

        $this->viewModel->getProposal();
    }

    /**
     * @return void
     */
    public function testFormatsPricesInTheProposalCurrency(): void
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getCurrencyCode')->willReturn('EUR');
        $proposal->method('getGrandTotal')->willReturn(150.0);
        $this->primeLoadedProposal($proposal);

        $this->currencyFormatter->method('format')
            ->willReturnMap([
                [12.5, 'EUR', '€12.50'],
                [150.0, 'EUR', '€150.00'],
            ]);

        self::assertSame('€12.50', $this->viewModel->formatPrice(12.5));
        self::assertSame('€150.00', $this->viewModel->getFormattedGrandTotal());
    }

    /**
     * @return void
     */
    public function testTotalLabelDeclaresTaxAndShippingExcluded(): void
    {
        self::assertSame('Total (excl. tax & shipping)', (string) $this->viewModel->getTotalLabel());
    }

    /**
     * @return void
     */
    public function testTaxShippingNoteExplainsCheckoutAdditionAndPromisesNoPromotion(): void
    {
        $note = (string) $this->viewModel->getTaxShippingNote();

        self::assertStringContainsString('Tax and shipping are calculated at checkout', $note);
        self::assertStringContainsString('negotiated prices above do not change', $note);
        self::assertStringNotContainsStringIgnoringCase('free shipping', $note);
        self::assertStringNotContainsStringIgnoringCase('coupon', $note);
        self::assertStringNotContainsStringIgnoringCase('promotion', $note);
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: bool}>
     */
    public static function canEnableProvider(): array
    {
        return [
            'effectively open and not expired' => [ProposalInterface::STATUS_OPEN, false, true],
            'open in the column but expired in fact' => [ProposalInterface::STATUS_EXPIRED, true, false],
            'already activated' => [ProposalInterface::STATUS_ACTIVATED, false, false],
            'revoked' => [ProposalInterface::STATUS_REVOKED, false, false],
        ];
    }

    /**
     * The enable form gate follows the projected effective status and expiry, never getStatus():
     * only an effectively open, unexpired offer shows the button — and the gate is presentational,
     * the service re-decides on submit.
     *
     * @dataProvider canEnableProvider
     * @param string $effectiveStatus
     * @param bool $isExpired
     * @param bool $expected
     * @return void
     */
    public function testCanEnableFollowsTheEffectiveStatusAndExpiry(
        string $effectiveStatus,
        bool $isExpired,
        bool $expected
    ): void {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->expects(self::never())->method('getStatus');
        $this->primeLoadedProposal($proposal);

        $this->statusPresenter->method('getEffectiveStatus')->with($proposal)->willReturn($effectiveStatus);
        $this->statusPresenter->method('isExpired')->with($proposal)->willReturn($isExpired);

        self::assertSame($expected, $this->viewModel->canEnable());
    }

    /**
     * @return array<string, array{0: float, 1: string}>
     */
    public static function qtyProvider(): array
    {
        return [
            'whole' => [2.0, '2'],
            'fractional' => [1.5, '1.5'],
            'trailing zeros trimmed' => [3.2500, '3.25'],
        ];
    }

    /**
     * @dataProvider qtyProvider
     * @param float $qty
     * @param string $expected
     * @return void
     */
    public function testFormatsQuantityWithoutSpuriousZeros(float $qty, string $expected): void
    {
        self::assertSame($expected, $this->viewModel->formatQty($qty));
    }

    /**
     * @param ProposalInterface&MockObject $proposal
     * @return void
     */
    private function primeLoadedProposal(ProposalInterface&MockObject $proposal): void
    {
        $this->customerSession->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $this->request->method('getParam')->willReturn((string) self::PROPOSAL_ID);
        $this->proposalQuery->method('getMine')->willReturn($proposal);
    }
}
