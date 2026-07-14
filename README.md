# Sales Proposal (Immutable Quote) System

A B2B immutable-quote solution for Magento 2: sales representatives compose offers
with negotiated prices via the REST API, customers review and accept them in their
account, and the resulting cart is locked — viewable and checkout-able, but not
modifiable — until the order is placed.

- **Architecture and design rationale:** [ARCHITECTURE.md](ARCHITECTURE.md)
- **Why this beats the current implementation, weakness by weakness:** [IMPROVEMENTS.md](IMPROVEMENTS.md)
- **Full REST reference:** [API_DOCUMENTATION.md](API_DOCUMENTATION.md)

## Modules

| Module | Purpose |
|---|---|
| `Vendor_SalesProposalApi` | Service contracts, data interfaces, exceptions, ACL, REST routes — the stable public surface |
| `Vendor_SalesProposal` | Domain implementation: entities, repository, state machine, materializer, cart lock guard, audit, rate limiting, cron |
| `Vendor_SalesProposalUi` | Hyvä storefront: "My Proposals" account section, enable flow, locked-cart UX |

The frontend module is optional: all enforcement is server-side, so a headless or
API-only deployment installs just the first two.

## Requirements

- Magento Open Source / Adobe Commerce 2.4.6+
- PHP 8.1 – 8.3
- For the storefront module: Hyvä theme (uses the Luma-fallback checkout Hyvä provides)
- For rate limiting: a configured backpressure request logger (Redis) — see
  *Configuration* below. Without one, limiting degrades to a silent no-op; nothing
  else in the module depends on Redis.

## Local environment (ddev)

The repo ships a ready [ddev](https://ddev.readthedocs.io/) stack (PHP 8.3, MySQL 8,
Elasticsearch 7, Redis, RabbitMQ) under `.ddev/`. With Docker and ddev installed:

```bash
ddev start                 # bring up the containers
ddev composer install      # install dependencies inside the web container
ddev install-magento       # drop/create the database and run setup:install
                           # (asks for confirmation; --force to skip)
```

The store comes up at `https://magento.ddev.site/` with admin `admin` / `Admin123!`
(override via `MAGENTO_ADMIN_USER` / `MAGENTO_ADMIN_PASS` / `MAGENTO_ADMIN_EMAIL`
before running the install). Day-to-day helpers: `ddev ssh` for a shell,
`ddev exec bin/magento …` for one-off commands, `ddev redis-cli`, `ddev rabbitmq`.

## Installation

The modules live in `app/code/Vendor/`. From the Magento root:

```bash
bin/magento module:enable Vendor_SalesProposalApi Vendor_SalesProposal Vendor_SalesProposalUi
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
```

If you deploy without the Hyvä theme, omit `Vendor_SalesProposalUi` from the
`module:enable` line.

The declarative schema creates two tables: `sales_proposal` and
`sales_proposal_item`. No core table is modified.

## Configuration

**Stores → Configuration → Sales → Sales Proposals → API Rate Limiting**

| Setting | Default | Notes |
|---|---|---|
| Enabled | Yes | Kill switch for the module's rate limiting |
| Customer limit | 100 | Requests per period, per customer token |
| Admin limit | 100 | Requests per period, per admin/integration identity |
| Guest (IP) limit | 100 | Requests per period, per IP |
| Period | 3600 s | Sliding window length |

A tier limit of `0` or below means "no limit for that tier" — never a lockout.

Rate limiting rides Magento core's backpressure framework, so the request logger is
core configuration, in `env.php`:

```php
'backpressure' => [
    'logger' => [
        'type' => 'redis',
        'options' => [
            'server' => '127.0.0.1',
            'port' => 6379,
            'db' => 3,
        ],
    ],
],
```

**Cron.** `vendor_salesproposal_expire` runs every 5 minutes and persists the
`open → expired` transition for proposals past `expires_at`. The interval affects
listing freshness only, never correctness — an expired proposal is refused at
enable time regardless of what the stored status still says.

**Logs.**

- Operational log: standard Magento logs (PSR-3, module channel)
- Audit trail: `var/log/sales_proposal_audit.log` — one structured JSON line per
  state-changing or blocked action: who, what, when, IP, result

## Usage

### The lifecycle

```
draft ──open──► open ──enable (customer)──► enabled ──order placed──► ordered
  │               │                           │  ▲
  │               │                   disable │  │ re-enable (no terms re-prompt)
  │               │                           ▼  │
  │               │                         accepted
  └──► revoked ◄──┘
                  └──expires_at passed──► expired
```

Items and fees can only be changed while the proposal is a `draft`. Opening it
publishes the offer; from that point it is immutable. When the customer enables it,
the proposal is materialized into a real Magento quote at the negotiated prices, that
quote becomes the active cart, and it stays locked until the order is placed. The
customer can `disable` an enabled proposal to resume normal shopping — the proposal
moves to `accepted` (terms stay signed), its cart is parked but still locked, and the
previous ordinary cart is restored; re-enabling switches back without a fresh terms
prompt.

### Quick walkthrough (sales plane, admin token)

```bash
TOKEN=$(curl -s -X POST https://example.test/rest/V1/integration/admin/token \
  -H 'Content-Type: application/json' \
  -d '{"username":"admin","password":"..."}' | tr -d '"')

# 1. Create a draft proposal
curl -s -X POST https://example.test/rest/V1/sales-proposals \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"request":{"name":"Q3 hardware offer","customer_id":7,"store_id":1,
       "customer_reference":"PO-2026-0042","expires_at":"2026-08-01 00:00:00",
       "fees":[{"label":"Setup fee","amount":50.0,"tax_class_id":2}]}}'

# 2. Add items at negotiated prices (draft only)
curl -s -X POST https://example.test/rest/V1/sales-proposals/1/items \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"items":[{"sku":"24-MB01","qty":10,"negotiated_price":29.5,"sort_order":1}]}'

# 3. Publish the offer to the customer
curl -s -X POST https://example.test/rest/V1/sales-proposals/1/open \
  -H "Authorization: Bearer $TOKEN"
```

### Customer plane (customer token)

```bash
# List my proposals / view one
curl -s https://example.test/rest/V1/sales-proposals/mine \
  -H "Authorization: Bearer $CUSTOMER_TOKEN"

# Accept: materializes the offer into my active cart at the negotiated prices
curl -s -X POST https://example.test/rest/V1/sales-proposals/mine/1/enable \
  -H "Authorization: Bearer $CUSTOMER_TOKEN" -H 'Content-Type: application/json' \
  -d '{"acceptTerms":true}'

# Park it again and resume normal shopping (re-enable later without a terms re-prompt)
curl -s -X POST https://example.test/rest/V1/sales-proposals/mine/1/disable \
  -H "Authorization: Bearer $CUSTOMER_TOKEN"
```

Storefront equivalent: **My Account → My Proposals** lists the customer's proposals
with status badges; the detail page carries the terms checkbox and Enable button.
After enabling, the cart shows a lock banner, quantity/remove/coupon controls are
disabled, and checkout completes normally at the negotiated prices.

See [API_DOCUMENTATION.md](API_DOCUMENTATION.md) for every endpoint, response
shapes, and the error-code vocabulary.

**Postman:** import
[`SalesProposal.postman_collection.json`](SalesProposal.postman_collection.json),
set `base_url` and the credentials in the collection variables, and run folder `0`
(tokens), `1` (sales-plane lifecycle), `2` (customer accept + locked cart), and `3`
(error-contract demonstrations) in order — tokens, proposal id, item id, and cart id
are captured automatically between requests.

## Testing

Test suites live inside each module (`Test/Unit`, `Test/Integration`, `Test/Api`).

**Unit** (no Magento bootstrap beyond the test framework):

```bash
vendor/bin/phpunit --bootstrap dev/tests/unit/framework/bootstrap.php \
  app/code/Vendor/SalesProposalApi/Test/Unit \
  app/code/Vendor/SalesProposal/Test/Unit \
  app/code/Vendor/SalesProposalUi/Test/Unit
```

**Integration** (real database; configure `dev/tests/integration/etc/install-config-mysql.php` first):

```bash
cd dev/tests/integration
../../../vendor/bin/phpunit -c phpunit.xml.dist \
  ../../../app/code/Vendor/SalesProposal/Test/Integration \
  ../../../app/code/Vendor/SalesProposalUi/Test/Integration
```

The integration suite includes non-functional assertions: repository query counts
are measured with the DB profiler and index usage is verified with `EXPLAIN`, so the
performance claims in ARCHITECTURE.md are pinned by tests.

**API functional** (requires a running instance; configure
`dev/tests/api-functional/phpunit_rest.xml` with the instance URL and admin
credentials):

```bash
cd dev/tests/api-functional
../../../vendor/bin/phpunit -c phpunit_rest.xml \
  ../../../app/code/Vendor/SalesProposal/Test/Api
```

Note: `Test/Api/RateLimitTest.php` additionally requires the Redis-backed
backpressure logger (above) and a web-server-writable
`var/log/sales_proposal_audit.log`; the rest of the API suite runs without Redis.