---
title: CUW Gate 0 — інвентаризація за точним SHA
description: Аудит інтегрованої бази COS, реєстру сторінок, архітектурного графа, спостережуваності та доказів QA.
status: active
updated: 2026-12-02
kind: implementation
---

# CUW Gate 0 — інвентаризація за точним SHA (2026-12-02)

Status: **BLOCKED for acceptance; static remediation prepared; not a release decision.**
Owners: #518 integrator, #524 UX quality, #526 rollout; #525 for cross-domain evidence, #431 for staging.

## Зафіксовані джерела та докази
| Ref | SHA | SQL migrations in app/migrations | Evidence |
|---|---|---:|---|
| main | 10fc649df6aafdca432ec329ebd737f6a4abd1ec | 223 | branch GET |
| #532 integration | 29e6f6b1e0571d914f08a002728bd375cd94cb1f | 224 | [CI](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46372438674), [Runtime](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46372438708), [Frontend](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46372438655), [Docs](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46372438658), [L2](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46372438627): all successful |
| #533 navigation (base #532) | 23a0bc85c70b87aeb4be3e1c413b96526ca6000e | 224 | [L2](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46430187769) only; other four workflows not observed |

Both PRs draft, unmerged. #532 adds 20261127_009060_marketing_analyst_remote_run.sql; #533 adds no SQL. Runtime log [job](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46372438708/job/141692148663) proves all 224 named SQL files applied in empty CI DB, not a production migration. No deployment, no provider writes. CI/Runtime/Frontend/Docs PR base-branch filters only main and feat/sales-domain-completion: stacked #533 lacks full CI; require full exact combined head at G1. Never inherit #532 PASS onto #533 or its remediation child.

## Маршрути, інформаційна архітектура та QA
Static source census from symfony/config/routes.yaml (707 definitions) and symfony/config/routes/*.yaml (13 named path definitions + two vendor route imports _autocomplete and _components). 720 defined routes, runtime expansion of imports not counted/verified. Same filter as ExperienceRouteInventory on named definitions: 157 candidates; before fix 152 Page Contracts + 5 exemptions, no unmatched, orphan, duplicate or path mismatch. After fix: 150 contracts + 7 exemptions; two JSON endpoints moved to exemptions; root Architecture remains HTML. The legacy prefix-based test matching could mistake cos_web_architecture_graph for cos_web_architecture; exact word/line matching prevents that. Static parsing is not Symfony runtime execution. #532 CI runtime inventory independently reported 155 candidates, 150 contracts, 5 exemptions, zero missing/mismatched. IA-01 main: 153/148/5; new 4 candidates include operations, finance budget draft, workspace map, public sitemap. Contract status is not manual QA.

Frame: /workspace/search and /workspace/ai (AI also has full workspace mode via query). JSON: /cos/architecture/graph and /cos/architecture/health; export/asset/aliases/callbacks excluded from HTML pages via explicit reasons. Public sitemap /sitemap and manager/authorized /workspace/navigation are implemented definitions, not production verified. #533 grouped navigation/palette shares ProviderBackedShellNavigation and WebExtensionProviderRegistry; public catalog paths are parameterized/expanded, not another set of Symfony route definitions. Do not count 125 catalog destinations as 125 extra routes.

[One existing Manual QA Matrix](https://docs.google.com/spreadsheets/d/1pvykTCpAPjbAmCrQB0Uzu2-NMrteDeJTzXWbAAr2nTw/edit) — route-code unique, exact SHA; old archive retained. Add 13 definitions, classify four surfaces and response types; separate target-only GAP rows with no invented URLs. Record manual QA as NOT_TESTED/PASS/FAIL/BLOCKED; candidate URL does not prove deployed availability. Record declared/registered/tenant available/authorized/UI ready/execution verified separately. 471 rows in existing cos-cuw-e-experience-coverage.csv, 245 TYPED_SOURCE, 226 DECLARED_TYPED_UNVERIFIED; all runtime states UNVERIFIED. Generator can produce different defined labels (TYPED/DECLARATION_ONLY) — reconcile on full CI, not silently change counts. Existing catalog CSV is not a second canonical registry.

## Інвентар доменів
15 module.php manifests. 12 declare runtime service: capital_markets, diagnostic, documents, federation, finance, growth, marketing, product_management, property, real_estate, sales, service. Construction, HR, Procurement have null runtime services (declared only). Default enabled: diagnostic, property, real_estate, sales, service; the rest default false. Defaults and service declarations are not actual tenant activation. Eight domain WebProviders: CapitalMarkets, Diagnostic, Finance, Growth, Marketing, ProductManagement, Property, Sales. Shell has role gates and provider set filters ActiveModuleResolver snapshot. RuntimeUIActionProvider projects persisted actions; OperationsRecoveryActionProvider is separate platform provider; Finance and Sales entity-specific actions use human-command bindings. Action/nav declaration census is source-only; runtime context and permission checks independently required.

## Architecture Intelligence: повторне використання, адаптація та прогалини
Canonical implementation: app/Infrastructure/Visualization/Architecture/ArchitectureGraphProvider.php, CrossDomainArchitectureGraphProvider.php, ArchitectureGraphHealthAnalyzer.php, ArchitectureImpactAnalysisService.php, symfony/src/Infrastructure/Visualization/ArchitectureGraphProviderFactory.php, bin/federation-impact.php, cos:architecture:smoke, /cos/architecture. Do not add catalog. #532 exact runtime job logs: 1068 nodes, health healthy/0 issues, system projection 525 nodes/560 edges; cross-domain dependency audit 38 canonical contracts, 0 explicit legacy debts; initial impact test and graph invariant test passed. No measured current-head runtime distribution. Health checks topology, not completeness. Fallback can silently use static graph when registry unavailable: report source/mode explicitly.

| Coverage | Decision | Evidence / gap |
|---|---|---|
| Domain + Kernel | REUSE | ModuleCatalog manifest version/schema, enabled_by_default, kernel constraints, dependencies. Runtime module nodes additional; dependency ownership does not show tenant enablement. |
| Capability | REUSE/ADAPT | Manifest contribution owns capability; typed version/lifecycle/tests metadata where present. Missing typed version, execution binding edge and permission/evidence mapping must remain unknown. |
| Cross-domain contract | REUSE/ADAPT | Consumer/provider and namespace owner, contract version/range, schemas, tenant semantics, compatibility tests; requires/provides/owns. Contract ID hashes interface, conflicting consumer/provider rejects multi-consumer declarations; do not assume arbitrary fan-out tracked. |
| Event, Agent, Action, Rule, Policy, Handler | REUSE/ADAPT | Runtime module contributions plus trigger/produce/govern/handled_by/proposes. Agent versions/prompt/schema; referenced_only event/action placeholders are unknown ownership, not proven producers. Runtime registry may fall back. |
| Command | GAP | No command node in vocabulary; action/handler not general human Command/Query binding. Reuse canonical Capability binding + command registry. |
| Workspace/UI | ADAPT | Service/extension_point nodes for web contributions, no individual workspace, PageContract, route or UIAction node or edge; read existing PageRegistry/provider metadata, no duplicate catalog. |
| Test | ADAPT | Capability tests and contract compatibility_tests metadata; not test nodes or complete consumer mapping. Verify test file existence and baseline execution, avoid false coverage. |
| Dynamic imports, SQL, reflection, external adapter calls | GAP | Static declared graph cannot discover them all; unknown is not zero. |

Existing vocabulary types kernel/domain/capability/contract/event/rule/action/policy/agent/service/handler/extension_point. Relations contains/depends_on/requires_contract/provides_contract/owns/contributes/contributes_to/triggers/produces/governs/handled_by/proposes. Impact service reverses only depends_on/requires_contract/handled_by; owner attribution and recommended tests, unknown nodes; verdict UNKNOWN_REQUIRES_CONTRACT_TESTS, coverage DECLARED_STATIC_EDGES_ONLY. CLI builds static registry with no runtime modules; exit 2 on unknown IDs is input warning, not CI failure policy for changes. Need file→node mapping and producer/consumer coverage, explicit fallback indicator, source evidence in projection. No blanket claim of complete graph.

## Спостережуваність — статична модель та докази виконання
| Edge | Existing evidence | Remaining verification |
|---|---|---|
| Goal → approved Plan → canonical Run/Step | #532 runtime step 50 Federation canonical Goal-to-Outcome MySQL E2E; approved Plan adapter 47; durable store 45 | Real tenant/Goal IDs and immutable run/step identity/authorization on candidate |
| Run/Step → Action | #532 MySQL Action receipts, worker predecessor receipts, action admission 46–54 | Cross-tenant/retry/denial evidence on exact candidate; do not infer from declared dependencies |
| Run/Step → Agent | Agent trace table, MysqlAgentTraceRepository joins runId and tenant-scoped correlationId; Engineering trace storage test | trace repository findByCorrelationId selects a run, not complete multi-run edge census; persisted explicit Run/Step/Agent IDs and no missing edges |
| Action/Agent → Integration | HTTP CorrelationId/ExecutionContext, integration/Action telemetry, scoped receipt test | External request/response IDs and safe redacted provider readback (Shopify/Meta/Hermes), actual causal link not established by timestamp or shared ID |
| Action → Outcome | FederationOutcomeOriginRecorder requires running first attempt, approved action target, org, atomic native write; contract targets capital_markets research & documents signatures; #532 Goal E2E and Sales/Growth/Engineering receipt tests | Fleet-wide outcomes, provider confirmation, reconciliation, business measurement; don't treat Workflow success as Goal success |

No live execution trace retrieved on #533; no end-to-end trace percentage. Collect tenant-scoped correlation ID plus immutable Goal/Plan/Run/Step/Action/Agent/provider/outcome IDs, receipts, timestamps and integrity evidence; missing links explained. No PII/secrets in evidence. Existing audit and workflow stores are canonical.

## Політика інженерного аналізу впливу
Existing blocking CI checks remain: DAS-001 ownership/direct binding/domain boundary, cross-domain contract audit & compatibility, workflow/federation single writer/receipt/migration safety, strict Experience Registry, tenant/access and browser contracts. Report and named focused contract tests required for changes to confirmed typed Capability/contract version/input/output/tenant semantics (producer+declared consumers), domain dependency/ownership and binding boundary, Action/Workflow authority or schema migration (receipt, retry and isolation), and HTML route/PageContract/exemption/provider linkage (strict registry and nav/access). Determine scope from actual changed files, manifest/contract IDs and proven declared edge; test results gate CI, report presence/validated schema can gate once wired. Do NOT gate builds on unverified impact graph reachability, unknown IDs, hidden SQL/reflection, absent workspace/command/test links, or unmeasured trace. Advisory impact with named unknowns; explicit reviewer/test fallback. No new blocking graph rule introduced by G0.

## Докази та дефекти
Downloaded and inspected navigation artifact [15355417493](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46372438708/artifacts/15355417493): checks.json 7 PASS; operations-result/process/expert-390.png synthetic #532 baseline. [Product browser](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46372438708/artifacts/15355351951), [Golden 8](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46372438708/artifacts/15354674713), [Wave 2 static](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46372438708/artifacts/15354363718), [Federation static](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46372438708/artifacts/15355201522): artifact metadata checked, contents not independently inspected. Exact #533 screenshot/browser artifact not available from observed workflows; #533 description local checks are claims, not an exact CI artifact.

| ID | Owner | Severity | Status | Closure |
|---|---|---|---|---|
| G0-01 | #518 | P0 | PATCHED pending CI | Architecture JSON pair corrected and exact-match regression; rerun strict inventory on candidate |
| G0-02 | #518/#526 | P0 | BLOCKED | full combined CI, runtime expanded routes and browser evidence required |
| G0-03 | #524/#526 | P0 | BLOCKED | exact candidate desktop/mobile/role screenshots, accessibility, manual QA |
| G0-04 | #518/#525 | P1 | GAP | command, UI/workspace, explicit test nodes/mappings, multi-consumer topology and unknown/fallback visibility |
| G0-05 | #525/#526 | P0 | BLOCKED | actual live correlation/provenance and external side-effect evidence, not synthetic pass |
| G0-06 | #523/#526 | P0 | BLOCKED | per-tenant module/permission/Capability activation/readiness; 471 rows unknown |
| G0-07 | #518/#524 | P1 | GAP | target IA including Settings/Connections/Decisions/Insights beyond current navigation; no fake URLs |
| G0-08 | #518 | P1 | GAP | generator CSV status labels/source mismatch; execute canonical generator and compare on CI |
| G0-09 | #524 | P2 | REVIEW | #532 390px screenshot fixed bottom nav overlays mid-form in full-page capture; verify interactive scroll/last control and #533 changes rather than assume defect |
| G0-10 | #526 | P0 | BLOCKED | deployed SHA, migrations on staging DB and independent acceptance #431 |

Static audit and controlled changes do not authorize merge or deploy.
