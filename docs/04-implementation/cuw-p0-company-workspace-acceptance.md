# CUW P0 — Company workspace and operational recovery

Scope: T03–T06, T12, T50, T54–T55; regression gates for T01–T02, T49, T51–T53 and T56. This is an implementation candidate, not a declaration of staging or production acceptance.

## Authority
- Company metadata uses `cos_organizations`; ownership and a hashed, expiring invitation are additional identity records. Active organization memberships are the only role authority. A new company is isolated and its founder is its tenant admin, not a deployment operator.
- Self-service members choose an active organization through CSRF-protected POST. The session identifier and CSRF token rotate; the current membership is revalidated on every request. Do not reuse a stale form across a company switch.
- Modules use canonical lifecycle, provisioning and readiness; new organizations do not inherit legacy module defaults. Placeholder modules without runtime are explicitly identified. Activation does not configure or authorize paid external actions.
- Product CSV import remains Preview → independent Plan approval → independent Action approval → canonical Platform Workflow → native result. The batch links to its specific Plan/Run and actual applied Product IDs. Never add a direct apply endpoint.
- Personal My Work reads open native Sales lead/deal scheduled activities by assigned owner and organization. Other sources remain organization activity/notifications/approval projections; no cross-domain task store or fake assignment is introduced.
- Transport recovery distinguishes offline, unavailable and unknown mutation outcome. No automatic mutation replay. Keep input in the open DOM; no sensitive form values in durable browser storage. A fresh canonical read is required before retry. Domain-specific provider or workflow receipts remain authoritative.

## Verification
| Scenario | Candidate evidence |
|---|---|
| T01–T06 | MySQL company ownership, duplicate creation, active membership selection, invitation replay and recipient mismatch, role change/revocation; local runtime browser registration, login, company creation, activation, invitation and switch |
| T12 | Canonical Product CSV native MySQL E2E expanded to ten Products (one has an extra variant); tenant-owned readback and independent approval/receipt assertions |
| T50 | Existing Sales native activities + tenant/owner-scoped read projection; manually compare assigned tasks and canonical entity links |
| T54–T55 | Browser disconnect/reconnect and injected 503; explicit unavailable/unknown state; no automatic mutation replay |
| T49, T51–T53, T56 | Existing suite, added mobile, company selection, duplicate creation and invite replay, platform permission negative checks; manual QA remains required |

CI commands are included in the existing Runtime workflow, not a new workflow:

- `COS_TEST_COMPANY_WORKSPACE=1 php tests/integration/company_workspace_identity_mysql.php` (isolated migrated MySQL).
- `CUW_P0_BASE_URL=http://127.0.0.1:8081 CUW_P0_MUTATION_SAFE=1 CHROME_PATH=... node tests/browser/cuw_p0_company_workspace.mjs` (disposable local runtime).
- Existing approved CSV full-native acceptance, with ten items.

Record exact SHA, environment, independent reviewer, evidence and manual QA verdict in the existing matrix. Do not activate production providers or merge/deploy based on this document alone.
