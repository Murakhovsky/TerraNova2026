---
title: CUW UX-08/09 — комерційний пілот і кероване приймання
description: Контрольоване продовження спільної гілки A–F, доказові межі UX-08 та безпечна підготовка UX-09.
status: implementing
updated: 2026-11-29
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

## Контроль незалежних доказів UX-09

Команда `php bin/ci/cuw_wave2_release_review.php <SHA> [operator-evidence.json]` перевіряє **формат пакета** за точним комітом: усі 5 workflows, 18 AC, staging tenant, незалежного reviewer, підтверджений відкат, нативний бізнес-результат, рішення щодо Meta. Вхідний JSON не замінює особисту перевірку квитанцій. Навіть повний пакет отримує `EVIDENCE_PACKET_READY_FOR_MANUAL_REVIEW`, **ніколи** `release_authorized=true`.

Без operator-пакета (звичайний CI) команда повертає `BLOCKED`. Runtime CI перевіряє саме це та публікує `release-review.json` поряд із `source-inventory.json`. Для ручної перевірки застосовувати `--strict`, тоді блокування повертає exit code 2. Жодна команда цього пакета не активує worker, Meta/Shopify write, feature flag чи deployment.

## UX-09: маршрутний cutover і критерії GO/NO-GO

1. Інвентаризувати поточні маршрути й старі сторінки через canonical Page Registry, не видаляти legacy до parity.
2. Користуватися **існуючим** `WebFeatureFlags` / `FeatureFlagResolver`; unknown flag заборонений, master-disabled є kill switch. Flag не підміняє Domain module activation чи permissions.
3. Підготувати окремі pilot-tenant overrides, не загальні глобальні ввімкнення, та задокументувати rollback/disable, схему даних і owner.
4. Закрити AC-01…AC-18 із доказами за **точним SHA**, tenant, роллю, оточенням, часом, незалежним reviewer і source receipt. Непройдені пункти залишаються `INDEPENDENT_ACCEPTANCE_PENDING`.
5. Провести #431 S0–S5 зі свідком на ізольованому staging. За відсутності реального worker/постачальника тримати зовнішній ефект BLOCKED і не заповнювати його синтетичним успіхом.
6. Лише після цього окремо розглянути UX-09 Release Candidate і дозвіл на розгортання. Push у `main` не є дозволом на production deployment.

**Стан автоматичного аудиту:** `STATIC_CONTRACTS_PRESENT_LIVE_UNVERIFIED` означає лише, що названі файли, тести й Capability Contracts присутні. `release_authorized` завжди `false`. Немає нового execution store, нового реєстру операцій або агентного обходу Policy. Канонічні виконання й підписання рішення залишаються на вже наявних рівнях.
