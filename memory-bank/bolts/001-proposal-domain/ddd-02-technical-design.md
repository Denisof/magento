---
stage: design
bolt: 001-proposal-domain
created: 2026-07-11T21:25:00Z
---

## Technical Design: proposal-domain (bolt 001 — skeletons + DI wiring + ACL root)

Scope: the concrete file-level design for stories 001-module-skeletons and
002-di-preferences-and-acl-root. Persistence and behavior design land in bolts
002/003; this bolt establishes the module boundary, the complete Api contract
surface, and the wiring every later bolt plugs into.

### Architecture Pattern

**Magento service-contract architecture with an Api/implementation module split**
(core convention, e.g. `Magento_InventoryApi` / `Magento_Inventory`):

- `Vendor_SalesProposalApi` — contracts ONLY: data interfaces, service interfaces,
  exceptions, webapi.xml + acl.xml (added by unit 002). No models, no logic.
  Third parties and sibling units depend on this module alone.
- `Vendor_SalesProposal` — the domain implementation; declares di.xml preferences
  binding every Api interface to its concrete class.
- Rationale: stable public surface (project rule "public service surface as
  interfaces in Api/ namespace"), headless-ready, and unit 002 can compile against
  `MaterializerInterface` before unit 003 implements it.

### Layer Structure

```text
┌─────────────────────────────────────────────┐
│ Vendor_SalesProposalApi                     │  Contracts (this bolt)
│   Api/            service interfaces        │
│   Api/Data/       data interfaces           │
│   Api/Exception/  domain exception types    │
├─────────────────────────────────────────────┤
│ Vendor_SalesProposal                        │  Implementation (bolts 002-003)
│   Model/          entities, resources, repo │
│   Model/Proposal/ StateMachine              │
│   Service/        domain services           │
│   Observer/ Cron/ Event payloads            │
│   etc/            di.xml, acl.xml, ...      │
└─────────────────────────────────────────────┘
```

### File Plan — story 001 (module skeletons)

```text
app/code/Vendor/SalesProposalApi/
├── registration.php              # ComponentRegistrar::MODULE, Vendor_SalesProposalApi
├── composer.json                 # vendor/module-sales-proposal-api, type magento2-module,
│                                 #   php ^8.1, magento/framework; autoload PSR-4 + registration.php
├── etc/module.xml                # <module name="Vendor_SalesProposalApi"/> (no sequence)
└── Api/ Api/Data/ Api/Exception/ # interfaces (story 002 content, same commit series)

app/code/Vendor/SalesProposal/
├── registration.php
├── composer.json                 # requires vendor/module-sales-proposal-api, magento/module-quote (later bolts)
├── etc/module.xml                # <sequence><module name="Vendor_SalesProposalApi"/></sequence>
└── etc/di.xml                    # preferences (story 002)
```

- Load order guaranteed by `<sequence>` in the implementation module — Api first.
- `.gitignore` at repo root already excludes generated/, var/, vendor/; verify
  `.DS_Store` and IDE dirs are covered before the first commit (project git rule).
- Git: create branch `feature/immutable-quote-system` from main before any commit;
  commit 1 = Api skeleton, commit 2 = implementation skeleton + wiring (Conventional
  Commits, e.g. `feat(proposal): add SalesProposalApi module skeleton`).

### Contract Design — story 002 (interfaces + preferences + ACL root)

`Vendor\SalesProposalApi\Api\Data`:

- `ProposalInterface` — typed getters/setters for every aggregate field from the
  domain model (incl. `getTermsAcceptedAt(): ?string`, `getActivatedAt(): ?string`,
  `getFees(): FeeInterface[]`, `getCreatedById()/getCreatedByType()`); constants for
  field names and the six status values (single source for `ProposalStatus`).
- `ProposalItemInterface` — sku, qty, negotiatedPrice, sortOrder, rowTotal.
- `FeeInterface` — label, amount, taxClassId (backing storage: `custom_fees` JSON —
  an implementation detail invisible at the contract level).
- `ProposalSearchResultsInterface extends SearchResultsInterface`.

`Vendor\SalesProposalApi\Api`:

- `ProposalRepositoryInterface` — get, getList(SearchCriteriaInterface), save,
  delete, deleteById, `getByQuoteId(int $quoteId): ?ProposalInterface`.
- `ProposalManagementInterface` — create, addItems, removeItem, open, revoke,
  `enable(int $proposalId, bool $acceptTerms): ProposalInterface` (impl: unit 002).
- `MaterializerInterface` — `materialize(int $proposalId): CartInterface`
  (impl: unit 003).
- `CartLockGuardInterface` — `assertMutable(CartInterface $quote, string $operation): void`
  (impl: unit 004).

`Vendor\SalesProposalApi\Api\Exception` (all extend Magento `LocalizedException`
family via domain base):

- `ProposalException extends LocalizedException` — domain base
- `InvalidTransitionException extends ProposalException`
- `ProposalValidationException extends ProposalException` — carries `error_code`
- `ProposalLockedException extends ProposalException` — thrown through core-plugged
  methods; base keeps `@throws LocalizedException` compatibility

di.xml preferences (`Vendor/SalesProposal/etc/di.xml`) — one `<preference>` per Api
interface → implementation FQCN (repository, management, materializer, guard, data
models, search results). Implementations for materializer/guard/management land in
later units, but classes are stubbed as thin `\RuntimeException('not implemented')`
throwers ONLY if `setup:di:compile` requires resolvable targets — preferred design:
declare preferences in the unit that ships the implementation (002/003/004) and keep
this bolt's di.xml to what bolt 002-003 implement (repository + data models).
**Decision**: preferences ship WITH their implementations; this bolt's di.xml
declares only comments/structure. Avoids dead stubs and keeps `di:compile` green at
every cut line (test's "submittable at any point" constraint).

acl.xml (in the Api module, MSI precedent):

```xml
<resource id="Vendor_SalesProposal::proposal" title="Sales Proposals"/>
```

Children (`::create`, `::manage_items`, `::revoke`, `::view_all`) are added by unit
002 alongside webapi.xml in the same file.

### API Design

None exposed in this bolt (routes are unit 002). The contract signatures above are
the API's compile-time shape.

### Data Model

None created in this bolt (db_schema.xml is bolt 002, per story 003's approved
column list incl. `terms_accepted_at`, `activated_at`, `custom_fees` JSON).

### Security Design

- ACL umbrella root registered here so unit 002's granular children have a stable
  parent; no route exists yet, so no exposure surface is added.
- Exception messages via `__()` phrases; no internal state leaked in messages.

### NFR Implementation

- **Submittable-at-any-cut-line**: both modules enable cleanly with zero tables and
  zero routes; `setup:upgrade` + `setup:di:compile` green after this bolt alone.
- **Scalability claim**: contract level already encodes the consolidation —
  `FeeInterface[]` and T&C/expiry/PO accessors on ONE aggregate interface.

### Integration Points

- `magento/framework` **and `magento/module-quote`**: `MaterializerInterface` and
  `CartLockGuardInterface` type-hint `Magento\Quote\Api\Data\CartInterface`, and
  ADR-003 places both contracts in this bolt — so the Api module's composer.json
  requires `magento/module-quote` from the start. (Corrected during Stage 5 review:
  an earlier draft of this section claimed framework-only, which the code correctly
  contradicts.)

### Verification (Stage 4 exit checks for this bolt)

1. `bin/magento module:status` → both modules enabled, Api sequenced first
2. `bin/magento setup:upgrade && bin/magento setup:di:compile` → green
3. `vendor/bin/phpcs --standard=PSR12 app/code/Vendor` → clean
4. Interfaces reflect every domain-model field incl. T&C (`getTermsAcceptedAt`)
