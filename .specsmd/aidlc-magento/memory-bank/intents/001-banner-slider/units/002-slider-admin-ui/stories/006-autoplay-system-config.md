---
id: 006-autoplay-system-config
unit: 002-slider-admin-ui
intent: 001-banner-slider
story_type: configuration
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 002-slider-admin-ui
implemented: false
depends_on: []
---

# Story: 006-autoplay-system-config

## User Story

**As a** store admin
**I want** to configure the banner slider auto-play interval from Stores > Configuration
**So that** I can control the slide timing without modifying code

## Acceptance Criteria

- [ ] **Given** I navigate to Stores > Configuration, **When** I expand the MyCompany section, **Then** I see a "Banner Slider" tab with an "Auto-play Interval (seconds)" field
- [ ] **Given** the field has no custom value, **When** I view the config, **Then** the default value of `5` is shown
- [ ] **Given** I set the interval to `3` and save, **When** I reload the config page, **Then** the value `3` is retained
- [ ] **Given** the interval is set to `3`, **When** the storefront slider renders, **Then** the Alpine.js component receives `3000` (milliseconds) as its auto-play interval
- [ ] **Given** I flush the config cache, **When** the page loads, **Then** the new interval value is used

## Technical Notes

- `etc/adminhtml/system.xml` — define section `mycompany_bannerslider`, group `general`, field `autoplay_interval` (type: text, validate: validate-number validate-greater-than-zero)
- `etc/config.xml` — default value: `<autoplay_interval>5</autoplay_interval>`
- Config path: `mycompany_bannerslider/general/autoplay_interval`
- ViewModel reads via `\Magento\Framework\App\Config\ScopeConfigInterface::getValue('mycompany_bannerslider/general/autoplay_interval', \Magento\Store\Model\ScopeInterface::SCOPE_STORE)`
- Passed to Alpine.js as milliseconds: `(int)$interval * 1000`

## Dependencies

### Requires
- None (independent config story)

### Enables
- 003-slider-frontend-hyva (001-viewmodel-and-layout-xml reads this config)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Interval set to 0 | Validation error — must be > 0 |
| Interval set to non-numeric | Validation error |
| Config not saved (default) | Default 5 seconds applied |

## Out of Scope

- Per-slider interval override (site-wide only for MVP)
- Auto-play enable/disable toggle (always on for MVP)
