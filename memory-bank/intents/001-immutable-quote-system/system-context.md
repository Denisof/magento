---
intent: 001-immutable-quote-system
phase: inception
status: context-defined
updated: 2026-07-13T15:03:02Z (revision 2 — enabled/accepted lifecycle split, disable flow)
---

# Immutable Quote System - System Context

## System Overview

A Sales Proposal service embedded in a Magento 2.4.7 monolith as three modules
(`SalesProposalApi` contracts, `SalesProposal` domain, `SalesProposalHyva` frontend).
Sales representatives compose proposals with negotiated prices via REST; customers
view and activate them; activation materializes a native Magento quote that a single
`CartLockGuard` keeps immutable through checkout. The proposal domain touches core
Magento at exactly two seams (materializer, guard) and is otherwise self-contained.

## Actors

- **Sales Representative / ERP Integration** (Human / System): Creates and manages
  proposals via the sales-plane REST API (admin token or OAuth integration token).
  API-only — no admin UI in v1.
- **Registered Customer** (Human): Lists, views, enables, disables, and re-enables own
  proposals via the customer-plane REST API (`/mine`, customer token) or the Hyvä
  storefront; completes standard checkout on the locked cart, or leaves it ("Resume
  normal shopping") and returns later. Guests are out of scope.
- **Cron Scheduler** (System): Triggers the expiration transition (`open → expired`).
- **Magento Checkout Engine** (Internal system): Consumes the materialized quote;
  produces the order. Never re-implemented — pricing, tax, and totals stay native.

## External Integrations

- **Magento Quote/Checkout subsystem** (internal seam): `ProposalMaterializer` writes
  native quotes (`setCustomPrice`), `CartLockGuard` intercepts mutation endpoints,
  fee collector joins the totals pipeline before tax, SalesRule evaluation excluded.
- **Magento Webapi + Backpressure framework** (internal seam): REST routing, two auth
  planes, ACL; native sliding-window rate limiter wired via di.xml (FR-13).
- **Redis** (infrastructure): Counter backend for the backpressure limiter
  (`backpressure/logger/type=redis` in env.php). Without it the limiter is inert
  (fail-open) — deployment requirement, not a code dependency.
- **No third-party systems.** No external payment/email/ERP integration in v1;
  customer notifications explicitly out of scope.

## Data Flows

### Inbound
- Sales plane: proposal CRUD + lifecycle commands (JSON over REST, service-layer
  validation, granular ACL, rate-limited).
- Customer plane: list/view/enable/disable own proposals (JSON over REST or Hyvä
  controller POST with form_key; ownership validated in service layer, rate-limited).
- Cron tick: expiration sweep (indexed `expires_at + status` batch update).

### Outbound
- Materialized native quote (items with converted custom prices, fees, link via
  `materialized_quote_id`) handed to Magento checkout.
- Domain events (`salesproposal_*`, typed payloads) for any observer.
- Structured JSON audit lines to `var/log/sales_proposal_audit.log` (who/what/when/
  IP/result); operational log kept separate.
- Order linkage: `order_id` recorded on the proposal at `enabled → ordered`.
- Cart focus switches (enable / disable / re-enable) are stored, audited state
  transitions on the aggregate (`enabled ⇄ accepted`, revision 2): at most one
  `enabled` proposal per customer; disable restores the customer's most recent
  ordinary kept cart (or a fresh empty one).

## Context Diagram

```mermaid
C4Context
    title System Context - Immutable Quote System (Sales Proposal)

    Person(sales, "Sales Rep / Integration", "Composes proposals (REST, admin/OAuth token)")
    Person(customer, "Registered Customer", "Views & activates proposals; checks out")
    System(proposal, "Sales Proposal Service", "Vendor_SalesProposalApi / SalesProposal / SalesProposalHyva")
    System(magento, "Magento Checkout Engine", "Quote, totals, tax, order placement (native)")
    System_Ext(redis, "Redis", "Backpressure rate-limit counters")
    System(cron, "Cron Scheduler", "Expiration sweep")

    Rel(sales, proposal, "Manages proposals", "REST /V1/sales-proposals")
    Rel(customer, proposal, "Lists / views / enables", "REST /mine + Hyvä storefront")
    Rel(proposal, magento, "Materializes locked quote; guards mutations; fee collector")
    Rel(customer, magento, "Standard checkout on locked cart")
    Rel(magento, proposal, "order-placed observer → status ordered")
    Rel(cron, proposal, "open → expired")
    Rel(proposal, redis, "Sliding-window counters", "fail-open")
```

## High-Level Constraints

- Magento 2.4.7 platform (Backpressure framework, CSP, PHP 8.1+); Hyvä theme for
  the frontend module; deliverable is a set of Magento modules on branch
  `feature/immutable-quote-system` — no separately deployed service.
- No modification of core tables; no foreign keys into core tables; proposal data
  lives in the module's own aggregate (2 tables).
- Prices in website base currency; `currency_code` snapshot for integrity only.
- Simple products, registered customers, single-website deployment (v1 scope).
- GraphQL, Multishipping, B2B NegotiableQuote coexistence, notifications: out of
  scope, documented with extension paths in ARCHITECTURE.md.

## Key NFR Goals

- Proposal read ≤ 2 queries; guard check ≤ 1 indexed query, request-cached.
- 2 auxiliary tables replace the 8–10 micro-table legacy pattern; new metadata
  feature = 1 column, no new JOIN.
- Atomic materialization (full rollback on any failure or total mismatch);
  idempotent re-enable; fail-open rate limiter.
- Complete audit trail: every state change, blocked mutation, and 429 as one
  structured JSON line.
