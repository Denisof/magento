---
intent: 001-banner-slider
phase: inception
status: complete
created: 2026-03-06T00:00:00Z
updated: 2026-03-06T00:00:00Z
---

# Units: Banner Slider

## Decomposition Strategy

Three units, each independently buildable. Backend data layer first, then admin UI, then Hyva frontend (both UI units depend on the data layer but not on each other).

## Units

### Unit 001: slider-data-layer
- **Purpose**: Module foundation — DB schema, Slider/Banner models, repositories, service contracts, FPC cache tag integration
- **Unit Type**: `module`
- **Assigned FRs**: FR-1 (data), FR-2 (data), FR-9, FR-10
- **Dependencies**: None (first unit)
- **Bolt Type**: `ddd-construction-bolt`

### Unit 002: slider-admin-ui
- **Purpose**: Magento Admin grids and forms for Slider/Banner management, ACL, menu, system config for auto-play interval
- **Unit Type**: `admin-ui`
- **Assigned FRs**: FR-1 (UI), FR-2 (UI), FR-3, FR-8
- **Dependencies**: `001-slider-data-layer` (repositories, models)
- **Bolt Type**: `simple-construction-bolt`

### Unit 003: slider-frontend-hyva
- **Purpose**: Hyva storefront slider — ViewModel/Block, layout XML, widget integration, Alpine.js component, text overlay, responsive styling
- **Unit Type**: `frontend-hyva`
- **Assigned FRs**: FR-4, FR-5, FR-6, FR-7
- **Dependencies**: `001-slider-data-layer` (repositories, models)
- **Bolt Type**: `simple-construction-bolt`

## FR-to-Unit Mapping

| FR | Description | Unit |
|----|-------------|------|
| FR-1 | Slider Management (Admin) | 001-slider-data-layer (model) + 002-slider-admin-ui (UI) |
| FR-2 | Banner Management (Admin) | 001-slider-data-layer (model) + 002-slider-admin-ui (UI) |
| FR-3 | Banner Image Upload | 002-slider-admin-ui |
| FR-4 | Text Overlay Support | 003-slider-frontend-hyva |
| FR-5 | Storefront Slider Component | 003-slider-frontend-hyva |
| FR-6 | Multiple Slider Instances | 001-slider-data-layer (arch) + 003-slider-frontend-hyva (Alpine scoping) |
| FR-7 | Widget & Layout XML Integration | 003-slider-frontend-hyva |
| FR-8 | Auto-play Configuration | 002-slider-admin-ui (system config) + 003-slider-frontend-hyva (consumed) |
| FR-9 | FPC Cache Integration | 001-slider-data-layer |
| FR-10 | Sort Order & Status | 001-slider-data-layer |

## Dependency Graph

```
001-slider-data-layer
        │
        ├──► 002-slider-admin-ui
        │
        └──► 003-slider-frontend-hyva
```

Both `002` and `003` can be built in parallel after `001` is complete.

## Execution Order

1. **001-slider-data-layer** — no dependencies, build first
2. **002-slider-admin-ui** — requires 001 complete
3. **003-slider-frontend-hyva** — requires 001 complete (can run parallel with 002)
