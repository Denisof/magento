<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Api\Support;

use Magento\Authorization\Model\Acl\Role\Group as RoleGroup;
use Magento\Authorization\Model\Role;
use Magento\Authorization\Model\Rules;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Integration\Api\AdminTokenServiceInterface;
use Magento\Integration\Api\CustomerTokenServiceInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\ObjectManager;
use Magento\TestFramework\TestCase\HttpClient\CurlClient;
use Magento\TestFramework\TestCase\WebapiAbstract;
use Magento\Tax\Api\TaxClassRepositoryInterface;
use Magento\User\Model\User;

/**
 * Harness for the bolt-005 API tests: real tokens, real HTTP, real rows.
 *
 * Nothing here simulates the transport. Every call in this suite leaves the PHP process, crosses the
 * web server, is authenticated by Magento's own token stack and answered by the routes declared in
 * SalesProposalApi/etc/webapi.xml — which is the only way to prove the two things this bolt actually
 * ships: an ACL configuration and a customer plane. A service-level test cannot fail when a route is
 * bound to the wrong resource, and a route bound to the wrong resource is exactly the failure this
 * module cannot afford.
 *
 * Three deliberate choices:
 *
 * - **The raw cURL client, not `_webApiCall`.** The framework's adapter always attaches an all-resources
 *   OAuth header, which makes "no token" and "the wrong token" — half of this matrix — unexpressible.
 *   Requests go through Magento\TestFramework\TestCase\HttpClient\CurlClient (the same client the
 *   adapter uses underneath), so the test chooses the Authorization header, or sends none, and reads the
 *   status code the server really answered with.
 *
 * - **Tokens are minted, not configured.** Each ACL test creates a real integration with a real,
 *   deliberately narrow resource list, so the assertion "a ::view_all role is refused ::create" is made
 *   against Magento's authorization stack rather than against a belief about it.
 *
 * - **Assertions about persistence read the table.** A response body is the module's claim about what it
 *   did; sales_proposal.status is what it did.
 *
 * ObjectManager use is the test-bootstrap exception to the constructor-injection rule.
 */
abstract class ProposalApiTestCase extends WebapiAbstract
{
    /**#@+
     * The fixture actors (Test/Api/_files/proposal_customers.php).
     */
    protected const OWNER_EMAIL = 'proposal.owner@example.com';
    protected const OTHER_EMAIL = 'proposal.other@example.com';
    protected const CUSTOMER_PASSWORD = 'Proposal123!';
    /**#@-*/

    /**
     * The password every admin user this suite mints is given.
     */
    protected const ADMIN_PASSWORD = 'Proposal123!admin';

    /**
     * The fixture product (Test/Api/_files/proposal_product.php).
     */
    protected const PRODUCT_SKU = 'proposal-simple-1';

    /**#@+
     * The four ACL children the sales plane is carved into (SalesProposalApi/etc/acl.xml).
     */
    protected const ACL_CREATE = 'Vendor_SalesProposal::create';
    protected const ACL_MANAGE_ITEMS = 'Vendor_SalesProposal::manage_items';
    protected const ACL_REVOKE = 'Vendor_SalesProposal::revoke';
    protected const ACL_VIEW_ALL = 'Vendor_SalesProposal::view_all';
    /**#@-*/

    /**
     * HTTP 409. Magento's Webapi\Exception has no constant for it (see Plugin\Webapi\RenderProposalErrors).
     */
    protected const HTTP_CONFLICT = 409;

    /**
     * Where the audit trail lands. Written by the *web server* process during these tests, so it is
     * snapshotted and restored rather than left with test lines in a developer's log.
     */
    private const AUDIT_LOG_PATH = BP . '/var/log/sales_proposal_audit.log';

    protected ?ObjectManager $objectManager = null;

    protected ?ResourceConnection $resource = null;

    protected ?AdapterInterface $connection = null;

    private ?CurlClient $curlClient = null;

    /**
     * The highest proposal id that existed before this test ran.
     *
     * Proposals are created over HTTP, in the web server's process, and are therefore committed: no
     * fixture rollback and no transaction will take them back. Everything above this mark was made by
     * this test and is deleted afterwards — including the rows a *refused* request might have left,
     * which is the point of watermarking rather than bookkeeping ids the tests remember to register.
     */
    private ?int $proposalWatermark = null;

    /**
     * Admin users minted by this test, to be deleted afterwards.
     *
     * @var User[]|null
     */
    private ?array $mintedAdmins = null;

    /**
     * ACL roles minted by this test, to be deleted afterwards.
     *
     * @var Role[]|null
     */
    private ?array $mintedRoles = null;

    /**
     * Content of the audit log as it was before this test ran; null when the file did not exist.
     */
    private ?string $auditLogSnapshot = null;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->objectManager = Bootstrap::getObjectManager();
        $this->resource = $this->objectManager->get(ResourceConnection::class);
        $this->connection = $this->resource->getConnection();
        $this->curlClient = $this->objectManager->get(CurlClient::class);
        $this->mintedAdmins = [];
        $this->mintedRoles = [];
        $this->proposalWatermark = $this->maxProposalId();
        $this->auditLogSnapshot = file_exists(self::AUDIT_LOG_PATH)
            ? (string)file_get_contents(self::AUDIT_LOG_PATH)
            : null;
    }

    /**
     * @inheritDoc
     */
    protected function tearDown(): void
    {
        $this->connection->delete(
            $this->resource->getTableName('sales_proposal'),
            ['entity_id > ?' => (int)$this->proposalWatermark]
        );

        foreach ($this->mintedAdmins ?? [] as $admin) {
            $admin->delete();
        }
        foreach ($this->mintedRoles ?? [] as $role) {
            $role->delete();
        }

        if ($this->auditLogSnapshot !== null) {
            file_put_contents(self::AUDIT_LOG_PATH, $this->auditLogSnapshot);
        } elseif (file_exists(self::AUDIT_LOG_PATH)) {
            unlink(self::AUDIT_LOG_PATH);
        }

        parent::tearDown();
    }

    /**
     * Perform a real HTTP request against the running store and report what came back.
     *
     * Never throws on a 4xx: a status code is an assertion subject in this suite, not an accident, and a
     * matrix that has to wrap half its calls in try/catch reads like a matrix that is guessing.
     *
     * @param string $method GET, POST or DELETE.
     * @param string $path Resource path below /rest, e.g. '/V1/sales-proposals'.
     * @param array<string, mixed>|null $payload Request body; null sends none.
     * @param string|null $token Bearer token; null sends no Authorization header at all.
     * @return array{status: int, body: mixed} The HTTP status and the decoded JSON body.
     */
    protected function request(string $method, string $path, ?array $payload = null, ?string $token = null): array
    {
        $url = rtrim(TESTS_BASE_URL, '/') . '/rest' . $path;
        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $curlOptions = [CURLOPT_CUSTOMREQUEST => $method];
        if ($payload !== null) {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
            $curlOptions[CURLOPT_POSTFIELDS] = $body;
            $headers[] = 'Content-Length: ' . strlen($body);
        }

        try {
            $response = $this->curlClient->invokeApi($url, $curlOptions, $headers);

            return [
                'status' => (int)$response['meta']['http_code'],
                'body' => json_decode((string)$response['body'], true),
            ];
        } catch (\Exception $e) {
            // CurlClient turns any status >= 400 into an exception carrying the body and the code.
            return ['status' => (int)$e->getCode(), 'body' => json_decode($e->getMessage(), true)];
        }
    }

    /**
     * Mint a real admin token whose role holds exactly the given ACL resources, and no others.
     *
     * The narrowness is the assertion: a role granted only ::view_all is the only way to find out
     * whether the four children in acl.xml are load-bearing or decorative. Everything here is the
     * production machinery — Magento\Authorization's role and rule models, Magento\User's account, and
     * the same /V1/integration/admin/token flow an integrator uses — so a refusal in these tests is a
     * refusal a client would really get.
     *
     * Not an integration/OAuth consumer: since 2.4.7 an integration's access token is rejected as a
     * Bearer token unless oauth/consumer/enable_integration_as_bearer is switched on
     * (Magento\Integration\Model\Validator\BearerTokenValidator), and a test that had to switch a
     * security setting on to pass would be testing a store nobody runs.
     *
     * @param string[] $resources ACL resource ids the role may use.
     */
    protected function salesToken(array $resources): string
    {
        $suffix = bin2hex(random_bytes(6));

        /** @var Role $role */
        $role = $this->objectManager->create(Role::class);
        $role->setRoleName('SalesProposalApiTest ' . $suffix)
            ->setRoleType(RoleGroup::ROLE_TYPE)
            ->setUserType((string)UserContextInterface::USER_TYPE_ADMIN)
            ->setParentId(0);
        $role->save();
        $this->mintedRoles[] = $role;

        // saveRel() writes an explicit deny for every resource NOT named here and cleans the ACL cache,
        // so the web server answering the next request sees exactly this permission set.
        $this->objectManager->create(Rules::class)
            ->setRoleId($role->getId())
            ->setResources($resources)
            ->saveRel();

        $username = 'sp_api_' . $suffix;

        /** @var User $admin */
        $admin = $this->objectManager->create(User::class);
        $admin->setFirstname('Sales')
            ->setLastname('Proposal')
            ->setUsername($username)
            ->setPassword(self::ADMIN_PASSWORD)
            ->setEmail($username . '@example.com')
            ->setRoleId($role->getId())
            ->setIsActive(1);
        $admin->save();
        $this->mintedAdmins[] = $admin;

        return $this->objectManager->create(AdminTokenServiceInterface::class)
            ->createAdminAccessToken($username, self::ADMIN_PASSWORD);
    }

    /**
     * Mint a token for every sales-plane permission — the "a representative may do their job" baseline.
     */
    protected function fullSalesToken(): string
    {
        return $this->salesToken([
            self::ACL_CREATE,
            self::ACL_MANAGE_ITEMS,
            self::ACL_REVOKE,
            self::ACL_VIEW_ALL,
        ]);
    }

    /**
     * The id of the admin user behind the most recently minted sales token.
     *
     * The hostile-body test needs it: created_by_id must be the identity the *token* carries, and the
     * only way to prove that is to know who the token was minted for.
     */
    protected function lastAdminId(): int
    {
        $admins = $this->mintedAdmins ?? [];
        self::assertNotSame([], $admins, 'No admin token has been minted in this test.');

        return (int)end($admins)->getId();
    }

    /**
     * Mint a real customer token, the way a storefront login would.
     */
    protected function customerToken(string $email): string
    {
        return $this->objectManager->create(CustomerTokenServiceInterface::class)
            ->createCustomerAccessToken($email, self::CUSTOMER_PASSWORD);
    }

    /**
     * The identifier of a fixture customer, looked up by email so that no test depends on an auto id.
     */
    protected function customerIdOf(string $email): int
    {
        return (int)$this->objectManager->get(CustomerRepositoryInterface::class)->get($email)->getId();
    }

    /**
     * The id of a tax class this installation really has.
     *
     * Resolved rather than hardcoded as 2: a fee's tax class is validated against the real repository,
     * so a fee in an API test has to name a class the store actually holds — otherwise the negative-fee
     * test would be answered with fee_tax_class_not_found and would prove the wrong rule.
     */
    protected function existingTaxClassId(): int
    {
        $searchCriteria = $this->objectManager->create(SearchCriteriaBuilder::class)->create();
        $taxClasses = $this->objectManager->get(TaxClassRepositoryInterface::class)
            ->getList($searchCriteria)
            ->getItems();

        self::assertNotSame([], $taxClasses, 'The installation must have at least one tax class.');

        return (int)reset($taxClasses)->getClassId();
    }

    /**
     * The error_code a REST error body carries, or null when it carries none (ADR-011).
     *
     * Core surfaces WebapiException::getDetails() as `parameters`, which is where the plugin puts the
     * code, so this is the exact path a client would read it from.
     *
     * @param mixed $body Decoded response body.
     */
    protected function errorCodeOf(mixed $body): ?string
    {
        return is_array($body) ? ($body['parameters']['error_code'] ?? null) : null;
    }

    /**
     * A REST error body with the stack trace removed.
     *
     * Magento includes a trace in developer mode on *every* error, and it names the class that threw —
     * which is why the framework's own helper strips it before comparing bodies
     * (WebapiAbstract::processRestExceptionResult does the same). The contract a client is given is
     * message + parameters; the trace is a debugging affordance of one deployment mode.
     *
     * @param mixed $body Decoded response body.
     * @return array<string, mixed>
     */
    protected function withoutTrace(mixed $body): array
    {
        self::assertIsArray($body, 'An error body must be a JSON object.');
        unset($body['trace'], $body['type']);

        return $body;
    }

    /**
     * Create a draft proposal over HTTP, and fail loudly rather than silently returning an error body.
     *
     * @param array<string, mixed> $overrides Create-request fields, overriding the defaults.
     * @return array<string, mixed> The created proposal, as the API rendered it.
     */
    protected function createDraft(string $token, array $overrides = []): array
    {
        $response = $this->request('POST', '/V1/sales-proposals', [
            'request' => $overrides + [
                'name' => 'Negotiated offer',
                'customer_id' => $this->customerIdOf(self::OWNER_EMAIL),
                'store_id' => 1,
            ],
        ], $token);

        self::assertSame(200, $response['status'], 'Fixture proposal could not be created: ' . json_encode($response));

        return $response['body'];
    }

    /**
     * Read one column of one proposal straight from the table.
     *
     * The point of asserting over HTTP is the answer the client gets; the point of asserting here is what
     * the database actually holds. Test 10 needs both, and they must disagree.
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
     * Overwrite a proposal column behind the domain's back, to manufacture a state the domain will not
     * produce on demand — an already-lapsed expiry, without waiting for time to pass.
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
     * A UTC 'Y-m-d H:i:s' timestamp offset from now — the format expires_at is stored in.
     */
    protected function utc(string $modifier = 'now'): string
    {
        return (new \DateTimeImmutable($modifier, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    /**
     * Build the query string for a SearchCriteria with a single equality filter.
     *
     * Used to *scope* a legitimate query, and — with a customer_id field — to *attack* one.
     */
    protected function filterQuery(string $field, string|int $value, string $conditionType = 'eq'): string
    {
        return http_build_query([
            'searchCriteria' => [
                'filter_groups' => [
                    ['filters' => [['field' => $field, 'value' => (string)$value, 'condition_type' => $conditionType]]],
                ],
            ],
        ]);
    }

    /**
     * The entity ids of the proposals in a search-results body, in order.
     *
     * @param array<string, mixed> $searchResults
     * @return int[]
     */
    protected function idsOf(array $searchResults): array
    {
        return array_map(
            static fn (array $proposal): int => (int)$proposal['entity_id'],
            $searchResults['items'] ?? []
        );
    }

    /**
     * The highest proposal id in the table right now, or 0 when the table is empty.
     */
    private function maxProposalId(): int
    {
        return (int)$this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('sales_proposal'), ['MAX(entity_id)'])
        );
    }
}
