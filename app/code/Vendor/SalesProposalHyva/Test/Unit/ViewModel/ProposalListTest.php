<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Test\Unit\ViewModel;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\UrlInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface;
use Vendor\SalesProposalApi\Api\ProposalQueryInterface;
use Vendor\SalesProposalHyva\ViewModel\CurrencyFormatter;
use Vendor\SalesProposalHyva\ViewModel\ProposalList;
use Vendor\SalesProposalHyva\ViewModel\StatusPresenter;

/**
 * The list is scoped by construction: the customer id comes from the session, never the request, and is
 * the id passed to listMine(). The ViewModel resolves the page once and degrades to an empty list rather
 * than fatal on a lookup failure.
 */
class ProposalListTest extends TestCase
{
    private const CUSTOMER_ID = 42;

    private CustomerSession&MockObject $customerSession;

    private ProposalQueryInterface&MockObject $proposalQuery;

    private SearchCriteriaBuilder&MockObject $searchCriteriaBuilder;

    private StatusPresenter&MockObject $statusPresenter;

    private CurrencyFormatter&MockObject $currencyFormatter;

    private UrlInterface&MockObject $url;

    private LoggerInterface&MockObject $logger;

    private ProposalList $viewModel;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->customerSession = $this->createMock(CustomerSession::class);
        $this->proposalQuery = $this->createMock(ProposalQueryInterface::class);
        $this->searchCriteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);
        $this->statusPresenter = $this->createMock(StatusPresenter::class);
        $this->currencyFormatter = $this->createMock(CurrencyFormatter::class);
        $this->url = $this->createMock(UrlInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->viewModel = new ProposalList(
            $this->customerSession,
            $this->proposalQuery,
            $this->searchCriteriaBuilder,
            $this->statusPresenter,
            $this->currencyFormatter,
            $this->url,
            $this->logger
        );
    }

    /**
     * @return void
     */
    public function testPassesTheSessionCustomerIdToListMineAndReturnsItsItems(): void
    {
        $this->customerSession->method('getCustomerId')->willReturn(self::CUSTOMER_ID);

        $criteria = $this->createMock(SearchCriteriaInterface::class);
        $this->searchCriteriaBuilder->method('create')->willReturn($criteria);

        $proposal = $this->createMock(ProposalInterface::class);
        $results = $this->createMock(ProposalSearchResultsInterface::class);
        $results->method('getItems')->willReturn([$proposal]);

        $this->proposalQuery->expects(self::once())
            ->method('listMine')
            ->with(self::CUSTOMER_ID, $criteria)
            ->willReturn($results);

        self::assertSame([$proposal], $this->viewModel->getProposals());
        self::assertTrue($this->viewModel->hasProposals());
    }

    /**
     * @return void
     */
    public function testResolvesThePageOnlyOncePerRequest(): void
    {
        $this->customerSession->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $this->searchCriteriaBuilder->method('create')
            ->willReturn($this->createMock(SearchCriteriaInterface::class));

        $results = $this->createMock(ProposalSearchResultsInterface::class);
        $results->method('getItems')->willReturn([]);

        $this->proposalQuery->expects(self::once())->method('listMine')->willReturn($results);

        $this->viewModel->getProposals();
        $this->viewModel->getProposals();

        self::assertFalse($this->viewModel->hasProposals());
    }

    /**
     * @return void
     */
    public function testNeverQueriesWithoutAnAuthenticatedCustomer(): void
    {
        $this->customerSession->method('getCustomerId')->willReturn(null);
        $this->proposalQuery->expects(self::never())->method('listMine');

        self::assertSame([], $this->viewModel->getProposals());
    }

    /**
     * @return void
     */
    public function testDegradesToEmptyAndLogsWhenTheQueryFails(): void
    {
        $this->customerSession->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $this->searchCriteriaBuilder->method('create')
            ->willReturn($this->createMock(SearchCriteriaInterface::class));

        $this->proposalQuery->method('listMine')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects(self::once())->method('error');

        self::assertSame([], $this->viewModel->getProposals());
    }

    /**
     * @return void
     */
    public function testBuildsTheDetailUrlWithTheProposalId(): void
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getEntityId')->willReturn(7);

        $this->url->expects(self::once())
            ->method('getUrl')
            ->with('salesproposal/proposal/view', ['proposal_id' => 7])
            ->willReturn('http://example.test/salesproposal/proposal/view/proposal_id/7/');

        self::assertSame(
            'http://example.test/salesproposal/proposal/view/proposal_id/7/',
            $this->viewModel->getViewUrl($proposal)
        );
    }

    /**
     * @return void
     */
    public function testDelegatesPresentationToTheSharedHelpers(): void
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getGrandTotal')->willReturn(99.0);
        $proposal->method('getCurrencyCode')->willReturn('USD');

        $this->statusPresenter->method('getBadgeClasses')->with($proposal)->willReturn('badge-classes');
        $this->currencyFormatter->method('format')->with(99.0, 'USD')->willReturn('$99.00');

        self::assertSame('badge-classes', $this->viewModel->getStatusBadgeClasses($proposal));
        self::assertSame('$99.00', $this->viewModel->getFormattedGrandTotal($proposal));
    }
}
