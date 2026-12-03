---
title: "UX-00 · Протокол приймання AWS staging #431"
description: "Технічні докази приймання ізольованого стенда, перевірки S0–S5 та вимоги до незалежного погодження оператором."
status: active
updated: 2026-12-03
kind: implementation
---

# UX-00 · Протокол приймання AWS staging #431

Date: 2026-12-03 UTC. Status: **TECHNICAL STAGING PREACCEPTANCE — operator witness pending**.

## Межі та ревізії

- Integration PR [#532](https://github.com/Murakhovsky/TerraNova2026/pull/532), source `46e09e230018c80367bd83f77bcdd0e37cd91f8b`, actual smoke-built and deployed checkout `63c168c138b0ad03b286287635dda9df68e64300`.
- AWS project `cos-federation-staging`, loopback port 18081, tenant `federation-staging`, foreign fixture `431-foreign`, isolated database `fed_staging`.
- Two distinct **synthetic** authenticated managers tested independent approval; buyer/non-manager and foreign data negatives. No production or external provider writes. Both rollout flags returned to empty; no continuous worker enabled.
- Staging-only temporary worker enablement applied to a single known queued approved Action per invocation. Historical invalid Action was rejected with admission closed, preserving audit history. No production/main update.

## Докази

| Gate | Evidence | Result |
|---|---|---|
| S0 | [Upgrade](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47207831247), [final component checks](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47209483403) | five healthy containers, exact images, owned volumes, DB and tenant fences, schema/Doctrine status, DI lint, routes; independent host key/host identity witness pending |
| S1 | [Final component checks](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47209483403) | Property native search/get, foreign null/zero and scope-override denial; Sales API and SSR self/tenant query, foreign/direct/empty/buyer denials |
| S2 | [Final component checks](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47209483403) | manager native create and independent readback, same-key replay exactly once; invalid CSRF and buyer produce zero writes |
| S3 | [Positive and approval regression](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47208089842), [partial failure](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47209086038), [component negatives](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47209483403) | invalid/duplicate CSV and forged digest denied; separate Plan and Step approvals; two verified native receipts; one canonical writer; replay no extra writes; real partial duplicate conflict, first receipt retained, second unverified, dead job and manual reconciliation, no replay |
| S4 | [Final component checks](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47209483403), [completed Run](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47208089842), [actual mobile screenshots](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47209554520/artifacts/15774933392) | same Entity/Run and pending batch Result/Process/Expert; buyer denial; 390×844 no horizontal overflow, approval and unknown states visible; offline preserves canonical operation state, reconnect does not mutate, manual entity works without AI, deep link to actual Run PASS [47209871881](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47209871881); [seven screenshots](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47209871881/artifacts/15777115458) |
| S5 | [HTTP → native](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47207831247), [Workflow → Action → native](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47208089842) | matching HTTP correlation ID and native audit, exact same Workflow/Action/native receipt correlation for both new assets |

Positive canonical Run: `run-e13ef0d171502e1cd3861db1`; batch `bulk-576565024fb9f334fb603996`; Action `d3105854a47ee6649632c968e6d887ab`; verified native assets `PROP-D9C2735B285F9D71C41C`, `PROP-7CE0A56F54EEC832C8CE`.

Partial failure batch: `bulk-dfe099cc6883d8a26546c042`; Action `a7d6b63a402e82f9afc35a59435868c3`; first receipt `PROP-8B87F66E5F38F03E8310`. Second row blocked by an actual Native Property conflict created through the human command. The Action is terminal and not replayed; preserved for reconciliation, not silently edited.

Approval defect fix [d222a19a](https://github.com/Murakhovsky/TerraNova2026/commit/d222a19a36baae812c2e06ce80f980f51470e7ec); [unit regression](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47207380637). The original self-approved Action `b4c467475ed58e07ed30fe56601da70b` failed closed with zero native effects and one terminal job attempt.

## Незалежне погодження

Required before issue #431 can be closed: named authorized operator independently verifies host/key and exact staged SHA, test accounts/tenant scope, migration and runtime logs, native receipts, partial-failure evidence and rollback/closed gates. Record operator identity and timestamp in issue #431 and update parent #428. Synthetic reviewers are functional evidence, not operator sign-off. Production release and broader cross-domain readiness remain separate #526 gates.
