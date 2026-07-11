---
id: 002-di-preferences-and-acl-root
unit: 001-proposal-domain
intent: 001-immutable-quote-system
story_type: module
status: complete
priority: must
created: '2026-07-11T20:40:00Z'
assigned_bolt: 001-proposal-domain
implemented: true
depends_on:
  - 001-module-skeletons
---

# Story: 002-di-preferences-and-acl-root

## User Story

**As a** developer
**I want** the service contracts declared in the Api module and wired to implementations via di.xml preferences, plus the ACL umbrella root resource
**So that** all consumers (other units, tests, plugins) depend on interfaces only and later granular ACL resources have a parent to attach to

## Acceptance Criteria

- [ ] **Given** the Api module, **When** inspected, **Then** it declares the public service surface as interfaces under `Vendor\SalesProposalApi\Api` and `Vendor\SalesProposalApi\Api\Data` — including `ProposalRepositoryInterface`, `ProposalInterface`, `ProposalItemInterface`, and the `MaterializerInterface` contract (declared here so unit 002 can compile/mock against it before unit 003 delivers the concrete implementation)
- [ ] **Given** `Vendor_SalesProposal/etc/di.xml`, **When** DI is compiled, **Then** every Api interface with an implementation in this unit resolves via a `<preference>` (interface → concrete class) and `bin/magento setup:di:compile` completes with no errors
- [ ] **Given** `MaterializerInterface`, **When** DI compiles in this unit (before unit 003 exists), **Then** compilation still succeeds — no preference is declared for it yet, or it is documented as wired by unit 003 (no dangling preference to a nonexistent class)
- [ ] **Given** `acl.xml` in the Api module, **When** loaded in the admin ACL tree, **Then** a single umbrella resource `Vendor_SalesProposal::proposal` appears under `Magento_Backend::admin` with a human-readable title, and no child resources are declared yet
- [ ] **Given** a class constructed with an Api interface type hint, **When** instantiated through the object manager in an integration test, **Then** the preferred concrete class is injected (constructor injection, no `ObjectManager` usage in module code)

## Technical Notes

- `acl.xml` lives in the **Api module** (`Vendor_SalesProposalApi/etc/acl.xml`) per FR-12 / MSI precedent; children (`::create`, `::manage_items`, `::revoke`, `::view_all`) are added by unit 002 — this story only creates the umbrella parent
- Interfaces are contract-only at this point: full method signatures with native type hints and PHPDoc, but implementations may still be skeletal (fleshed out by stories 004/005/006); keep signatures stable — they are the unit's public surface
- Data interfaces should extend `Magento\Framework\Api\ExtensibleDataInterface` only if extension attributes are needed; for the test scope plain getters/setters with constants for field names (matching db_schema column names) are sufficient
- `MaterializerInterface` circularity resolution is specialist-recommended (see unit brief Notes): contract in Api module now, concrete + preference in unit 003
- Strict types, PSR-12, PHPDoc on every interface and method; nullable types explicit (`?string $customerReference`)
- Tests in the same commit: a lightweight integration test asserting each preference resolves to the expected class via `Bootstrap::getObjectManager()->create(Interface::class)` (ObjectManager allowed in integration-test bootstrap per project standards)

## Dependencies

### Requires
- 001-module-skeletons

### Enables
- 004-proposal-models-and-resources (models implement the Api/Data interfaces)
- 005-proposal-repository (implements `ProposalRepositoryInterface` behind the preference)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Consumer injects `MaterializerInterface` before unit 003 lands | Compiles against the contract; runtime resolution fails only if actually instantiated — acceptable and documented, mocks work in tests |
| Two preferences for the same interface (accidental duplicate) | Caught by `setup:di:compile` / config validation — must not ship |
| Admin role granted only the umbrella `Vendor_SalesProposal::proposal` | Role sees the resource in the tree; no operations exposed yet (children arrive in unit 002) |

## Out of Scope

- ACL child resources per operation and `webapi.xml` routes (unit 002)
- Concrete implementation of `MaterializerInterface` and its preference (unit 003)
- Repository/state-machine implementation bodies (stories 005/006)
