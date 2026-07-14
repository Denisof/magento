---
name: magento-payments
description: >
  Magento payment integrations: payment gateway architecture, custom payment
  methods, vault (stored payment methods), and 3D Secure (Cardinal).
allowed-tools: Read, Grep
user-invocable: false
---


Answer questions about Magento payment integration development.

## Sections

### payment-gateway/ — Core Payment Gateway Architecture (9 files)
- `index.md` — gateway structure and supported operations
- `payment-gateway-structure.md` — component architecture
- `gateway-command.md` — command definition and execution
- `command-pool.md` — command pooling
- `request-builder.md` — building payment requests
- `gateway-client.md` — client (HTTP/Transfer) implementation
- `response-validator.md` — response validation
- `response-handler.md` — response processing
- `error-code-mapper.md` — error code mapping

### base-integration/ — Building a Custom Payment Method (8 files)
- `index.md` — step-by-step payment method development
- `module-configuration.md` — payment module config (config.xml, module.xml)
- `payment-option-config.md` — payment method options
- `facade-configuration.md` — facade pattern for payment methods
- `formblocktype.md` — payment form rendering
- `payment-action.md` — authorize, capture, void actions
- `admin-integration.md` — admin area payment configuration
- `get-payment-info.md` — payment info retrieval

### vault/ — Stored Payment Methods (9 files)
- `index.md` — vault overview
- `module-configuration.md` — vault module dependencies
- `vault-payment-configuration.md` — vault configuration
- `vault-di.md` — DI setup for vault
- `enabler.md` — customer vault opt-in
- `payment-token.md` — token storage and processing
- `token-ui-component-provider.md` — frontend token components
- `customer-stored-payments.md` — customer token management
- `admin-integration.md` — admin vault usage

### cardinal.md — EMV 3D Secure Authentication

## Instructions

1. For general payment questions → start with payment-gateway/index.md
2. For "how to create a payment method" → read base-integration/ in order
3. For "how to save cards" → read vault/ section
4. For 3DS questions → read cardinal.md
5. Provide full integration examples showing XML config + PHP classes.
6. Cite source file paths.
