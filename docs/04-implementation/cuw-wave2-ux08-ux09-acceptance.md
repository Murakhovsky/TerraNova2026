---
title: CUW UX-08/09 — комерційний пілот і кероване приймання
description: Контрольоване продовження спільної гілки A–F, доказові межі UX-08 та безпечна підготовка UX-09.
status: implementing
updated: 2026-12-03
kind: implementation
---

# UX-08/09: порядок інтеграційного приймання

[Батьківська задача #518](https://github.com/Murakhovsky/TerraNova2026/issues/518), [UX-08 #525](https://github.com/Murakhovsky/TerraNova2026/issues/525), [UX-09 #526](https://github.com/Murakhovsky/TerraNova2026/issues/526), [стейджинг #431](https://github.com/Murakhovsky/TerraNova2026/issues/431), [єдиний PR #532](https://github.com/Murakhovsky/TerraNova2026/pull/532).

Джерело вимог: COS Unified Workspace Master Spec v1.0 §18 R6, §19 UX-08/09, §20 Definition of Done, §21 AC-01..AC-18. Продовження йде **тільки** у `integration/cuw-wave2-unified-20261127`. Без жодного припущення, що успішна CI-компіляція доводить доступність зовнішніх API, права tenant або результат реального бізнесу.

## Виконана інженерна підготовка

- A–F об'єднані в одну Git-історію; UX-04/05/06/07, п'ять бізнесових доменів і дизайн-система використовують спільну модель.
- Складені UX-05 Operations/Goals/AI/Business навігація, канонічний Page Registry та відокремлений рівень дозволів.
- За точним перевіреним комітом `04947e7f9375ca0372e620db5468e7e8fce13032` CI, Runtime, Frontend, Documentation і L2 завершилися успішно. Наступні коміти обов'язково проходять **свої** перевірки, без успадкування статусу.
- UX-06 браузерний тест увімкнено на disposable Compose з випадковими обліковими записами у `default` (прив'язка login через `COS_ORGANIZATION_ID`) та окремим чужим tenant для перевірки ізоляції. Він не викликає Hermes та не створює зовнішніх дій.
- Команда `php bin/ci/cuw_wave2_pilot_inventory.php <40-символьний-SHA>` читає чинні доменні маніфести, файли адаптерів та назви перевірок. JSON-артефакт `cuw-wave2-static-acceptance` додається до Runtime CI. **Це аудит коду, не свідчення інтеграційного LIVE.**

## UX-08: R6, послідовність бізнесового пілоту

| Крок | Поточна межа автоматичної перевірки | Що потрібно для незалежного приймання |
| --- | --- | --- |
| Shopify каталог | READ_ONLY контракт/мок | Окремі credentials тестового магазину, tenant і нативні Product/Variant readback |
| Shopify замовлення | READ_ONLY адаптер/тести | Часове вікно, джерело, native Order ID та власник даних |
| Growth opportunity | CODE_ONLY | Доказ зв'язку конкретного продукту/замовлення з реальною можливістю |
| Marketing кампанія | READ_ONLY доменний контракт | Доменний Campaign ID та перевірена належність tenant |
| Hermes пропозиція | CODE_ONLY | Керований агентний запуск, обмеження токенів і окреме людське рішення |
| Finance бюджет | CODE_ONLY | Approved envelope, валюта, ліміт, reservation та незалежний reviewer |
| Meta activation | **BLOCKED** | Ізольований Meta test account, сертифікована операція, approval, one-shot claim, receipt і reconciliation |
| Sales evidence | CODE_ONLY | Підтверджений native Sales outcome, а не сам факт виконання запиту |
| Finance evidence | CODE_ONLY | Provider spend, зіставлення currency/window/attribution, незалежне звіряння |
| Operations | CODE_ONLY | Реальні run/action/approval receipts, кореляція, deep link, unknown outcome |
| Goals | CODE_ONLY | Вимірюваний target, baseline, доказ і збережена trusted evaluation |

Межі `CODE_ONLY` та `READ_ONLY` не є сертифікацією живих API. Якщо Meta не готова, пілот зупиняється на read-only/approved draft; жоден екран не має називати кампанію «активованою».

## Gate 4: спільний контекст кампанії

Згідно з COS UI/UX Consolidated Roadmap v1.3, Gate 4 / FE-08, незалежне приймання #525 залишається окремим від P0 Product і P1 Workspace. В одній чинній сторінці `/marketing/campaigns/{id}` додано огляд кроків R6. Він відображає лише прочитані нативні записи та прогалини. Не створено альтернативного каталогу, реєстру кореляції, командного шлюзу, таблиць, маршрутів або механізму дозволів. Жоден запис не змінюється під час звіряння.

| Крок / власник | Повторне використання / адаптація | Межа та невстановлене |
| --- | --- | --- |
| Shopify / Product, Sales | Чинні read-only Shopify адаптери, окремі інтеграційні моки та перевірка власника Product; огляд R6 не викликає провайдера | LIVE магазину, свіжа відповідь і зв'язок того самого зовнішнього Product/Order не встановлені; BLOCKED |
| Product Management | Нативний `MarketingProductDraftCheckService`; точні Product/Variant ID, ревізія та належність до списку посилань кампанії; відкриття наявної картки | READ_ONLY нативної чернетки; ціна, склад, URL, доступність для реклами не випливають з посилання. Зв'язок рядка Order з активним Product не доведено |
| Growth / Marketing | Чинна Campaign Workspace, нативний Campaign ID, owner і ревізія | READ_ONLY кампанії; зв'язок конкретної Growth opportunity із джерелом магазину BLOCKED |
| Ручна Creative / Proposal; Hermes | Чинні форми нативної Creative і Proposal та самостійне рішення іншого менеджера; окремий контракт агентного approved Goal | Ручний сценарій у CI — SIMULATED, Hermes LIVE BLOCKED. Прийнята рекомендація не є дозволом на рекламний запуск |
| Finance | `finance.budget.envelope.get` через CanonicalCapabilityGateway; точний tenant / source_domain / source_ref, валюта вибраного Paid Plan, ліміт/reserved/committed у minor units | READ_ONLY нативного бюджету; чернетка не означає ACTIVE, reservation чи незалежний paid approval. Різні валюти не агрегуються |
| Meta / виконання | Чинні сервіси Paid Plan, Policy/Approval, worker, native operation journal; окремі інтеграційні тести із fake provider | LIVE, worker admission, витрати і зовнішній ефект BLOCKED. За невизначеного ефекту потрібна звірка, а не автоматичний повтор |
| Sales | `marketing.attribution.commerce.inspect` через канонічний шлюз; точний Campaign/Plan/Order/UTM, дата нативного placement, канал, джерело, event ID і SHA-256 доказу | READ_ONLY факту placement; operator-recorded UTM не є провайдерським attribution або доказом причинності |
| Marketing / Finance результат | Перехід до чинного `/marketing/performance` з точним Campaign/Plan, датою та Order; нативний capture receipt і independently queried commerce report | SIMULATED захоплення доказу у CI; collected cash, recognized revenue, ROAS та net profit не випливають з вартості placement |
| Operations / Goals | Наявні журнали тільки вибраного Paid Plan, посилання на справжні Action ID і чинний Goals workspace | READ_ONLY журналу за наявності; кореляцію всього R6 з одним Goal/Run, live receipt і trusted outcome не підтверджено |

Вибір чужої кампанії або недоступного плану не може змішувати докази. Невалідний явний Paid Plan не перетворюється на ширший Campaign-only звіт; оператор бачить блокування та явне повернення до кампанії. Нативний Product і бюджет/замовлення звіряють власні дозволи; приховане або відсутнє джерело не підмінюється нульовим показником. Різні бюджети й валюти не сумуються, до зовнішніх API не надсилаються запити.

### Автоматичний доказ на одній кампанії

Чинний браузерний сценарій `tests/browser/ux00_r1_r2_r3.mjs` розширено, а не створено другу QA-базу. У disposable MySQL tenant створюються реальні нативні Product/Variant, Campaign, Finance draft і Sales Order, в якому оператор записує точний UTM цієї кампанії. Перевірки: нативна Creative, ручна Proposal і заборона самопогодження — окремий менеджер із тієї ж організації приймає рекомендацію; незалежне читання записаного reviewer; атрибуція та повтор із тим самим receipt; сума placement у EUR без підтвердженого платежу, revenue/ROAS і причинності; бюджет залишається DRAFT із нульовими reservation та commitment; чужа кампанія, недоступний plan і buyer відхиляються. Це не є тестом того самого Shopify-замовлення або незалежним операторським погодженням.

Артефакт наявного Runtime workflow — `ux00-r1-r2-r3-evidence`: файл `r6-commercial-journey.json` із SHA голови PR, commit і tree checkout, run ID, tenant, actor/reviewer, нативними ID, event ID, SHA-256 доказу, часом, валютами та межами; чотири знімки панелі й чотири окремі знімки viewport (390/1440, light/dark) та знімок receipt. Його успіх можна зафіксувати лише після отримання та перевірки exact-SHA CI-артефакту. Статичний пакет показує наявність джерел проєкції, але завжди має `runtime_evidence=NOT_PROVIDED`. Завантаження PHP manifest ізольовано від змінних циклу; тест звіряє всі 11 ідентифікаторів R6, щоб manifest не змінив назву кроку. Доменні MySQL перевірки Shopify, Product, Marketing analyst, paid lifecycle та settlement, Sales→Marketing залишаються окремими контрактами, не доказом одного LIVE ланцюга.

Перший exact browser-артефакт `4cc172ffed60f1c952502cbb544a3decfc577a5b` ([Runtime #46951139126](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46951139126/artifacts/15643214062)) містить 63 пройдені перевірки, зокрема нативні readbacks на одній кампанії, незалежну ручну рекомендацію та всі чотири знімки розмірів/тем без переповнення панелі. Повний Runtime не пройшов: HTTP 200 після POST атрибуції не змінив попередній екран через Turbo, тому квитанцію не підтверджено. Форми з прямою серверною квитанцією тепер явно використовують `data-turbo="false"`, а CI перевіряє маркер і в HTTP-відповіді, і в реальному DOM. Окремі viewport screenshots додаються через перекривання довгого element screenshot закріпленою навігацією оболонки; це обмеження формату знімка, а не доказ невидимості блоку під час прокручування. Стан нативної атрибуції після цієї зміни має пройти новий exact-SHA тест; попередній збій не зараховано як PASS.

### Незалежні прогалини та порядок дозволів

На основі `1de6ee7952f2004ad3d9df971fc539be05703ff1` усі п'ять workflow
завершились успішно. [R6 архів](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47051717687/artifacts/15692883842)
перевірено за SHA-256 `75e9fa380a712d6283ae22ad1a33f092134880964df5c4d44b088990f432ab22`;
`r6-commercial-journey.json` пов'язаний із тим самим checkout/tree, що й
[інвентар](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47051717687/artifacts/15692919708).
Native capture `mkat-c8b499764f7850f54fea5e4b`, бюджет DRAFT, reserved/committed 0,
placement 1200 EUR minor units, `NO_EVIDENCE` finance, recognized revenue/ROAS null.
Це лише disposable CI, не LIVE R6. [G2 Product](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47051717687/artifacts/15692578556)
містить нативний stock 5→7, replay без дублювання, CSV staged без catalog writes;
CSV apply, Shopify та ручне приймання не доведені цим браузерним сценарієм.
Інвентар: 158 HTML, 151 PageContract, 7 exemptions, 0 V1-ready. Ці моменти
не переносяться як результат на наступний SHA.

- #525, Product/Sales/Integration owners: окремо звірити дозволений Shopify test store, tenant, scopes, source time, native Product/Variant і Order ID; не підставляти UTM з іншого джерела.
- #525, Growth/Marketing owners: перевірити зв'язок source observation → конкретна Opportunity → Campaign/Proposal; за відсутності погодженого Hermes маршруту — ручна пропозиція з явним джерелом.
- #525, Finance/Marketing owners: погоджений Paid Plan, валютне вікно, ліміт, незалежний reviewer, reservation, one-shot Action і невід'ємні caps. Не виконувати provider write, доки не сертифікований live адаптер і не видано окреме операторське погодження.
- #525, Sales/Finance owners: точне нативне замовлення, окремий платіж або settlement receipt, перевірений фінансовий період та джерело; recognized revenue/ROAS потребують належного обліку й достатньої атрибуції.
- #518/#524/#526: evidence graph від Goal/Run/Action до нативного результату лише там, де справді встановлений зв'язок. Незалежний reviewer і #431 staging S0–S5 залишаються NOT_TESTED до фактичного приймання.
- **Gate 4 LIVE / release: BLOCKED.** Немає дозволу на live credentials, витрати, activation, запуска зовнішнього worker, rollout чи merge. Незалежний статус фіксується у чинній Manual QA Matrix; не переносити попередній CI PASS на новий SHA.

## Контроль незалежних доказів UX-09

Команда `php bin/ci/cuw_wave2_release_review.php <SHA> [operator-evidence.json]` перевіряє **формат пакета** за точним комітом: усі 5 workflows, 18 AC, staging tenant, незалежного reviewer, підтверджений відкат, нативний бізнес-результат, рішення щодо Meta. Вхідний JSON не замінює особисту перевірку квитанцій. Навіть повний пакет отримує `EVIDENCE_PACKET_READY_FOR_MANUAL_REVIEW`, **ніколи** `release_authorized=true`.

Без operator-пакета (звичайний CI) команда повертає `BLOCKED`. Runtime CI перевіряє саме це та публікує `release-review.json` поряд із `source-inventory.json`. Для ручної перевірки застосовувати `--strict`, тоді блокування повертає exit code 2. Жодна команда цього пакета не активує worker, Meta/Shopify write, feature flag чи deployment.

### Gate 5: окреме приймання першого нативного Product Workspace (Roadmap v1.3)

Два незалежні обсяги UX-приймання не потребують LIVE R6, Shopify або AI:

| Обсяг | Потрібний ручний доказ на staging | Не входить до обсягу |
| --- | --- | --- |
| `P0_NATIVE_PRODUCT_READ` | G1 Shell, навігація й Tabler-огляд; нативний Product list/detail/variants/pricing/inventory; дозволи й чужий tenant; порожні/помилкові стани, AI-down; мобільність, клавіатура, локаль, теми, Sales/Property read regression; #431 S0/S1/S4/S5 | Усі нативні мутації, worker admission, зовнішні ефекти; не закриває #431 S2/S3 |
| `P0_NATIVE_PRODUCT_WRITE` | Усі read-сценарії, #431 S2/S3, CSV preview, одна дозволена нативна команда Product з незалежним readback, CSRF/replay без дублювання, Sales/Property mutation regression, підтверджений окремий нативний worker gate | Зовнішні ефекти, LIVE Hermes/Meta, Shopify write, ширший P1/GA |

В обох випадках межа Shopify — тільки `READ_ONLY` з доказом або `BLOCKED`; Hermes і Meta залишаються `BLOCKED`. Невідомий результат не переходить у PASS. Сценарії — підмножина ручної QA Matrix за G1/G2, а не новий Page Registry або нова модель дозволів. Незалежний reviewer звіряє #431, фактичні PageContracts, склад pilot tenant, усі маршрутні рядки обраного обсягу, мінімальну оцінку кожної з шести людських категорій **≥4/5**, відсутність P0/P1 дефектів і Tabler reference review; посилання на єдину [Manual QA Matrix](https://docs.google.com/spreadsheets/d/1pvykTCpAPjbAmCrQB0Uzu2-NMrteDeJTzXWbAAr2nTw/edit) є обов'язковим джерелом, не заміною доказів.

Новий явний параметр `--scope` обирається незалежно від JSON. Без параметра працює незмінений повний контракт UX-09 (18 AC та R6). Вивід `SCOPED_EVIDENCE_READY_FOR_MANUAL_REVIEW` **лише** означає достатню структуру обмеженого пакета; `full_ux09_acceptance` і `domain_release_readiness` залишаються `NOT_ASSESSED`. Це не обходить чинні Golden Eight gates, Product P7/DAS-001, #431, не оновлює PageContract/readiness і не дає дозволу на merge, прапорець або деплой. Повний P1, R6 LIVE і GA не отримують статус з цього пакета.

```bash
php bin/ci/cuw_wave2_release_review.php <40-hex-source-SHA> operator-evidence.json \
  --scope=P0_NATIVE_PRODUCT_READ --strict
# Після окремого дозволу й реального нативного readback:
php bin/ci/cuw_wave2_release_review.php <40-hex-source-SHA> operator-evidence.json \
  --scope=P0_NATIVE_PRODUCT_WRITE --strict
```

Формат `cos.cuw.wave2.scoped_operator_evidence.v1`:

- `scope`, `candidate_sha`, `candidate_tree_sha`: повний SHA голови джерела та дерева. Усі п'ять `pipelines` (`name`, `source_sha`, `tested_checkout_sha`, `tested_tree_sha`, `conclusion`, `evidence_url`, `performed_at`) повинні мати успіх і те саме дерево. PR merge checkout не видається за deployed commit; reviewer перевіряє оригінали CI та дерево. Якщо дерева різні — потрібен новий точний запуск.
- `operator_witness`: `source_sha`, `deployed_sha` (точна кандидатна ревізія), `deployed_tree_sha`, `environment: staging`, ізольований `tenant` (не `default`), `operator`, `operator_role: manager`, відмінний `independent_reviewer`, `rollback_exercised`, `feature_flag_default_off`, `tenant_override_only` (усі true), `evidence_url`, `performed_at`. Прапорці використовують чинні `WebFeatureFlags` / `FeatureFlagResolver`, не записи цього валідатора.
- `boundaries`: `shopify: READ_ONLY|BLOCKED`, `meta: BLOCKED`, `hermes_live: BLOCKED`, `external_writes: false`, `external_worker_admission: false`, `native_mutations` (false для read, true для write), `native_worker: DISABLED|OBSERVED_AUTHORIZED` відповідно до обсягу, `evidence_url`, `performed_at`. Комерційний пакет R6 тут неприпустимий.
- `qa_matrix_review`: `scope`, `source_sha`, `tenant`, `independent_reviewer`, `scope_route_count`, `reviewed_route_count` (однакові додатні числа за фактичною матрицею), `open_p0_p1_defects: 0`, `tabler_visual_reviewed: true`, `minimum_page_scores` (`functionality`, `ux`, `visual`, `responsive`, `accessibility`, `content`, кожне 4 або 5; мінімум для всіх рядків, не середнє), `evidence_url`, `performed_at`.
- `scenario_evidence`: усі `required_scenarios` із порожнього звіту відповідного обсягу рівно по одному; кожен має `id`, `result: PASS`, `source_sha`, `environment: staging`, `tenant`, `independent_reviewer`, `evidence_type: NATIVE_READBACK|BROWSER_E2E|HUMAN_OBSERVATION`, `evidence_url`, `performed_at`. Скриншот та нативний receipt звіряються за матрицею; запис тестового fixture не можна переносити у staging.
- Тільки write: `native_readback` з `source_sha`, `tenant`, `independent_reviewer`, `capability_id`, `authority_receipt_id`, `native_record_id`, `replay_no_duplicate: true`, `evidence_url`, `performed_at`. Не зберігати секрети, приватні дані покупців або повний payload.

Час доказу: ISO 8601 із часовою зоною, посилання HTTPS. Валідатор не завантажує посилання і не підписує приймання. Runtime публікує окремий звіт **BLOCKED** для кожного обсягу без ручного пакета. Неповний, дубльований, іншої ревізії, самооцінений або зовнішній пакет не проходить навіть структурну перевірку. Незалежний reviewer має підтвердити всі записи, повний обсяг IA та оригінальні джерела. Наступні P1/R6/GA залишаються під чинним повним UX-09 контрактом до власного окремого приймання.

## UX-09: маршрутний cutover і критерії GO/NO-GO

1. Інвентаризувати поточні маршрути й старі сторінки через canonical Page Registry, не видаляти legacy до parity.
2. Користуватися **існуючим** `WebFeatureFlags` / `FeatureFlagResolver`; unknown flag заборонений, master-disabled є kill switch. Flag не підміняє Domain module activation чи permissions.
3. Підготувати окремі pilot-tenant overrides, не загальні глобальні ввімкнення, та задокументувати rollback/disable, схему даних і owner.
4. Закрити AC-01…AC-18 із доказами за **точним SHA**, tenant, роллю, оточенням, часом, незалежним reviewer і source receipt. Непройдені пункти залишаються `INDEPENDENT_ACCEPTANCE_PENDING`.
5. Провести #431 S0–S5 зі свідком на ізольованому staging. За відсутності реального worker/постачальника тримати зовнішній ефект BLOCKED і не заповнювати його синтетичним успіхом.
6. Лише після цього окремо розглянути UX-09 Release Candidate і дозвіл на розгортання. Push у `main` не є дозволом на production deployment.

**Стан автоматичного аудиту:** `STATIC_CONTRACTS_PRESENT_LIVE_UNVERIFIED` означає лише, що названі файли, тести й Capability Contracts присутні. `release_authorized` завжди `false`. Немає нового execution store, нового реєстру операцій або агентного обходу Policy. Канонічні виконання й підписання рішення залишаються на вже наявних рівнях.
