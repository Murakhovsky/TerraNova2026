---
title: CUW Gate 3 — engineering acceptance
description: My Work, Goals, Operations, Domain and AI scope, evidence and release fences.
status: active
updated: 2026-12-02
kind: implementation
---

# Gate 3 · P1 (Roadmap v1.3)

Parent #518; owners #519–#523, cross-cutting #524/#526. Baseline PR #532
`5bc0146ddd43c022a39d936a7ca026de1532362b`. Gate 2 engineering success is
not operator sign-off or enablement. This change set does not alter Domain
ownership, enable production modules, approve external effects or deploy.

## Reuse / adapt / gap

| Workstream | Reuse / adaptation | Evidence contract / remaining gap |
|---|---|---|
| My Work | Existing WebExtensionCatalog activity/notification provider set, canonical OperationsSnapshot approval source, CoreCommandCatalog and WorkspaceShellFactory. New HTML destination /workspace/my-work; Activity Center remains the frame. Today/Inbox links only if Sales provider contributes them. | Bounded tenant-wide overview, no personal cross-domain task ACL or assignee filter; explicit unknown for failed reads. No duplicate approval/mutation authority. Cross-Goal decisions use the same Approval ID. |
| Operations | Canonical Action/Approval/Workflow/Agent/Async/import projection, receipt inspector, recovery workflow, realtime snapshot. | Exact Goal/Run backlink, approval link in My Work, real pending approval proof in UX-00. Privileged audit distinct. Actual reconnect/timeout and human recovery acceptance not inferred from read. |
| Goals | Existing semantic metric picker, native Sales target query, small-plan factory (1–3), independent approval, canonical bridge, trusted evaluation. | Explain desired result first, offer only present executable scenario. Exact run lookup scoped to tenant, not limited recent window; selected context survives mode POST. Same proof IDs/plan version/receipt/evaluation in all modes, collapsed details not hidden authority. Historical evaluation is not a fresh attestation. Owner-only advance UI. |
| Adaptive state | Existing actor+org preferences, resolver, deterministic critical disclosure. | Unknown/corrupt schema safely resets to Result; legacy V1 without schema normalized, explicit user mode/sections retained. Query is filter/selection only, no permission via URL. P1 behavioral recommendations remain advisory, no new profile store. |
| Domains | Existing canonical native Product, Property, Sales order confirmation, Marketing create, Finance budget draft and payment evidence providers; Growth/Capital Markets existing regression. | UX-00 native list/detail, role, replay, exact readback, screenshots light/dark and mobile. Finance actual payment/settlement, live Marketing spend, Property external apply remain blocked absent independent governed execution. |
| AI | Existing tenant-scoped UIContext, HermesWorkspaceAdapter, Marketing owner services / policy and approval, bounded readiness config; existing fresh-tenant browser fixture. | Native read-only history and manual fallback; live Hermes/provider call, token limits read from real deployed config, cancellation and external effect acceptance separately BLOCKED. |
| Connections | Existing Platform Integration Connection/Connector/Credential contracts, EnvironmentCredentialVault, native Sales administration and LLM Settings. | Cross-provider inventory / owner/scope/last-verified read model missing. See connections subtask below. No second connection store or frontend credential resolution. |

## Exact engineering proof

The new CI browser test reuses the existing MySQL canonical Goal fixture. It
actually executes a Sales Action through the worker/admission/receipt path;
the CRM boundary is test-local, writing a real native Sales activity, not a
live CRM provider. The fixture is exported only by an explicit safe flag on
disposable GitHub Actions Compose. Normal integration cases still clean up.
The browser first inspects the native case history, then observes one Goal /
Plan version / canonical Run / Action receipt / stored trusted evaluation in
Expert, Process and Result; compares authoritative identities, proof and
allowed form endpoints; follows the Operations reference back to exact Goal;
checks independent SQL cardinalities before/after, foreign tenant 404 and
buyer/CSRF denial. This proves native engineering, not independent manual
operator/staging acceptance. Any failed or unavailable source remains visible.

Artifact `cuw-gate3-goal-modes-evidence` records source head, tested checkout,
run ID, actual fixture references, checks, automated screenshots and Axe.
Status may be called PASS only after review of exact CI and artifact contents.
Existing Product P7, Property UX-00, Sales, AI and Golden Eight remain regression
gates. No new execution system or second catalog.

## Connections/Settings audit — UI gap under #518/#523

- `Platform/Integration/Model/Connection` already owns organization, connector,
  status, credential reference, external account and metadata; this does not
  prove every domain registers an instance or exposes scopes.
- `Platform/Integration/Contract/CredentialVaultInterface` and
  `Infrastructure/Platform/Integration/EnvironmentCredentialVault` resolve
  environment references and reject expired/invalid material. Never call it
  from UI inventory. Metadata-only read, never secret reference value.
- Sales owns native `MysqlSalesIntegrationAdministration` and
  `SalesIntegrationController`: scoped config, credential-present boolean,
  health check, setup, revision and routes. Existing authorized UI
  `/sales/admin/integrations`; do not replace its policy.
- Product owns Shopify readiness in `ShopifyAccessReadiness` and native
  import/readiness UI; Marketing owns Meta/Hermes readiness; LLM owner surface
  `/admin/settings/llm`. Their readiness is not live proof of an external effect.
- `/admin/settings` explicitly planned Integrations; no proven canonical
  cross-domain list or normalized consent/scopes contract. Do not publish a
  fake Connections route. Create a metadata projection from existing owner
  reads only once tenant ID, owner, scope/permission, credential configured,
  status, last verified readback and capability links are contract-tested.
  Unknown scope/readback = UNVERIFIED. No secrets or connection creation in
  directory. Owner retains rotation/revocation/execution authority.
- Acceptance: absent/disabled module, owner-specific readiness/unknown,
  tenant isolation, permission and safe links; no new credential store.

## Release boundary

G3 is engineering P1 concurrent with P0. Independent operator sign-off,
staging real-worker verification, rollback, live Shopify/Hermes/Meta and
commercial Gate 4 are separately gated. Manual cases are NOT_TESTED until
someone actually performs them; all V1 page-contract QA flags stay unchanged.
