# CUW Wave 2 — P1 native commercial acceptance continuation

Scope: existing integration branch / PR #532; no new runtime, no CI workflow, no production provider operation. This package continues the native P1 journey begun in cb8943d6.

## Implemented paths and evidence required

| Pilot cases | Native path | Acceptance evidence |
| --- | --- | --- |
| T15–17 | Lead Workspace uses authoritative full_name, editable unlinked inquiry, tenant-scoped Sales write, linked customer edit via Client Case, conversion reuses matching person and rejects contradictory email/phone match. Existing Deal pipeline. | Browser: create/replay/read/edit/deny invalid and linked edits/convert distinct inquiry to same customer. Runtime and manual QA still required. |
| T18–21, T53 | Sales order native form supports 1–10 ordered quote lines. Independently read every product variant and exact order line, integer money sum, tenant-owned Deal, native lifecycle reservation/release and documentary proposal. | Browser: two lines, exact total, receipt/replay, reservation and cancellation product balance. Real payment or refund is not inferred. |
| T28–31, T56 | Finance draft linked to real Marketing campaign; activation/reservation submitted as canonical Actions under explicitly required approval policy. Worker rechecks matching action, independent unexpired Approval and live participants inside Finance transaction; ledger retains cap/revision checks. No provider spend. | Browser: CSRF, pending proposal/replay, self-approval denial, independent manager, canonical queue, native revision and ledger readback, over-limit rejected. |
| T33–36, T40, T42 | Existing semantic Goal KPI/deadline and bounded native Sales task planner. Focused plan opens prefilled 1–3 operations; changes are new immutable plan versions, approval does not transfer. | Browser: original/new version both proposed, no Run; existing Result/Process/Expert parity tests. Manual fallback does not claim Hermes execution. |
| T20–21, T32 | Documentary payment registration/reconciliation via existing canonical Goal/Workflow proposal, separate from bank/provider payment. | Browser: registration proposal and replay if configured, otherwise fail closed without money mutation. Actual independently approved execution + reconciled native receipt required for acceptance. |

## Remaining acceptance boundaries

- P1 is **not** a release sign-off or proof of every manual T01–T57 scenario. Run the existing CI suite and inspect the exact commit, then execute manual QA in the approved staging company. Do not use a provider-side operation in acceptance without a separate operator gate.
- Actual Shopify access/import and duplicate checks (T13–14), certified Hermes assistance (T35), paid campaign/provider result and verified metrics (T22–27), actual cost/payment/refund evidence and settlement (T20–21, T30–32), native confirmed-sales outcome and the real integrated T57 journey require the corresponding sandbox credentials, independent approval and verified receipts. The small task planner and budget reserve do not prove ten sales.
- Existing Goals execution admission remains fail-closed per tenant; no UI toggle enables the worker, no approval bypass, no fake metrics.
- No workflow changes; one integration commit/push should launch the normal checks. The prior Runtime browser failed on missing lead title, despite successful creation/replay. New CI must prove the corrected readback and downstream cases.
