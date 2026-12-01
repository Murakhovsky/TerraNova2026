---
title: COS Experience V1 — transition from Golden 8 to Unified Workspace QA
description: Збережені межі приймання та перехід від Golden 8 до єдиного frontend QA.
status: active
updated: 2026-12-01
kind: architecture
---

# Golden 8: archival and transition

**2026-12-01 owner decision:** Golden 8 is archived as an independent development / acceptance program. The October runbook is preserved at `archive/documentation/03-architecture/golden-8-acceptance-2026-10-22.md`; original [PR #410](https://github.com/Murakhovsky/TerraNova2026/pull/410) was closed unmerged.

The active UI program is [Unified Workspace #518](https://github.com/Murakhovsky/TerraNova2026/issues/518). Design System & Quality [#524](https://github.com/Murakhovsky/TerraNova2026/issues/524) owns the common quality criteria and regression foundation; target page identities and scope come from the current Information Architecture and Page Contracts. Manual QA Matrix and UX-09 own route-by-route human acceptance, including the current domain surfaces, not a fixed historical list of eight. Existing Golden page IDs/tests remain regression baselines until mapped and safely replaced. Growth UX-003 stays OPEN in #411 until resolved or explicitly reclassified by an owner decision; UX-005/006 stay open.

## Common acceptance criteria retained from Golden 8

- Primary user task succeeds using actual authorized domain actions; read back native outcomes and receipts, including error/duplicate/tenant negatives, as applicable.
- Clear hierarchy, content, status, next action, keyboard access, visible focus, responsive layout without hidden actions/overflow. Verify applicable loading, empty, error, denied and unknown states.
- Preserve six separate human quality dimensions (Functionality, UX, Visual, Responsive, Accessibility, Content), each at least 4/5; no averaging away defects. P0/P1 defects and unresolved blockers prevent acceptance.
- Use desktop, tablet, mobile and compact mobile where applicable (1440×900, 768×1024, 390×844, 320×700). Capture reviewer, exact deployed SHA, URL, actor/tenant, browser, viewport, test scenario, observed outcome, artifact/log and retest.
- Separate automated QA and operator acceptance. Never fabricate `ACCEPT`, `human_acceptance=true`, or `V1_READY`.

## Current executable boundary (unchanged)

Archiving a roadmap is NOT authorization to disable or bypass existing checks. The machine-consumed Golden registry, checklist, decisions, evidence ingestion, strict release checks and EX-005 migration guard remain in force until an independently verified successor gate is implemented through the CUW integration/UX-09. No release/mass migration may proceed based on this document alone. Update the code and compatible tests in the existing frontend integration, not a second registry or parallel release pipeline.

## Preserved Product UX governance

Complete non-human preparation: route and Page Contract inventory, personas, journeys, terminology, UX Debt and Design System Gap registries, browser/functional/responsive/accessibility evidence, deterministic migration planning, release-scope correctness and agent context. 

`DEPRECATED`, `SUPERSEDED` and `EXEMPT` contracts remain visible in history and excluded from active P0/P1 denominators.

`cos:experience:product-governance --strict` retains persona, journey, terminology and manifest integrity checks. Open UX debt, generic copy and priority inflation are findings, not acceptance.

Golden 8 archival does not change Golden 50 or any production/staging acceptance, authorization, deployment, or worker admission conditions.
