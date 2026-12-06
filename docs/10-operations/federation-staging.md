---
title: "Federation: ізольоване тестове середовище"
description: "Правила діагностики Docker, безпечного попереднього аудиту та підготовки Golden 50 без доступу до робочої бази."
status: draft
kind: operations
updated: 2026-12-03
---

# Ізоляція Federation та підготовка Golden 50

## Фактичний стан середовища

Під час незалежного read-only аудиту VPS 16.10.2026 виявлено
контейнери з префіксами `cos-*` та `cos-symfony-*`,
633 МіБ доступної RAM, близько 15 ГіБ вільного диска,
а `cos-worker-1` та `cos-kernel-worker-1` перезапускалися.
Це **не доводить** спільну БД або одночасний запис, але забороняє
вважати середовище підготовленим без додаткової перевірки.

## Діагностика без змін

`python3 bin/ops/cos_docker_fleet_audit.py --inspect-logs`

Команда читає Docker metadata, Compose labels, активні workers,
статус restart та перетини storage/network. Для проблемних workers
аналізує обмежену кількість рядків logs та друкує **тільки категорію**
помилки. Паролі, DSN та повні логи не публікуються. Статуси:
`PASS`, `REVIEW`, `BLOCKED`. Дві Compose-групи з активними
workers дають щонайменше `REVIEW`; crash loop дає `BLOCKED`.
Навіть `PASS` не підтверджує business-level single-writer.

Команда **не зупиняє** контейнери і не змінює БД. Визначати
причину падіння kernel-worker без exit code та діагностики logs
не можна. Для Messenger `--failure-limit=1` здатен створювати
цикл restart після помилок job, але це не доведений root cause.

## Staging без втручання в main

Виділена конфігурація:
`deploy/staging/federation-compose.yml`.
Compose project: `cos-federation-staging`. Окремі MySQL, Redis,
мережа, volumes, application image; зовнішні надсилання та
workers не запускаються. HTTP лише на `127.0.0.1:18081`,
домен `company-os.shop` не використовується. UI отримує той самий
Nginx та AssetMapper, що й основний runtime; staging-only volumes
містять окремі assets, sessions, uploads і QA evidence. Shopify write,
Meta activation, OpenCode, external worker та schedulers вимкнені.

**За замовчуванням staging НЕ запускається.** Для перевірки
доступності ресурсів і сумісності слід виконати:

`bash deploy/staging/guard.sh --inspect`

Guard вимагає щонайменше 2048 МіБ доступної пам'яті,
12288 МіБ вільного диска, відсутності restart loops і
розбіжностей Compose authority. Аудит 16.10.2026 не пройшов вимогу RAM; це історичний результат, не
актуальний показник. Новий read-only workflow
`COS Staging Host Preflight` використовує захищене AWS-з'єднання,
перевіряє ресурси, порт 18081 і Docker fleet без запису даних або
запуску контейнерів. Навіть PASS не є незалежним S0 witness.

Окремий операторський запуск `--start` потребує явного
`COS_FED_STAGING_OPERATOR_APPROVAL=APPROVE_ISOLATED_FEDERATION_STAGING`,
пінованого `COS_FED_STAGING_SHA` та **окремих**
`COS_FED_STAGING_DB_PASSWORD`, `COS_FED_STAGING_ROOT_PASSWORD`,
`COS_FED_STAGING_APP_SECRET`, `COS_FED_STAGING_SPATIAL_SECRET`,
`COS_FED_STAGING_MERCURE_SECRET`, `COS_FED_STAGING_SECRET_MASTER_KEY`.
Guard не читає production .env, відхиляє зайнятий порт, брудний Git checkout,
обидва образи прив’язані до точного SHA.
Робочі секрети, production-dump і зовнішні токени не допускаються.
Ця дія створює **лише окремі staging контейнери**, не мігрує
схему, не створює tenant, не погоджує Actions і не виконує
Golden 50. Рішення щодо подальших міграцій та acceptance
потребує окремої перевірки й дозволу.

## Приймання

Порядок: стабілізація workers → незалежний Docker audit →
перевірка ресурсів та ізоляції → staging rollout → staging
MySQL/tenant → Golden 50 → незалежний evidence bundle →
операторський sign-off → merge. Жоден пункт не можна
замінити зеленим статусом статичних unit/architecture тестів.


## Розгортання на наявному AWS VPS

1. Після успішного read-only preflight власник розміщує окремий чистий
   Git checkout кандидата поза каталогом чинного COS. Не копіювати
   production .env, volumes, backup або DSN.
2. Зафіксувати SHA із PR #532 та всі п'ять green workflows (не підставляти
   старий SHA після змін). Згенерувати шість окремих секретів через
   `openssl rand -hex 32`; зберігати у файлі доступному лише оператору,
   **поза Git**, завантажити їх у середовище поточної shell.
3. Після явного погодження запуску:
   `export COS_FED_STAGING_SHA="$(git rev-parse HEAD)"`,
   `export COS_FED_STAGING_OPERATOR_APPROVAL=APPROVE_ISOLATED_FEDERATION_STAGING`,
   `bash deploy/staging/guard.sh --start`.
   Це тільки запуск окремого Compose, не міграції та не тестові мутації.
4. Перевірити фактичну ізоляцію DB/Redis та статус контейнерів; тільки
   після погодження ініціалізації staging застосувати canonical schema
   migrations у `cos-federation-staging`, засіяти синтетичні tenant A/B,
   manager, окремого reviewer та buyer. Production tenant `default`
   не використовувати.
5. Доступ через SSH tunnel: `ssh -N -L 18081:127.0.0.1:18081 USER@HOST`
   з робочої машини; відкрити `http://127.0.0.1:18081/auth/login`.
   Не публікувати порт 18081, MySQL або Redis назовні.
6. Для зупинки лише staging, залишаючи QA дані:
   `docker compose -p cos-federation-staging --env-file /dev/null -f deploy/staging/federation-compose.yml stop`
   з тим самим staging environment. Не використовувати production Compose.

Runtime містить окремий disposable CI smoke: той самий staging Compose,
локальні fixture secrets, schema migration, HTTP health, login і реальні
AssetMapper CSS/JS. Виконується тільки GitHub-hosted CI і не є доказом
AWS staging acceptance. На AWS залишаються незалежні S0–S5 (#431),
native worker gate і reviewer sign-off.
