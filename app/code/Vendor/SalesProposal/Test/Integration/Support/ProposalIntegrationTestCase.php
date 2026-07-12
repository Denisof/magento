<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Support;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Event\Config\Data as EventConfigData;
use Magento\Framework\Event\ObserverInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\ObjectManager;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Logger\AuditHandler;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterfaceFactory;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Shared harness for the lifecycle integration tests: fixtures, raw column reads, real observers.
 *
 * Three capabilities the bolt-003 tests need and a mock could never give them:
 *
 * - **raw column reads** — an assertion about persistence must look at the table, never at the object
 *   that claims to have been persisted;
 * - **real observer registration** — a spy is merged into the framework's own event configuration and
 *   registered as a shared instance, so it is invoked by Magento's real event manager and invoker,
 *   alongside the module's real AuditTrailObserver. Nothing about the dispatch path is simulated;
 * - **audit log custody** — the audit trail is a file on disk, and file writes are not rolled back by
 *   database isolation. Every test snapshots the file and restores it afterwards, so the suite is
 *   repeatable and a developer's local audit log is never left with test lines in it.
 *
 * ObjectManager use is the integration-test bootstrap exception to the constructor-injection rule.
 *
 * Every property is nullable on purpose: the framework nulls out test-case properties once the suite
 * ends (TestFramework\Workaround\Cleanup\TestCaseProperties), which is a TypeError on a non-nullable
 * typed property.
 */
abstract class ProposalIntegrationTestCase extends TestCase
{
    /**
     * Where the audit trail lands. Magento's log handlers resolve their path against BP, not against
     * the integration sandbox's DirectoryList, so this is the real project var/log — which is exactly
     * why the file is snapshotted and restored around every test.
     */
    protected const AUDIT_LOG_PATH = BP . '/var/log/sales_proposal_audit.log';

    /**
     * Customer id of every fixture proposal; arbitrary, and deliberately not a real customer — the
     * aggregate holds customer_id as a plain column with no foreign key into core (ADR-002).
     */
    protected const CUSTOMER_ID = 9101;

    protected ?ObjectManager $objectManager = null;

    protected ?ResourceConnection $resource = null;

    protected ?AdapterInterface $connection = null;

    /**
     * Writes fixtures through a repository of its own, so a fixture write never warms the identity map
     * of the instance under test.
     */
    private ?ProposalRepositoryInterface $fixtureRepository = null;

    private ?ProposalInterfaceFactory $proposalFactory = null;

    private ?ProposalItemInterfaceFactory $itemFactory = null;

    /**
     * Content of the audit log as it was before this test ran; null when the file did not exist.
     */
    private ?string $auditLogSnapshot = null;

    /**
     * Whether the audit log existed before this test ran.
     */
    private ?bool $auditLogExisted = null;

    /**
     * Permission bits of the audit log before this test ran, so the fail-soft test's chmod is undone
     * exactly rather than approximately.
     */
    private ?int $auditLogMode = null;

    /**
     * Where an audit failure gets reported.
     *
     * Not BP-relative, unlike the audit file: the test framework rebuilds the operational logger with
     * its handlers pointed at the integration sandbox (TestFramework\Application::initLogger()), and
     * Handler\System routes any record carrying an 'exception' in its context to Handler\Exception. So
     * the operational channel of a test run lives in the sandbox, and this is resolved from the
     * application's own DirectoryList rather than guessed.
     */
    private ?string $exceptionLogPath = null;

    /**
     * Byte length of the exception log before this test ran.
     */
    private ?int $exceptionLogOffset = null;

    /**
     * Spy observers registered as shared instances, to be unregistered afterwards.
     *
     * @var string[]|null
     */
    private ?array $registeredObservers = null;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
        $this->resource = $this->objectManager->get(ResourceConnection::class);
        $this->connection = $this->resource->getConnection();
        $this->fixtureRepository = $this->objectManager->create(ProposalRepositoryInterface::class);
        $this->proposalFactory = $this->objectManager->get(ProposalInterfaceFactory::class);
        $this->itemFactory = $this->objectManager->get(ProposalItemInterfaceFactory::class);
        $this->registeredObservers = [];

        $this->closeAuditLogStream();
        $this->auditLogExisted = file_exists(self::AUDIT_LOG_PATH);
        $this->auditLogSnapshot = $this->auditLogExisted
            ? (string)file_get_contents(self::AUDIT_LOG_PATH)
            : null;
        $this->auditLogMode = $this->auditLogExisted
            ? (fileperms(self::AUDIT_LOG_PATH) & 0777)
            : null;
        $this->exceptionLogPath = $this->objectManager->get(DirectoryList::class)
            ->getPath(DirectoryList::LOG) . '/exception.log';
        $this->exceptionLogOffset = file_exists($this->exceptionLogPath)
            ? (int)filesize($this->exceptionLogPath)
            : 0;
    }

    /**
     * @inheritDoc
     */
    protected function tearDown(): void
    {
        $this->closeAuditLogStream();

        // Restore the audit file byte for byte, and bit for bit. Database isolation rolls the rows back;
        // nothing rolls a log file back, so the test has to — content, and the permissions the fail-soft
        // test took away.
        if (file_exists(self::AUDIT_LOG_PATH) && !is_writable(self::AUDIT_LOG_PATH)) {
            chmod(self::AUDIT_LOG_PATH, 0664);
        }

        if ($this->auditLogExisted === true) {
            file_put_contents(self::AUDIT_LOG_PATH, (string)$this->auditLogSnapshot);
            chmod(self::AUDIT_LOG_PATH, (int)$this->auditLogMode);
        } elseif (file_exists(self::AUDIT_LOG_PATH)) {
            unlink(self::AUDIT_LOG_PATH);
        }

        foreach ($this->registeredObservers ?? [] as $observerClass) {
            $this->objectManager->removeSharedInstance($observerClass);
        }
    }

    /**
     * Subscribe a real observer instance to a real event, for the duration of this test.
     *
     * Two moves, both on the framework's own machinery: the class is merged into the event
     * configuration Magento\Framework\Event\Config reads, and the instance is registered as the shared
     * instance the invoker's ObserverFactory will resolve for that class. The dispatch path is
     * therefore entirely real — Manager, Invoker, ObserverFactory — and the module's own
     * AuditTrailObserver keeps firing alongside the spy.
     *
     * The merge is in-memory only and the object manager is rebuilt between tests
     * (@magentoAppIsolation enabled), so nothing leaks into the next test or into the config cache.
     *
     * @param string[] $eventNames
     */
    protected function registerObserver(array $eventNames, ObserverInterface $observer): void
    {
        $observerClass = get_class($observer);
        $observerName = 'testSpy' . substr(md5($observerClass), 0, 8);

        $this->objectManager->addSharedInstance($observer, $observerClass);
        $this->registeredObservers[] = $observerClass;

        $configuration = [];
        foreach ($eventNames as $eventName) {
            $configuration[$eventName] = [
                $observerName => ['name' => $observerName, 'instance' => $observerClass],
            ];
        }

        $this->objectManager->get(EventConfigData::class)->merge($configuration);
    }

    /**
     * Persist a proposal fixture through the repository.
     *
     * @param array<string, mixed> $data Root-level field values, keyed by ProposalInterface constant.
     * @param array<int, array<string, mixed>> $items Item specs: sku, qty, price.
     */
    protected function createProposal(array $data = [], array $items = []): ProposalInterface
    {
        /** @var ProposalInterface $proposal */
        $proposal = $this->proposalFactory->create();
        $proposal->setName($data[ProposalInterface::NAME] ?? 'Lifecycle fixture');
        $proposal->setCustomerId($data[ProposalInterface::CUSTOMER_ID] ?? self::CUSTOMER_ID);
        $proposal->setStoreId($data[ProposalInterface::STORE_ID] ?? 1);
        $proposal->setStatus($data[ProposalInterface::STATUS] ?? ProposalInterface::STATUS_DRAFT);
        $proposal->setCurrencyCode($data[ProposalInterface::CURRENCY_CODE] ?? 'USD');
        $proposal->setCreatedById($data[ProposalInterface::CREATED_BY_ID] ?? 1);
        $proposal->setCreatedByType($data[ProposalInterface::CREATED_BY_TYPE] ?? 'admin');
        $proposal->setCustomerReference($data[ProposalInterface::CUSTOMER_REFERENCE] ?? null);
        $proposal->setExpiresAt($data[ProposalInterface::EXPIRES_AT] ?? null);
        $proposal->setActivatedAt($data[ProposalInterface::ACTIVATED_AT] ?? null);
        $proposal->setMaterializedQuoteId($data[ProposalInterface::MATERIALIZED_QUOTE_ID] ?? null);
        $proposal->setOrderId($data[ProposalInterface::ORDER_ID] ?? null);

        $proposal->setItems(array_map(
            function (array $spec): ProposalItemInterface {
                /** @var ProposalItemInterface $item */
                $item = $this->itemFactory->create();
                $item->setSku((string)$spec['sku']);
                $item->setQty((float)$spec['qty']);
                $item->setNegotiatedPrice((float)$spec['price']);
                $item->setSortOrder((int)($spec['sort'] ?? 0));

                return $item;
            },
            $items
        ));

        return $this->fixtureRepository->save($proposal);
    }

    /**
     * Load a proposal through a repository whose identity map is empty — i.e. really from the database.
     */
    protected function reload(int $proposalId): ProposalInterface
    {
        return $this->objectManager->create(ProposalRepositoryInterface::class)->get($proposalId);
    }

    /**
     * Read one column of one proposal straight from the table.
     *
     * The point of an integration test is what the database holds, not what an in-memory object claims
     * about itself, so persistence assertions go through here.
     */
    protected function rawColumn(int $proposalId, string $column): ?string
    {
        $value = $this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('sales_proposal'), [$column])
                ->where('entity_id = ?', $proposalId)
        );

        return $value === false || $value === null ? null : (string)$value;
    }

    /**
     * Read the stored status of a proposal straight from the table.
     */
    protected function rawStatus(int $proposalId): ?string
    {
        return $this->rawColumn($proposalId, 'status');
    }

    /**
     * Overwrite a proposal's column behind the domain's back, to manufacture a state the domain itself
     * would never produce (a corrupt stored status).
     */
    protected function forceColumn(int $proposalId, string $column, string $value): void
    {
        $this->connection->update(
            $this->resource->getTableName('sales_proposal'),
            [$column => $value],
            ['entity_id = ?' => $proposalId]
        );
    }

    /**
     * A UTC 'Y-m-d H:i:s' timestamp, offset from now — the format expires_at is stored in (bolt 002).
     */
    protected function utc(string $modifier = 'now'): string
    {
        return (new \DateTimeImmutable($modifier, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    /**
     * The audit lines this test appended to the audit log, one string per physical line.
     *
     * Diffed against the snapshot taken in setUp, so a pre-existing audit file — a developer's, or an
     * earlier test's — can never be mistaken for this test's output.
     *
     * @return string[]
     */
    protected function auditLinesAppendedByThisTest(): array
    {
        $this->closeAuditLogStream();

        if (!file_exists(self::AUDIT_LOG_PATH)) {
            return [];
        }

        $current = (string)file_get_contents(self::AUDIT_LOG_PATH);
        $appended = substr($current, strlen((string)$this->auditLogSnapshot));

        if ($appended === '' || $appended === false) {
            return [];
        }

        return explode("\n", rtrim($appended, "\n"));
    }

    /**
     * Everything the operational exception log gained while this test ran.
     */
    protected function exceptionLogAppendedByThisTest(): string
    {
        if (!file_exists((string)$this->exceptionLogPath)) {
            return '';
        }

        $handle = fopen((string)$this->exceptionLogPath, 'rb');
        if ($handle === false) {
            return '';
        }

        fseek($handle, (int)$this->exceptionLogOffset);
        $appended = (string)stream_get_contents($handle);
        fclose($handle);

        return $appended;
    }

    /**
     * Flush and close the audit handler's stream.
     *
     * Monolog's StreamHandler keeps its file handle open between writes. A test that reads the file, or
     * that makes the file unwritable, has to close that handle first — otherwise it reads a
     * half-buffered file, or writes straight through the already-open descriptor to a file whose
     * permissions it just changed. The handler reopens the stream on the next write.
     */
    protected function closeAuditLogStream(): void
    {
        $this->objectManager->get(AuditHandler::class)->close();
    }
}
