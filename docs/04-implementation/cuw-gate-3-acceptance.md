---
title: CUW Gate 3 — інженерне приймання
description: Обсяг My Work, Goals, Operations, доменів та AI, докази виконання й обмеження релізу.
status: active
updated: 2026-12-03
kind: implementation
---

# Gate 3 · інженерне приймання P1 (Roadmap v1.3)

Батьківське завдання #518; відповідальні #519–#523, наскрізні #524/#526.
Базовий коміт PR #532: `5bc0146ddd43c022a39d936a7ca026de1532362b`.
Інженерний успіх Gate 2 не є підписом оператора або дозволом на активацію.
Цей набір змін не змінює власників доменів, не активує продуктивні модулі,
не погоджує зовнішні ефекти й не здійснює розгортання.

## Повторне використання, адаптація та прогалини

| Напрям | Повторне використання / адаптація | Вимоги до доказів / залишкові прогалини |
|---|---|---|
| My Work | Наявні провайдери активності й повідомлень WebExtensionCatalog, канонічне джерело погоджень OperationsSnapshot, CoreCommandCatalog і WorkspaceShellFactory. Новий HTML-маршрут /workspace/my-work; Activity Center залишається фреймом. Today/Inbox — лише якщо їх надає провайдер Sales. | Обмежений огляд організації, без персонального міждоменного ACL задач або фільтра виконавців; явний невідомий стан при помилці читання. Без дублювання повноважень погодження/змін. Рішення використовують той самий Approval ID. |
| Operations | Канонічна проєкція Action/Approval/Workflow/Agent/Async/import, інспектор квитанцій, відновлення, realtime snapshot. | Точне зворотне посилання Goal/Run, посилання на погодження в My Work, реальне очікуване погодження в UX-00. Привілейований аудит відокремлено. Приймання reconnect/timeout та відновлення оператором не виводиться з читання. |
| Goals | Наявний семантичний вибір метрики, пошук нативних цілей Sales, фабрика малих планів (1–3), незалежне погодження, канонічний міст, довірена оцінка. | Спочатку бажаний результат; пропонувати лише наявний виконуваний сценарій. Точний пошук Run у межах tenant, незалежно від вікна останніх записів; вибраний контекст зберігається через POST режиму. Ті самі ідентичності, версія Plan, квитанція й Evaluation у всіх режимах; згорнуті деталі не приховують повноважень. Історична оцінка не є новою атестацією. Продовження доступне лише власнику. |
| Адаптивний стан | Наявні налаштування actor+org, resolver, детерміноване розкриття критичних станів. | Невідома/пошкоджена схема безпечно скидається до Result; legacy V1 без схеми нормалізується, явний вибір режиму/секцій збережено. Query — лише фільтр/вибір, не дозвіл через URL. Поведінкові рекомендації P1 залишаються advisory; без нового сховища профілів. |
| Домени | Наявні канонічні провайдери Product, Property, підтвердження замовлення Sales, створення Marketing, чернетки бюджету Finance й платіжного доказу; наявна регресія Growth/Capital Markets. | UX-00: нативні список/деталі, роль, replay, точне readback, знімки світлої/темної теми й мобільного вигляду. Фактична оплата/settlement Finance, живі витрати Marketing та зовнішній apply Property заблоковані без незалежного керованого виконання. |
| AI | Наявний tenant-scoped UIContext, HermesWorkspaceAdapter, сервіси власника Marketing, policy та approval, обмежена конфігурація readiness; наявний браузерний fixture свіжого tenant. | Нативна історія лише для читання й ручний fallback; живі виклики Hermes/provider, ліміти токенів за фактичною конфігурацією, скасування та зовнішній ефект приймаються окремо, BLOCKED. |
| Connections | Наявні контракти Platform Integration Connection/Connector/Credential, EnvironmentCredentialVault, нативне адміністрування Sales та LLM Settings. | Міжпровайдерний інвентар / owner/scope/last-verified read model відсутній. Див. підзадачу нижче. Без другого сховища з'єднань або розв'язання облікових даних у frontend. |

## Локальна доменна навігація

Unified Business Workspace використовує лише визначення того активного
провайдера, який володіє поточним workspace, з тим самим tenant/role context.
Глобальний каталог доступний через «Усі контексти» та навігацію Shell.
Довгі локальні індекси (понад вісім пунктів) згортаються у нативний
`details`, без нового CSS, каталогу або зміни авторизації.
UX-00 перевіряє локальні посилання, поточну сторінку, відсутність дублікатів
і доступність глобального каталогу для Sales, Marketing, Finance, Product,
Property, Growth та Capital Markets; для довгих індексів — відкриття,
закриття й мобільну геометрію. Фактичний статус — лише за exact-SHA CI.

## Точний інженерний доказ

Новий браузерний тест CI повторно використовує наявний канонічний MySQL fixture
Goal. Він фактично виконує Sales Action через worker/admission/receipt;
межа CRM є локальною для тесту, записує справжню нативну активність Sales,
а не звертається до живого CRM-провайдера. Fixture експортується лише з
явним безпечним прапором у disposable GitHub Actions Compose. Звичайні
інтеграційні сценарії, як і раніше, прибирають тестові дані.

Браузер спочатку відкриває історію нативного кейса, призначеного його
справжньому менеджеру за чинним Sales ACL. Далі спостерігає один Goal,
версію Plan, канонічний Run, квитанцію Action і збережену довірену Evaluation
у режимах Expert, Process і Result. Порівнює авторитетні ідентичності,
докази й дозволені endpoints форм, переходить через Operations назад до
точного Goal. Незалежний SQL перевіряє кількість записів до/після.
Інший менеджер того самого tenant не успадковує режим власника та не отримує
доступу до його Sales case; перевіряються міжтенантний 404, buyer і CSRF.
Це нативне інженерне приймання, а не незалежне ручне або staging sign-off.
Будь-яке невдале чи недоступне джерело залишається явно видимим.

Артефакт `cuw-gate3-goal-modes-evidence` фіксує source head, тестований checkout,
run ID, фактичні посилання fixture, перевірки, автоматизовані знімки й Axe.
PASS можливий лише після перевірки exact-SHA CI та вмісту артефактів.

Два реальні запуски Runtime завершилися скасуванням за лімітом часу:
[46946761473](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46946761473)
і [46953579338](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46953579338).
У другому MySQL fixture пройшов, але архів містить лише п'ять PNG без
фінального JSON; в обох відсутній черговий dark/mobile знімок.
Це неповний браузерний доказ, не PASS і не доказ дефекту бізнесового стану.
Точну внутрішню точку зависання Chromium не встановлено.

Замість необмеженого очікування завершення анімації тест очікує кінцевий
візуальний стан із дедлайном. Для матриці режим/тема/ширина зберігається
viewport і viewport з фокусом на proof, без повторного full-page resize.
Нативний Sales і Operations мають окремі повносторінкові знімки.
Проміжний JSON атомарно оновлює останню фазу, фактичні checks і provenance;
дедлайни браузера, кроку CI та окремий тест paused CSS transition не
змінюють assertions Goal/Run/ACL/SQL/контрасту. Невдала фаза дає nonzero exit.
Ремонт вважається кандидатом до отримання нового exact-SHA артефакту.

03.12.2026: у [Runtime #47051717687](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47051717687)
для джерела `1de6ee7952f2004ad3d9df971fc539be05703ff1` усі кроки завершились
успішно. Checkout `b3f244c3e9c3cf7ae24719723e451fcd7e4ceffb`, дерево
`d39ac8cf499ec1ef114361eb9449a9a7c3228f98` збігається з деревом джерела.
[Архів G3](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47051717687/artifacts/15692938692)
перевірено за SHA-256 `4685187ffb41a59275886ecf0c07cbef3db249947b1232e1f13f6ba1d06b0132`:
`ok=true`, фаза `complete`, 8 перевірок, 12 візуальних профілів, однакові
проєкції Expert/Process/Result, незмінний незалежний SQL-стан до та після,
ізоляція акторів/tenant, заборона CSRF та buyer, 28 PNG, порожній список
Axe violations. Це доказ у тестовому середовищі MySQL, не ручне приймання.
Окремий [AI read-only артефакт](https://github.com/Murakhovsky/TerraNova2026/actions/runs/47051717687/artifacts/15693294910)
містить 6/6 перевірок, але не LIVE Hermes. Ручний огляд `NOT_TESTED`;
незалежний staging і зовнішні ефекти залишаються заблокованими.

Наявні Product P7, Property UX-00, Sales, AI та Golden Eight залишаються
регресійними перевірками. Без нового виконавця або другого каталогу.

## Аудит Connections/Settings — прогалина UI під #518/#523

- `Platform/Integration/Model/Connection` уже володіє organization, connector,
  status, credential reference, external account і metadata; це не доводить,
  що кожен домен реєструє екземпляр або надає scopes.
- `Platform/Integration/Contract/CredentialVaultInterface` та
  `Infrastructure/Platform/Integration/EnvironmentCredentialVault` розв’язують
  посилання середовища й відхиляють прострочені/невалідні матеріали.
  Не викликати їх із UI-інвентарю. Читати лише метадані, не значення secret reference.
- Sales володіє нативними `MysqlSalesIntegrationAdministration` та
  `SalesIntegrationController`: конфігурація в межах scope, ознака наявності
  credential, health check, setup, revision і routes. Чинний авторизований
  UI `/sales/admin/integrations`; не підміняти його policy.
- Product володіє Shopify readiness у `ShopifyAccessReadiness` та нативним
  UI import/readiness; Marketing — Meta/Hermes readiness; поверхня власника LLM —
  `/admin/settings/llm`. Readiness не є живим доказом зовнішнього ефекту.
- У `/admin/settings` явно заплановано Integrations; канонічний міждоменний
  список і нормалізований consent/scopes contract не доведено.
  Не публікувати фіктивний маршрут Connections. Створювати проєкцію метаданих
  із чинних читань власників лише після контрактних перевірок tenant ID,
  owner, scope/permission, credential configured, status, last verified
  readback та capability links. Невідомі scope/readback = UNVERIFIED.
  Без секретів або створення connections у каталозі. Власник зберігає
  повноваження rotation/revocation/execution.
- Приймання: відсутній/вимкнений модуль, readiness/unknown конкретного
  власника, ізоляція tenant, дозвіл і безпечні посилання; без нового сховища секретів.
- Підзадача #535.

## Межі релізу

G3 — інженерний P1 паралельно з P0. Незалежний підпис оператора,
перевірка реального worker на staging, rollback, живі Shopify/Hermes/Meta
та комерційний Gate 4 приймаються окремими gates. Ручні сценарії залишаються
NOT_TESTED до фактичного виконання; усі прапори QA V1 PageContract незмінні.
