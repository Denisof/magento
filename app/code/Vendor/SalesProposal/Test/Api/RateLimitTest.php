<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Api;

use Magento\Framework\App\Cache\Type\Config as ConfigCache;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Vendor\SalesProposal\Test\Api\Support\ProposalApiTestCase;

/**
 * Rate limiting over real HTTP (bolt 012), implementing ddd-02's verification list.
 *
 * These are DELIBERATELY NOT run by this bolt: they need Redis on the stack (the backpressure request
 * logger), a writable audit log the *web server* process owns, and a Redis flush between cases so
 * counters from one window do not bleed into the next. The coordinator runs them once the shared stack
 * is provisioned. See the class-level ENVIRONMENT note.
 *
 * ENVIRONMENT (coordinator, before running):
 *   - env.php: backpressure/logger/type = redis  (without it, the extractor returns null and every
 *     assertion here that expects a 429 will instead see the request pass — that is the fail-open
 *     contract, verified separately by testDisabledOrRedislessNeverLocksOut only for the "no 429" side).
 *   - The web-server process must be able to write BP/var/log/sales_proposal_audit.log.
 *   - Flush Redis (or the cache/backpressure db) BEFORE the run and, ideally, between test methods:
 *     counters are keyed by identity+typeId+timeSlot and persist for period*3 seconds. This suite sets
 *     a short period (60s) and uses distinct identities/operations per case to minimise bleed, but a
 *     Redis flush is the only guarantee of independence.
 *
 * PLANE NOTE: the create/open/revoke/items routes are the SALES plane (admin/integration token); only
 * the /mine reads are the CUSTOMER plane (self). So the customer tier is exercised through GET /mine
 * (bucket proposal-read) and the admin tier through POST create (bucket proposal-create) — the tier is
 * a property of the token, the bucket a property of the route.
 */
class RateLimitTest extends ProposalApiTestCase
{
    private const XML_ENABLED = 'sales_proposal/backpressure/enabled';
    private const XML_CUSTOMER_LIMIT = 'sales_proposal/backpressure/customer_limit';
    private const XML_ADMIN_LIMIT = 'sales_proposal/backpressure/admin_limit';
    private const XML_IP_LIMIT = 'sales_proposal/backpressure/ip_limit';
    private const XML_PERIOD = 'sales_proposal/backpressure/period';

    private const AUDIT_LOG = BP . '/var/log/sales_proposal_audit.log';

    /**
     * A short window so a test's burst and its config change both land inside one run without waiting.
     */
    private const TEST_PERIOD = 60;

    /**
     * The config paths this suite writes, reverted to config.xml defaults on tearDown.
     *
     * @var string[]
     */
    private const MANAGED_PATHS = [
        self::XML_ENABLED,
        self::XML_CUSTOMER_LIMIT,
        self::XML_ADMIN_LIMIT,
        self::XML_IP_LIMIT,
        self::XML_PERIOD,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // A predictable regime for every test: on, small customer/admin budgets, a 60s window.
        $this->setConfig([
            self::XML_ENABLED => '1',
            self::XML_CUSTOMER_LIMIT => '5',
            self::XML_ADMIN_LIMIT => '5',
            self::XML_IP_LIMIT => '5',
            self::XML_PERIOD => (string)self::TEST_PERIOD,
        ]);
    }

    protected function tearDown(): void
    {
        $writer = $this->objectManager->get(WriterInterface::class);
        foreach (self::MANAGED_PATHS as $path) {
            $writer->delete($path);
        }
        $this->flushConfigCache();

        parent::tearDown();
    }

    /**
     * Verification #1 — under the limit, every read is answered normally and no Retry-After appears.
     */
    public function testUnderTheLimitPassesWithoutRetryAfter(): void
    {
        $token = $this->customerToken(self::OWNER_EMAIL);

        for ($i = 1; $i <= 5; $i++) {
            $response = $this->requestWithHeaders('GET', '/V1/sales-proposals/mine', null, $token);
            self::assertNotSame(429, $response['status'], "Request #$i was throttled under the limit.");
            self::assertArrayNotHasKey('retry-after', $response['headers']);
        }
    }

    /**
     * Verification #2 — the request past the limit is 429, with a real Retry-After in [1..period].
     */
    public function testOverTheLimitReturns429WithRetryAfter(): void
    {
        $token = $this->customerToken(self::OWNER_EMAIL);

        $throttled = $this->drive('GET', '/V1/sales-proposals/mine', $token, 6);

        self::assertSame(429, $throttled['status']);
        self::assertSame(['message' => 'Too Many Requests'], $this->messageOnly($throttled['body']));
        self::assertArrayHasKey('retry-after', $throttled['headers']);
        $retryAfter = (int)$throttled['headers']['retry-after'];
        self::assertGreaterThanOrEqual(1, $retryAfter);
        self::assertLessThanOrEqual(self::TEST_PERIOD, $retryAfter);
    }

    /**
     * Verification #4 — A's flood must not throttle B. Different customers, independent budgets.
     */
    public function testPerIdentityIsolation(): void
    {
        $tokenA = $this->customerToken(self::OWNER_EMAIL);
        $tokenB = $this->customerToken(self::OTHER_EMAIL);

        $this->drive('GET', '/V1/sales-proposals/mine', $tokenA, 6); // exhaust A

        $forB = $this->requestWithHeaders('GET', '/V1/sales-proposals/mine', null, $tokenB);
        self::assertNotSame(429, $forB['status'], "B was throttled by A's flood.");
    }

    /**
     * Verification #5 — per-operation isolation. An admin exhausts create; a read is a different bucket.
     */
    public function testPerOperationIsolation(): void
    {
        $token = $this->fullSalesToken(); // admin tier

        $this->driveCreate($token, 6); // exhaust proposal-create (admin_limit = 5)

        $read = $this->requestWithHeaders('GET', '/V1/sales-proposals', null, $token);
        self::assertNotSame(429, $read['status'], 'A read was throttled by a create flood.');
    }

    /**
     * Verification #6 — an admin can raise the ceiling without a code change; a fresh window then passes.
     */
    public function testConfigChangeTakesEffect(): void
    {
        $token = $this->customerToken(self::OWNER_EMAIL);
        $this->drive('GET', '/V1/sales-proposals/mine', $token, 6); // hit the wall at 5

        // Raise the ceiling and open a fresh window so the previous slot's counter no longer applies.
        $this->setConfig([self::XML_CUSTOMER_LIMIT => '100']);
        // NOTE: coordinator should flush Redis here so the fresh-window assertion is not masked by the
        // spent slot; within one 60s window the counter persists.
        $after = $this->requestWithHeaders('GET', '/V1/sales-proposals/mine', null, $token);
        self::assertNotSame(429, $after['status'], 'Raising the limit did not take effect.');
    }

    /**
     * Verification #7 — disabled never locks out, and a 0 limit means unlimited, not zero-budget.
     */
    public function testDisabledAndZeroLimitNeverLockOut(): void
    {
        $token = $this->customerToken(self::OWNER_EMAIL);

        $this->setConfig([self::XML_ENABLED => '0']);
        for ($i = 1; $i <= 20; $i++) {
            $response = $this->requestWithHeaders('GET', '/V1/sales-proposals/mine', null, $token);
            self::assertNotSame(429, $response['status'], "Disabled limiter threw a 429 on request #$i.");
        }

        // 0 = unlimited, the safe reading — NOT a zero-request lockout.
        $this->setConfig([self::XML_ENABLED => '1', self::XML_CUSTOMER_LIMIT => '0']);
        for ($i = 1; $i <= 20; $i++) {
            $response = $this->requestWithHeaders('GET', '/V1/sales-proposals/mine', null, $token);
            self::assertNotSame(429, $response['status'], "A 0 (unlimited) limit locked out request #$i.");
        }
    }

    /**
     * Verification #10 — a throttled request is audited, exactly once per (identity, typeId, slot).
     *
     * 30 consecutive 429s from one identity in one window ⟹ one audit line, not thirty.
     */
    public function testThrottleIsAuditedOncePerWindow(): void
    {
        $token = $this->customerToken(self::OWNER_EMAIL);
        $before = $this->auditLineCount('salesproposal_rate_limited');

        $this->drive('GET', '/V1/sales-proposals/mine', $token, 35); // 5 pass, 30 throttled

        $added = $this->auditLineCount('salesproposal_rate_limited') - $before;
        self::assertSame(1, $added, "Expected exactly one audit line for the flood, got $added.");

        $line = $this->lastAuditLine('salesproposal_rate_limited');
        self::assertSame('salesproposal_rate_limited', $line['what']['event']);
        self::assertSame('proposal-read', $line['what']['type_id']);
        self::assertSame('blocked', $line['result']);
        self::assertStringStartsWith('customer:', (string)$line['who']);
        self::assertArrayHasKey('when', $line);
        self::assertArrayHasKey('ip', $line);
    }

    /**
     * Drive N requests at one route and return the LAST response (the one expected to be throttled).
     *
     * @return array{status: int, headers: array<string, string>, body: mixed}
     */
    private function drive(string $method, string $path, string $token, int $times): array
    {
        $last = ['status' => 0, 'headers' => [], 'body' => null];
        for ($i = 0; $i < $times; $i++) {
            $last = $this->requestWithHeaders($method, $path, null, $token);
        }

        return $last;
    }

    /**
     * Drive N create calls with a sales token; returns the last response.
     *
     * @return array{status: int, headers: array<string, string>, body: mixed}
     */
    private function driveCreate(string $token, int $times): array
    {
        $payload = [
            'request' => [
                'name' => 'Rate-limit probe',
                'customer_id' => $this->customerIdOf(self::OWNER_EMAIL),
                'store_id' => 1,
            ],
        ];

        $last = ['status' => 0, 'headers' => [], 'body' => null];
        for ($i = 0; $i < $times; $i++) {
            $last = $this->requestWithHeaders('POST', '/V1/sales-proposals', $payload, $token);
        }

        return $last;
    }

    /**
     * A raw-cURL request that returns status, lower-cased response headers, and decoded body.
     *
     * The suite's own request() helper cannot be used for the 429 cases: CurlClient throws on >= 400
     * and discards the headers, which is exactly what we need to read (Retry-After). This captures the
     * full response instead.
     *
     * @param array<string, mixed>|null $payload
     * @return array{status: int, headers: array<string, string>, body: mixed}
     */
    private function requestWithHeaders(string $method, string $path, ?array $payload, ?string $token): array
    {
        $url = rtrim(TESTS_BASE_URL, '/') . '/rest' . $path;
        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $curl = curl_init();
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ];
        if ($payload !== null) {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
            $options[CURLOPT_POSTFIELDS] = $body;
            $headers[] = 'Content-Length: ' . strlen($body);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($curl, $options);

        $raw = (string)curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $headerSize = (int)curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        curl_close($curl);

        return [
            'status' => $status,
            'headers' => $this->parseHeaders(substr($raw, 0, $headerSize)),
            'body' => json_decode(substr($raw, $headerSize), true),
        ];
    }

    /**
     * Parse a raw response-header block into a lower-cased name => value map.
     *
     * @return array<string, string>
     */
    private function parseHeaders(string $raw): array
    {
        $headers = [];
        foreach (preg_split('/\r?\n/', trim($raw)) ?: [] as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
        }

        return $headers;
    }

    /**
     * The core 429 body carries only a message; strip anything the framework may add (e.g. trace).
     *
     * @param mixed $body
     * @return array<string, mixed>
     */
    private function messageOnly(mixed $body): array
    {
        self::assertIsArray($body);

        return ['message' => $body['message'] ?? null];
    }

    /**
     * Persist config to the DB and flush the config cache so the web-server process sees it.
     *
     * @param array<string, string> $values path => value
     */
    private function setConfig(array $values): void
    {
        $writer = $this->objectManager->get(WriterInterface::class);
        foreach ($values as $path => $value) {
            $writer->save($path, $value);
        }
        $this->flushConfigCache();
    }

    private function flushConfigCache(): void
    {
        $this->objectManager->get(TypeListInterface::class)->cleanType(ConfigCache::TYPE_IDENTIFIER);
    }

    /**
     * Count audit lines whose event matches, reading the file the web server wrote.
     */
    private function auditLineCount(string $event): int
    {
        if (!file_exists(self::AUDIT_LOG)) {
            return 0;
        }

        $count = 0;
        foreach (file(self::AUDIT_LOG, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded) && (($decoded['what']['event'] ?? null) === $event)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The most recent audit record for the given event, decoded.
     *
     * @return array<string, mixed>
     */
    private function lastAuditLine(string $event): array
    {
        $found = [];
        foreach (file(self::AUDIT_LOG, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded) && (($decoded['what']['event'] ?? null) === $event)) {
                $found = $decoded;
            }
        }

        self::assertNotSame([], $found, "No audit line for event $event.");

        return $found;
    }
}
