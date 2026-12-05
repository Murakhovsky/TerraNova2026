---
title: ADR — Канонічний Shell UX-01
description: Повторне використання Symfony UI.
status: isolated-pilot
updated: 2026-12-02
kind: architecture
---

# ADR — Канонічний робочий простір UX-01

Повторно використовуємо Symfony SSR, Twig, Turbo, Stimulus і дизайн-токени COS. Окремий маршрут /workspace/unified наслідує workspace_shell.html.twig та показує тільки зареєстровані tenant-enabled WorkspaceDefinition. Пошук через GlobalSearchService використовує справжні Application ReadModels, а не створює Goal або мутацію.

Tabler залишається кандидатом, але не runtime dependency: до встановлення необхідно окремо перевірити ліцензію конкретної версії, dependency/compatibility з Bootstrap, Turbo, accessibility і регресію. Новий frontend framework не вводимо.

Маршрут opt-in, legacy URL збережені; rollback = вилучення нового entry/route. Зареєстрований Workspace не означає execution-verified. Відсутність перевіреного AI/realtime handshake зафіксована як UX-01 gap.

## Перевірка мобільного оформлення

Сторінка UX-01 використовує вже встановлений Appearance Stimulus controller для світлої/темної теми та comfortable/compact щільності. Реальний Playwright сценарій перевіряє viewport 390×844, відсутність горизонтального переповнення, перемикання обох параметрів та повернення у світлу тему. Скриншот зберігається в ізольованому CI; результат на новому SHA повинен бути перевірений окремо від попереднього PASS.

## Доступність Command Palette

Стандартний `Ctrl/Cmd+K` відкриває ту саму командну палітру; фокус переходить у поле пошуку. `Tab` зберігає фокус усередині активного діалогу, `Escape` закриває його й повертає фокус до джерела виклику. Елемент має зв’язок `aria-controls`; окремий Playwright тест перевіряє keyboard open/focus/close.

## Мовний контракт

Залишаємо один канонічний `cos_web_locale_switch` і Symfony Translator. Нові мітки UX-01 мають ключі `uw.*` із каталогами UK/EN, назви Domain Workspace перекладаються лише для UI через `|trans`. Відсутні нові клієнтські словники. Playwright перевіряє перемикання English → Українська зі збереженням поточного маршруту і справжнього tenant context.

## Tabler spike, ліцензія та сумісність (20.11.2026)

Перевірено офіційні [Tabler README](https://github.com/tabler/tabler), [releases](https://github.com/tabler/tabler/releases) і [документацію](https://docs.tabler.io/ui/getting-started).

- Ядро Tabler доступне за **MIT**, але bundled `dist/libs` мають **власні ліцензії**. ApexCharts v5+ має окрему dual/commercial модель; повний пакет із графіками не вважати автоматично MIT-only.
- У Tabler 1.6.x Bootstrap 5.3.8 вбудований у Tabler source/JS, а не є незалежним npm peer dependency. Додавання повного JS bundle до наявних COS Bootstrap/Turbo/Stimulus ризикує подвійним init, конфліктами style variables і lifecycle hooks.
- Release notes фіксують **вилучення Turbo integration**. Це окрема інтеграційна несумісність із server-first UX, а не причина відмовлятися від CSS-патернів.
- Браузерна мінімальна підтримка Tabler 1.6.x, заявлена upstream: Chrome 123, Firefox 128, Safari 17.5. Це не заміна реального CI проти цільових браузерів COS.

**Рішення UX-01:** не підключати `@tabler/core` runtime, CDN, ApexCharts/third-party bundles або другу Bootstrap копію. Наявний COS Design System / Twig Components / Tokens є канонічним. Допустимий подальший вибір лише ізольованих візуальних primitives після license review, CSP/security audit та Playwright parity. Таким чином Tabler spike завершено рішенням **ADAPT DESIGN, NOT RUNTIME** без new dependency, що зберігає rollback та Symfony UX контракти.

## Уточнення візуального рішення (02.12.2026, COS-UI-STD v1.1 / COS-CUW-ROADMAP v1.3)

**Статус:** запропонована реалізація в PR #532; погоджене 01.12 продуктове рішення — Tabler UI як візуальна основа Workspace. Не прийняття середовища. Попереднє рішення «ADAPT DESIGN, NOT RUNTIME» діє для залежностей та execution ownership. Це additive evolution цього ADR, а не другий стандарт.

### Інвентар сумісності та рішення G0

Перевірений базовий код: `65ec5f804c7d1af54d06664d81bb86ecc1a06acd`; п'ять workflow PASS, історичний [runtime inventory](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46859282630/artifacts/15591869405), [navigation](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46859282630/artifacts/15594996032) та [Golden Eight](https://github.com/Murakhovsky/TerraNova2026/actions/runs/46859282630/artifacts/15595110541). Вони не є доказами нового skin.

- **FIXED REFERENCE:** `@tabler/core@1.7.5` (стабільний реліз, не обіцянка latest). Перевірено [точний package manifest](https://github.com/tabler/tabler/blob/%40tabler%2Fcore%401.7.5/core/package.json), [SCSS variables](https://github.com/tabler/tabler/blob/%40tabler%2Fcore%401.7.5/core/scss/_variables.scss) (blob `3fc0e1ae2d420b21033b0729a716c3df28f36f3d`), [dark variables](https://github.com/tabler/tabler/blob/%40tabler%2Fcore%401.7.5/core/scss/_variables-dark.scss) та [MIT](https://github.com/tabler/tabler/blob/%40tabler%2Fcore%401.7.5/LICENSE). [Combined layout reference](https://docs.tabler.io/ui/layout/page-layouts), [cards](https://docs.tabler.io/ui/components/card), [components](https://docs.tabler.io/ui/components). Документація може еволюціонувати; палітра/геометрія беруться з pinned SCSS.
- **REUSE:** `symfony/importmap.php` Bootstrap CSS+JS 5.3.8, Popper 2.11.8, Stimulus 3.2.2, Turbo 7.3.0; AssetMapper `base.html.twig` один Bootstrap CSS link + один COS app.css, `assets/app.js` один Bootstrap import. npm Bootstrap 5.3.8 / Vite spatial build лишаються незмінні, Existing Chart.js/Tabulator/FullCalendar/Flatpickr/SortableJS не замінюються.
- **ADAPT (B):** Tabler v1.7.5 містить Bootstrap-derived core та optional plugins; upstream вилучив Turbo integration у 1.5. Замість імпорту повного `@tabler/core` CSS/JS, дубльованих stylesheets і auto-init адаптуємо нейтральну blue/gray палітру (blue #066fd1, gray-50/800/900), system fonts 14px, геометрію controls 6px/cards 8px, topbar 56px, вертикальний layout до COS semantic tokens і чинних компонентів. Вибір B дозволений без нової залежності. `workspace-visual.css` — один scoped шар наявного app.css, не окремий theme runtime; Origin/Glass лишаються lab-only. Світла/темна/system палітри, поточна щільність, responsive та lifecycle несуть існуючі controllers. Контрастні semantic tones, 44px mobile targets, 24px COS page titles, logo, mobile bottom navigation, native select arrow та desktop full-collapse замість icon-only rail — явні COS/a11y відхилення від upstream. Окремі Portal contracts і Public не отримують admin skin.
- **REPLACE:** лише попередню production visual палітру/геометрію Workspace й оформлення існуючих primitives; не route/data/action contracts і не business state. Новий runtime, нові routes, CDN, fonts, new chart або plugin — заборонені.
- **Ліцензійна межа:** upstream manifest містить optional build/bundle dependencies: ApexCharts 7; Coloris, autosize, Choices, clipboard, CountUp, Driver, Dropzone, Flatpickr, fslightbox, FullCalendar, HugeRTE, IMask, jsVectorMap, List, Litepicker, MapLibre, Masonry, noUiSlider, Plyr, Signature Pad, SortableJS, Star Rating, Tom Select, Typed, Vanilla Calendar Pro. Усі **EXCLUDED**, жоден не копіюється/не завантажується, отже нових third-party ліцензій чи виконуваного коду немає. Якщо будь-хто запропонує окремий plugin, потрібен exact license review (зокрема ApexCharts не вважати автоматично MIT), CSP та ADR до імпорту. Дві reference картинки з MIT upstream, notice нижче. Existing COS libraries не оновлюються.
- **CSP/asset budget:** той самий local AssetMapper, без CDN/remote script, inline script, webfont або external CSS; новий stylesheet до 24 KiB raw / 5 KiB gzip; дві upstream PNG лише в authorized /dev Style Lab, lazy-loaded, окремо від production payload. На CI browser фіксуються 1 Bootstrap CSS, відсутність Tabler/ApexCharts runtime, відсутність reference requests на звичайних сторінках. Existing frontend/runtime/security/asset gates не послаблюються. Реальний CSP response, IE/старіші браузери та Firefox/Safari parity не підтверджені цим описом.
- **Rollback:** видалити scoped stylesheet import та marker у canonical Shell (або revert цього commit); повернути існуючу COS skin без міграції/перезапису business data. Ніякої нової runtime dependency.

### Відповідність компонентів та референси G1

| Tabler pattern | Канонічна COS точка | Стан / доказ |
|---|---|---|
| Combined vertical nav, navbar, page wrapper | `workspace_shell.html.twig`, provider nav, `workspace_shell_controller.js` | desktop collapse, active links, existing mobile drawer, keyboard та permissions — browser regression |
| Page header/grid, card/statistic | CosPageHeader, CosCard, CosMetric, CosPanel markup, semantic tokens | Home, Goals, Operations, Product dashboard, 1440/390 light+dark |
| Tables, filters, pagination | CosDataGrid та існуючий native Product Bootstrap table/forms | same data/actions, collection/detail/editor, empty state, no global overflow |
| Form controls, buttons, badges, alert | CosInput/Select/Button/Badge/OutcomeState + Bootstrap class bridge | native Product fixture and Golden Eight; 44px mobile controls, focus, status text |
| Tabs, dialogs, drawers | existing COS tab/Activity Center/AI/palette contracts | unchanged lifecycle; activity drawer screenshots (частина My Work, повний My Work GAP) |
| Theme, spacing, responsive | `appearance_controller.js`, semantic --cos-* aliases | Light/Dark/System, laboratory Origin/Glass, no leaked lab styling; existing 320/390/768/1440 cases |
| Public, Portal | existing separate surface | no skin marker, no forced admin template |

Оригінальні скриншоти [Light](https://github.com/tabler/tabler/blob/%40tabler%2Fcore%401.7.5/shared/static/tabler-preview%402x.png) (blob `56e9d7a58e02913eafccfb209ba21af06df4a826`) та [Dark](https://github.com/tabler/tabler/blob/%40tabler%2Fcore%401.7.5/shared/static/tabler-preview-dark%402x.png) (blob `f77552483f285de03acdcdc24a753841fdc1c76e`) збережено як `symfony/assets/images/tabler-reference/{light,dark}.png` для чинного Style Lab. Це upstream demo, **не фактичний COS і не дані реального tenant**. Порівнювати з exact-SHA artifacts `cuw-wave2-navigation-evidence`, `product-management-browser-evidence`, `golden-eight-evidence` (у них computed metrics + screenshots). `tabler_workspace_visual.mjs` перевіряє вимірювану палітру, геометрію, єдину CSS ownership, viewport та фактичні DOM components; не оголошує pixel-perfect parity або незалежне приймання.

**Приймання:** п'ять нових exact-SHA gates, наявні Golden Eight та Product regression без послаблення, перевірка denied/empty, actual screenshot comparison/manual reviewer, tenant switch і local/domain navigation. G1 не оголошувати завершеним лише за статичним CSS audit. G2 pilot залежить від G1 acceptance; no external writes, no staging/main deployment.

### Повідомлення про ліцензію upstream reference

```text
The MIT License (MIT)

Copyright (c) 2018-2026 The Tabler Authors

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in
all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
THE SOFTWARE.
```
