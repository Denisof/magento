# System Architecture

## Overview

Magento 2.4.7 Open Source follows a layered, service-contract-driven architecture. Custom modules extend the platform through Magento's extension points (plugins, observers, preferences, service contracts) rather than modifying core. Hyva theme consumes data via ViewModels and GraphQL. External integrations use async queues where possible.

## Architecture Style

**Layered Architecture** (Magento standard) with **Domain-Driven boundaries** per module:

```text
┌─────────────────────────────────────┐
│  Presentation Layer                 │
│  Hyva Templates + Alpine.js         │  ← ViewModels, Blocks (thin)
│  Admin UI (Magento UI components)   │
├─────────────────────────────────────┤
│  Service Layer                      │
│  Service Contracts (Interfaces)     │  ← Business logic entry points
│  REST Controllers                   │  ← /rest/V1/vendor/...
│  GraphQL Resolvers                  │  ← Custom schema + resolvers
├─────────────────────────────────────┤
│  Domain Layer                       │
│  Models, Repositories               │  ← Data access via ResourceModels
│  Business Services                  │  ← Domain operations
│  Events + Observers                 │  ← Cross-module communication
├─────────────────────────────────────┤
│  Infrastructure Layer               │
│  MySQL 8.0 (ResourceModel/DB)       │
│  Redis (Cache + Sessions)           │
│  OpenSearch (Indexers)              │
│  External APIs (ERP, CRM, etc.)     │
└─────────────────────────────────────┘
```

## Module Boundaries

Each custom module owns a single bounded context. Cross-module communication via:

| Method | When to Use |
|--------|------------|
| Service Contract (interface) | Synchronous data retrieval across modules |
| Magento Events (`eventManager->dispatch`) | Decoupled reactions to state changes |
| Plugins (before/after/around) | Extend/modify core behavior non-invasively |
| Message Queue (RabbitMQ/DB queue) | Async operations, external integrations |

**Rules**:
- Modules must NOT directly instantiate or call concrete classes from other custom modules — use interfaces
- No circular dependencies between custom modules
- Core Magento classes are extended via plugins, never overridden via `<preference>` unless unavoidable

## Extension Points (Priority Order)

Use in this order — choose the first that works:

1. **Plugin** (before/after/around) — preferred for modifying existing behavior
2. **Observer** (event/observer) — preferred for reacting to events without modifying flow
3. **Service Contract extension** — add new methods to existing service layers
4. **Layout XML / Block override** — for presentation changes
5. **Preference (rewrite)** — last resort; breaks other plugins and is fragile

## Catalog Customizations

- Custom product attributes: define in `Setup/Patch/Data/`, expose via ViewModel
- Category tree modifications: use `CategoryRepositoryInterface`, not direct DB
- Product collection filtering: extend via plugins on `\Magento\Catalog\Model\ResourceModel\Product\Collection`
- Layered navigation: extend via custom filter renderers, not core rewrites

## Checkout / Payment Flow

- Custom checkout steps: add via `checkout_index_index.xml` layout + JS component
- Payment methods: implement `\Magento\Payment\Model\Method\AbstractMethod` or `\Magento\Payment\Gateway\*` (preferred — newer gateway approach)
- Order state/status: define custom statuses in `etc/config.xml`, observe `sales_order_place_after`
- Quote/Order data extension: use `extension_attributes.xml` — never add columns to `quote` or `sales_order` tables directly

## Customer / Account

- Custom customer attributes: `CustomerSetupFactory` in data patch, expose via `extension_attributes`
- Account dashboard sections: add via `customer_account_index.xml` layout
- Authentication hooks: observe `customer_login`, `customer_logout` events
- Customer segments/groups: use Magento's native group system, extend via plugins

## Admin Features

- Custom grids: use Magento UI Component grids (`ui_component/` XML), backed by `DataProvider`
- Admin forms: UI Component forms with `fieldset` / `field` config
- ACL: define in `etc/acl.xml`, check via `\Magento\Framework\AuthorizationInterface`
- Mass actions: implement `\Magento\Ui\Component\MassAction\Filter` pattern

## API Design

### REST API

- Base path: `/rest/V1/vendor-name/resource-name`
- Authentication: Magento token-based (`/rest/V1/integration/customer/token`, admin token)
- Service contracts: all endpoints backed by `*Interface` in `Api/` folder
- Route declaration: `etc/webapi.xml`

```xml
<!-- etc/webapi.xml -->
<route url="/V1/vendor/orders/:orderId" method="GET">
    <service class="Vendor\Module\Api\OrderRepositoryInterface" method="getById"/>
    <resources>
        <resource ref="Vendor_Module::orders"/>
    </resources>
</route>
```

### GraphQL

- Schema: `etc/schema.graphqls` — define types and queries/mutations
- Resolvers: `Model/Resolver/` — implement `\Magento\Framework\GraphQl\Query\ResolverInterface`
- Authorization: use `\Magento\Framework\GraphQl\Query\Resolver\Argument\AstConverter` for context checks
- Hyva compatibility: prefer GraphQL over REST for storefront data fetching (Hyva's cart/checkout use GraphQL)

```graphql
# etc/schema.graphqls
type Query {
    vendorCustomData(id: Int!): VendorCustomData @resolver(class: "Vendor\\Module\\Model\\Resolver\\CustomData")
}

type VendorCustomData {
    id: Int
    name: String
    value: String
}
```

## Integration Patterns

For ERP, CRM, and 3rd party API integrations:

| Pattern | When to Use |
|---------|------------|
| **Async Queue** (DB queue or RabbitMQ) | Order sync, inventory updates, non-blocking operations |
| **Cron + API polling** | Scheduled syncs (price updates, stock levels) |
| **Webhook receiver** (REST endpoint) | Real-time inbound events from external systems |
| **Magento MSI** | Multi-source inventory if tracking stock per warehouse |

**Async integration rules**:
- Never call external APIs synchronously in the checkout flow
- Use `\Magento\Framework\MessageQueue\PublisherInterface` to publish messages
- Implement `\Magento\Framework\MessageQueue\ConsumerInterface` for consumers
- Log all external API calls with request/response (sanitized — no PCI data)

## Caching Architecture

| Layer | Technology | What's Cached |
|-------|-----------|--------------|
| Full Page Cache | Redis (db 2) | Entire page HTML (Varnish optional for prod) |
| Object Cache | Redis (db 1) | Config, layout, block HTML, translations |
| Session | Redis (db 0) | Customer sessions, cart |
| OpenSearch | OpenSearch 2.x | Product/category search index |
| Custom cache types | Redis (db 1) | Register via `etc/cache.xml` |

**Cache invalidation rules**:
- Use `\Magento\Framework\App\CacheInterface` for programmatic cache operations
- Tag custom cache entries with identifiers for selective invalidation
- Observer `clean_cache_by_tags` for cache-aware operations
- Never flush all caches in a production workflow — flush by type or tag

## Security Patterns

- **Input validation**: Validate at service layer entry. Use `\Magento\Framework\Validator\*` or custom validators
- **Output escaping**: Always use `$escaper->escapeHtml()`, `escapeUrl()`, `escapeJs()` in templates
- **SQL injection**: Never use raw SQL. Use `$connection->quoteInto()` or parameterized queries via `Zend_Db_Select`
- **CSRF**: Magento's built-in form key validation (`\Magento\Framework\Data\Form\FormKey\Validator`)
- **ACL**: Every admin controller must call `$this->_authorization->isAllowed('Vendor_Module::resource')`
- **Sensitive data**: Never store plaintext passwords, payment card data, or API keys in DB — use Magento's encrypted config (`backend_model="Magento\Config\Model\Config\Backend\Encrypted"`)
