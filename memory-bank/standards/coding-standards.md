# Coding Standards

## Overview

Code style, patterns, and quality standards. Full normative text:
`.claude/CLAUDE.md` (this file is the construction-agent summary; CLAUDE.md wins on
any conflict).

## Code Quality

- PHP 8.1+, `declare(strict_types=1);` first statement in every PHP file
- PSR-12 (`vendor/bin/phpcs --standard=PSR12` clean before commit)
- Type hints on ALL params and returns incl. `void`; explicit nullable (`?Foo`);
  no `mixed` unless unavoidable
- PHPDoc on every class and public method (purpose line; `@param`/`@return` only
  when they add information, e.g. array shapes)
- Cyclomatic complexity < 10 per method — extract before it grows
- SOLID; depend on interfaces; constructor injection ONLY (`ObjectManager`
  forbidden outside generated factories/proxies and integration-test bootstrap)
- Public service surface = interfaces in `Api/` namespace wired via di.xml
  preferences

## Exceptions

- Domain-specific exceptions only — never bare `\Exception` from domain code
- ALWAYS chain the cause: `throw new DomainException(__('...'), $e);` — never
  swallow, never `__($e)`

## Architecture

- Entity status changes go through ONE dedicated state machine/service — nothing
  else writes state fields
- Every significant domain action dispatches an event and writes an audit record
- Cross-cutting decisions live in ONE service; plugins/controllers delegate in
  ≤3 lines
- No core-table modifications; no FKs into core tables; extension data in the
  module's own aggregate
- Repositories implement the full contract (get, getList(SearchCriteria), save,
  delete, deleteById); direct SQL only inside resource models with justifying
  comment
- Plugins: stateless, never mutate `$subject`, never plug same-module classes

## Security

- Validate input at the service layer (not only webapi)
- Granular ACL, one resource per operation; customer routes `self` + explicit
  ownership validation in service layer
- Frontend POST: form_key + CsrfAwareActionInterface; template output via `$escaper`
- Rate limiting on module REST routes (system.xml-configurable), 429 + Retry-After
- Audit log every state-changing/blocked action: who/what/when/IP/result as JSON
  lines (PSR-3, dedicated file)

## Performance

- No N+1: collections and batch lookups
- Every query pattern index-backed, declared in db_schema.xml
- Request-scope identity map for repeated entity/permission lookups; any app-level
  cache needs explicit invalidation strategy or documented no-cache decision

## Observability

- PSR-3 only (injected `LoggerInterface`); no `error_log`/`var_dump`
- Separate operational log and audit log (structured JSON)
- Log context arrays, not interpolated strings

## Testing

- Unit tests ≥80% coverage of Model/ + Service/, covering legal AND illegal paths
- Integration tests: repository CRUD + SearchCriteria + real-Magento behavior
- API tests per endpoint: happy path, 401/403 per plane, 400 validation, 429,
  cross-customer denial
- PHPUnit green before every commit; never commit failing/skipped-out tests

## Git

- Branch `feature/immutable-quote-system`; small coherent commits (code + its
  tests together); Conventional Commits, imperative, ≤72-char subject
- Never mention AI in commits/comments; no Co-Authored-By; proper .gitignore
  (no generated/, vendor/, var/, IDE files, .DS_Store)
