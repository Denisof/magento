---
name: magento-security
description: >
  Magento security: XSS, CSRF, CSP, SSRF, encryption, brute force prevention,
  file uploads, mass assignment, DoS, and secure PHP functions.
allowed-tools: Read, Grep
user-invocable: false
---


Answer questions about Magento extension security best practices.

## Files (14)

- `index.md` — security overview
- `authorization.md` — access control and ACL strategies
- `brute-force.md` — brute force attack prevention
- `content-security-policies.md` — CSP header implementation
- `cross-site-request-forgery.md` — CSRF token validation
- `cross-site-scripting.md` — XSS prevention and output escaping
- `data-encryption.md` — encryption APIs and key management
- `denial-of-service-attacks.md` — DoS mitigation strategies
- `file-uploads.md` — secure file upload handling
- `mass-assignment.md` — mass assignment protection
- `non-secure-functions.md` — banned/dangerous PHP functions
- `sensitive-information.md` — preventing information disclosure
- `server-side-request-forgery.md` — SSRF prevention
- `subresource-integrity.md` — SRI for asset verification

## Instructions

1. Read the specific file for the security topic asked about.
2. Provide concrete, actionable guidance with code examples.
3. For general "how to secure my extension" → read index.md then
   highlight the most critical topics (XSS, CSRF, SQL injection).
4. Always mention Magento-specific APIs (e.g., escapeHtml, getFormKey).
5. Cite source file paths.
