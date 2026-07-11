<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model;

use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Fee;
use Vendor\SalesProposal\Model\Proposal;
use Vendor\SalesProposal\Model\ResourceModel\Proposal as ProposalResource;
use Vendor\SalesProposalApi\Api\Data\FeeInterface;
use Vendor\SalesProposalApi\Api\Data\FeeInterfaceFactory;

/**
 * Fee bridging is the model's single responsibility that is not a plain accessor: it is the one
 * place in the system where custom_fees JSON is decoded (ADR-002). These tests pin the round trip
 * and, above all, the corruption behavior — a bad row must stay readable.
 */
class ProposalTest extends TestCase
{
    /**
     * @var FeeInterfaceFactory&MockObject
     */
    private FeeInterfaceFactory $feeFactory;

    /**
     * @var int
     */
    private int $feesCreated = 0;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->feeFactory = $this->createMock(FeeInterfaceFactory::class);
        $this->feeFactory->method('create')->willReturnCallback(
            function (array $data): FeeInterface {
                $this->feesCreated++;

                return new Fee($data['label'], $data['amount'], $data['taxClassId']);
            }
        );
    }

    public function testSetFeesEncodesToJsonAndGetFeesDecodesItBack(): void
    {
        $proposal = $this->createProposal();
        $proposal->setFees([
            new Fee('Rush handling', 12.5, 2),
            new Fee('Pallet', 40.0, 3),
        ]);

        $encoded = $proposal->getData(Proposal::CUSTOM_FEES);
        self::assertIsString($encoded, 'Fees must be persisted as a JSON string, never as an object graph.');
        self::assertEquals(
            [
                ['label' => 'Rush handling', 'amount' => 12.5, 'tax_class_id' => 2],
                ['label' => 'Pallet', 'amount' => 40.0, 'tax_class_id' => 3],
            ],
            json_decode((string)$encoded, true),
            'The column must hold exactly the three fee fields, in the contract\'s field names.'
        );

        $reloaded = $this->createProposal([Proposal::CUSTOM_FEES => $encoded]);
        $fees = $reloaded->getFees();

        self::assertCount(2, $fees);
        self::assertContainsOnlyInstancesOf(FeeInterface::class, $fees);
        self::assertSame('Rush handling', $fees[0]->getLabel());
        self::assertSame(12.5, $fees[0]->getAmount());
        self::assertSame(2, $fees[0]->getTaxClassId());
        self::assertSame('Pallet', $fees[1]->getLabel());
        self::assertSame(40.0, $fees[1]->getAmount());
        self::assertSame(3, $fees[1]->getTaxClassId());
    }

    public function testSetFeesWithAnEmptyListClearsTheColumn(): void
    {
        $proposal = $this->createProposal([Proposal::CUSTOM_FEES => '[{"label":"x","amount":1,"tax_class_id":1}]']);
        $proposal->setFees([]);

        self::assertNull($proposal->getData(Proposal::CUSTOM_FEES));
        self::assertSame([], $proposal->getFees());
    }

    /**
     * A corrupt row must not make a proposal unreadable: hydration never throws, it degrades to no
     * fees and lets the validation layer be the one that rejects bad input.
     *
     * @dataProvider corruptFeeValueProvider
     */
    public function testCorruptCustomFeesValueYieldsNoFees(mixed $stored, string $case): void
    {
        $proposal = $this->createProposal([Proposal::CUSTOM_FEES => $stored]);

        self::assertSame([], $proposal->getFees(), $case . ' must decode to an empty fee list.');
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public function corruptFeeValueProvider(): array
    {
        return [
            'truncated json' => ['[{"label":"Rush","amount":1', 'A truncated JSON payload'],
            'not json at all' => ['this is not json', 'A non-JSON payload'],
            'json scalar' => ['"just a string"', 'A JSON scalar'],
            'json null' => ['null', 'A JSON null'],
            'empty string' => ['', 'An empty column'],
            'null column' => [null, 'A NULL column'],
        ];
    }

    public function testMalformedEntriesAreSkippedWhileValidOnesSurvive(): void
    {
        $proposal = $this->createProposal([
            Proposal::CUSTOM_FEES => '[{"label":"Good","amount":"7.25","tax_class_id":"4"},"garbage",{"amount":3}]',
        ]);

        $fees = $proposal->getFees();

        self::assertCount(2, $fees);
        self::assertSame('Good', $fees[0]->getLabel());
        self::assertSame(7.25, $fees[0]->getAmount());
        self::assertSame(4, $fees[0]->getTaxClassId());
        self::assertSame('', $fees[1]->getLabel());
        self::assertSame(3.0, $fees[1]->getAmount());
    }

    public function testFeesAreDecodedOnlyOncePerInstance(): void
    {
        $proposal = $this->createProposal([
            Proposal::CUSTOM_FEES => '[{"label":"Rush","amount":5,"tax_class_id":2}]',
        ]);

        $first = $proposal->getFees();
        $second = $proposal->getFees();

        self::assertSame($first, $second);
        self::assertSame(1, $this->feesCreated, 'The JSON column must be decoded exactly once.');
    }

    public function testItemsArePlainDataAndDefaultToAnEmptyList(): void
    {
        $proposal = $this->createProposal();

        self::assertSame([], $proposal->getItems());
    }

    public function testTypedAccessorsCastRawRowValues(): void
    {
        $proposal = $this->createProposal([
            'entity_id' => '17',
            'customer_id' => '5',
            'store_id' => '1',
            'grand_total' => '120.5000',
            'materialized_quote_id' => null,
        ]);

        self::assertSame(17, $proposal->getEntityId());
        self::assertSame(5, $proposal->getCustomerId());
        self::assertSame(1, $proposal->getStoreId());
        self::assertSame(120.5, $proposal->getGrandTotal());
        self::assertNull($proposal->getMaterializedQuoteId());
        self::assertNull($proposal->getOrderId());
    }

    /**
     * Build a proposal with a mocked framework context and a real JSON serializer.
     *
     * @param array<string, mixed> $data
     */
    private function createProposal(array $data = []): Proposal
    {
        $resource = $this->createMock(ProposalResource::class);
        $resource->method('getIdFieldName')->willReturn('entity_id');

        return new Proposal(
            $this->createMock(Context::class),
            $this->createMock(Registry::class),
            $this->createMock(ExtensionAttributesFactory::class),
            $this->createMock(AttributeValueFactory::class),
            new Json(),
            $this->feeFactory,
            $resource,
            null,
            $data
        );
    }
}
