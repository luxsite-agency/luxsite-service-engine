# Пак сайту і реєстр сайтів (чернетка 10.10.2026)

Схема — дзеркало «Системи магазинів» shop-engine (`docs/store-pack.md` там): один рушій `service-engine`
з версіями-тегами, кожен сайт — окремий **пак** (свій приватний репо `site-<key>`), усі сайти — у
**реєстрі** `sites.yaml`, який живе поза рушієм і передається через `SITES_FILE` (приклад — `sites.example.yaml`). Команди `bin/site` (порт `bin/store`) — `docs/site-ops.md`: `new`, `validate`,
`deploy`, `rollback`, `cutover`, `backup`, `restore`, `archive`, `doctor`. Шаблон нового паку — `site-template/`.

## Реєстр `sites.yaml`

Поля й правила — у коментарі на початку `sites.example.yaml`. Секретів у реєстрі нема. Справжній реєстр — поза рушієм
(приватний ops-репо або файл на операторській машині): `SITES_FILE=/path/sites.yaml bin/site …`; типовий шлях `<рушій>/sites.yaml`
у `.gitignore`. Приклад містить три типові записи: сайт на FastPanel (`nested`), прод у Docker за edge і стенд за traefik.

## Структура паку

```
site-<key>/
├── site.yaml                       # format, key, name, locales, domains, engine — без сервера/статусу (це реєстр)
├── config/parameters.yaml          # → config/site/parameters.local.yaml рушія (без секретів)
├── themes/<key>/                   # → public/themes/<key>/ рушія: лого, фавікони, хіро, og, theme.css
├── translations/servicesite.*.yaml # → translations/site/ рушія: бренд-тексти, що перекривають дефолти
├── templates/                      # → templates/site/ рушія: свій дизайн (шаблони замість однойменних у рушії), необов'язково
├── public/                         # → public/ рушія: корінь сайту (/assets/*, llms.txt, іконки), необов'язково
├── config/extensions/<ім'я>.yaml   # → config/site/extensions/: конфіг бандла-розширення (розділ «Розширення»), необов'язково
├── content/                        # початкові тексти (для нового сайту; на проді живуть у БД)
├── seo/                            # семантика, meta, технічні зауваження
├── studio/                         # промпти content-studio (без токенів)
└── docs/brief.md, docs/HANDOVER.md
```

Клієнтського PHP у паку нема: потрібна функція — PR у рушій (як у shop-engine, п. 8 консиліуму 06.10). Свій дизайн —
є: Twig-шаблони в `templates/` паку (розділ «Свій дизайн»), без PHP. Код, потрібний лише одному сайту, живе в окремому
репо як Symfony-бандл, а пак підключає його на тезі (розділ «Розширення»).

**Корінь сайту `public/` (з 02.12.2026).** Файли віддає nginx раніше за PHP рушія за тим самим шляхом: `public/assets/style.css`
→ `/assets/style.css`, `public/llms.txt`, `public/favicon.ico`. `robots.txt` і `sitemap*.xml` у `public/` — відмова: їх віддає рушій (noindex міста → `Disallow: /`, адреси з БД).
Для сайту, що переїжджає зі статики з адресами файлів 1:1. `bin/site validate` відмовляє:
- не-статиці (лише `.css .js .txt .xml .json .webmanifest`, картинки, шрифти, `.pdf`; не `.php` і не `.html` — сторінки рендерить рушій);
- прихованим файлам;
- файлам рушія (`index.php`, `assets/admin-*.js`);
- текам `themes/ media/ theme-live/ bundles/ build/`.

Кеш: у nginx рушія (`traefik.conf` стенда, `edge.conf` docker-проду) будь-який файл з `?v=<хеш>` іде з
`Cache-Control: public, max-age=31536000, immutable`, без `?v=` — без нього. Перенесений сайт, де статика жила під
immutable без версії (воркер ставив його на всі `/assets/*`), оголошує префікси в `site.yaml`: `static_immutable: ['/assets/']` —
`bin/site deploy` вписує їх у map nginx релізу, і файли за префіксом кешуються на рік і без `?v=` (`/assets/admin-*` рушія — ні).
Тоді змінений файл — нове ім'я або `?v=` у посиланнях. Префікс — тека від кореня зі слешем у кінці, не `themes/ media/` тощо.
FastPanel-прод має свій nginx, там обидва правила треба додати окремо. Коментарі з файлів кореня не прибираються (на відміну від `themes/`) — пак кладе їх уже чистими.
HSTS для такого сайту — `app.hsts` (нижче), не в nginx. У шаблонах паку адреса з версією — `{{ theme.asset('assets/calc.js') }}` → `/assets/calc.js?v=<md5:8>`.

## Як рушій підхоплює пак

| Що в паку | Куди в рушії (поза git) | Механізм |
|---|---|---|
| `config/parameters.yaml` | `config/site/parameters.local.yaml` | `src/Kernel.php::configureContainer` імпортує файл після `services.yaml` (ігнорує відсутність; у `test` не вантажиться). Дефолти всіх ключів — у `config/services.yaml`, зразок — `config/site/parameters.local.yaml.dist`. |
| `themes/<key>/*` | `public/themes/<key>/` | `App\ServiceSite\SiteTheme` (`app.theme`, лише відмінні ключі; невідомий ключ — виняток). Twig-глобал `theme`: `theme.url('logo')`, `theme.cssVars()`, `theme.get('key')` → клас `body.theme-<key>`, `stylesheet` — додатковий CSS. |
| `translations/servicesite.{uk,ru,en}.yaml` | `translations/site/` | `framework.translator.paths` (`config/packages/translation.yaml`). Файли вантажаться в порядку повного шляху: `servicesite.*` < `site/…`, тож ключі паку перекривають дефолти рушія. **Теку не перейменовувати**: ім'я має сортуватися після `servicesite`. Порожнє значення ключа = елемент не показується (слоган, переваги, футерний рядок міст, `about.legal`, напрями робіт району). |
| `templates/**` | `templates/site/` | `twig.paths` (`config/packages/twig.yaml`): `templates/site` стоїть перед `templates`, тож однойменний шаблон паку перекриває шаблон рушія; рушій доступний ще й як `@engine/…` для `extends`. На сервері перед smoke — `lint:twig templates/site`. |
| секрети | `.env.local` на сервері | `DATABASE_URL`, `MAILER_DSN`, `MAIL_FROM`, `ADMIN_HOST`, `DEFAULT_URI`, `STUDIO_API_TOKEN`, `STUDIO_HOSTS` (хости панелі content-studio через кому, крім типового `lingualcloud.com`: картинки з них приймач качає до себе, адреси в тексті — 422), `GOOGLE_CLIENT_*` (запасне джерело — див. нижче), `PIPEDRIVE_API_TOKEN`, `BITRIX24_WEBHOOK_URL`, `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID`, `LEAD_RATE_LIMIT_ALLOWLIST`, `SETTINGS_SECRET_KEY` (ключ шифрування секретів «Налаштування сайту»; `bin/site deploy` дописує сам), `CLOUDFLARE_DNS_TOKEN` (Zone:Read + DNS:Edit — TXT підтвердження GSC з адмінки бренду; порожньо — вручну) — у пак не потрапляють. |

Відгуки на сайті залишають через вхід Google. Ключі OAuth клієнт вводить сам в адмінці → «Налаштування сайту» → «Вхід через Google» (з 21.10.2026, мають пріоритет; там же адреси для Google Cloud Console по кожному місту й кнопка «Перевірити налаштування» — `docs/site-ops.md`, розділ «Налаштування в адмінці»); запасне джерело, поки перемикач в адмінці вимкнено, — `GOOGLE_CLIENT_ID` і `GOOGLE_CLIENT_SECRET` у `.env.local`. Без ключів блок «Залишити відгук» на `/reviews/` не показується (кнопки й технічних повідомлень відвідувач не бачить), попередження з посиланням на налаштування — на дашборді адмінки, у «Відгуках клієнтів» і в лозі (`/connect/google`). Свій шаблон відгуків у паку — з тією ж умовою: `{% if app.user or google_oauth.configured %}`. Параметри паку `app.clarity_id` і `app.site_verification` лишаються запасними значеннями: якщо ці поля задано в «Налаштуваннях сайту», діють вони.

### Свій дизайн (шаблони паку), 11.10.2026

Рішення власника 11.10.2026: будь-який сайт може ввімкнути власний дизайн, відмінний від типового. Три рівні, від дешевого:

1. **Кольори, лого, картинки** — `app.theme` у `config/parameters.yaml` + файли в `themes/<key>/` (як було).
2. **CSS поверх типової верстки** — `app.theme.stylesheet: themes/<key>/theme.css` + клас `body.theme-<key>` (як було).
3. **Своя верстка** — `templates/` у паку: файл з тим самим шляхом, що в рушії (`services/home.html.twig`,
   `services/base.html.twig`, `services/catalog/item.html.twig`, `partials/_img.html.twig`…), перекриває шаблон рушія.
   Частково: `{% extends '@engine/services/home.html.twig' %}` і свої блоки; повністю: свій файл без `extends`
   (змінні контролера ті самі — список у шаблоні рушія). Власні partial-и паку — у `partials/`.
   Скрипти й віджет заявки рушія в `services/base.html.twig` теж у блоках:
   - `engine_head_scripts` — тексти валідації форм (`FORM_MSG`) і бургер меню;
   - `engine_body_scripts` — джерело заявки (`sv_src`), події `dataLayer`, «Читати далі» у відгуках;
   - `lead_widget` — плаваюча кнопка, модальна форма `/lead` і її скрипт.

   `main_attributes` — атрибути `<main>` (наприклад, ` id="main"` для посилання «до змісту» зі своєї шапки).
   Пак, що переносить сайт 1:1 зі своїми формами й аналітикою, перекриває їх порожніми. Без паку HTML той самий.

**Команда:** `bin/site theme new <key>` створює тему в паку — `themes/<key>/theme.css` (якщо нема) і заготовки
`templates/services/base.html.twig`, `templates/services/home.html.twig` як `{% extends '@engine/…' %}` з усіма блоками
= `parent()` (інші шаблони — аргументами, перелік і блоки — `bin/site theme list`); `--copy <шаблон>` — повна копія для
сторінки, де дизайн справді інший. Після оновлення рушія `bin/site theme diff <key>` показує, які перекриті файли й блоки
змінились у рушії з версії `engine:` у `site.yaml` паку (extends-заготовки підхоплюють неперекриті блоки самі, повну копію
зливати руками). Модель спільна з shop-engine (`bin/store theme`, 11.10.2026); заборонена зона для теми — адмінка, schema,
analytics, листи (вони в рушії, не в шаблонах паку).

Четвертий рівень — **живий дизайн під токеном менеджера** (`docs/admin-api.md` «Дизайн»): `shared/theme/templates`
сайту Twig бере ще раніше за `templates/` паку; `shared/theme/public/theme.css` — після стилів паку. Пріоритет:
live (токен) > пак > рушій.

**Точки перекриття (13.10.2026, сайт зі схемою root; за замовчуванням усе як було):**
- **Шапка** — `{% block header %}` у `services/base.html.twig` (топбар, бренд, меню, перемикач мов; `block nav` усередині
  лишається): `{% extends '@engine/services/base.html.twig' %}{% block header %}…свій…{% endblock %}`. Поруч — `block footer`.
- **Сторінка 404** — `templates/services/error404.html.twig` у паку (рушій рендерить її з
  `bundles/TwigBundle/Exception/error404.html.twig` через include, тож шлях `bundles/` паку не потрібен). Шаблон самодостатній:
  рендериться поза тенантом — без `site`/`city`, доступні `app.request`, `theme`, `path()`/`asset()`; мова — з шляху (`/ru/`).
- **Опції теми** — `app.theme.options: { будь-які ключі }` (рушій їх не читає): у шаблонах паку `theme.option('ключ', дефолт)`.
  Для налаштувань самого дизайну (слаг розділу для мегаменю, додаткові кольори), щоб не зашивати їх у шаблон.

Правила: лише `services/**` і `partials/**` (адмінку пак не перекриває; `bin/site validate` відмовляє), лише `*.twig`;
файл без відповідника в рушії — попередження валідатора (новий partial — норма, одрук — ні). Зміна `templates/` змінює
хеш паку → `bin/site sync` передеплоює стенд. На сервері деплой робить `lint:twig templates/site`, потім smoke; помилка —
реліз не вмикається. Ризик рівня 3: шаблон паку не отримує нових блоків/змінних рушія автоматично — після оновлення
рушія звіряти перекриті файли з `@engine` (CI рушія лінтить лише фікстуру `tests/site/pack-demo/templates`; паки
перевіряє їхній деплой). Після зміни дизайну на проді — `/analytics-healthcheck`.

### Розмітка сторінок з паку: `app.page_schema` (з 02.12.2026)

Розмітка (JSON-LD) — зона рушія, шаблон паку її не перекриває. Сайту, якому потрібен свій граф на сторінках `app.pages` і
головній (довідник з автором і рецензентом, бренд-вузли, дати перевірки), пак дає **дані**, рушій їх виводить. Порожній
`app.page_schema` (за замовчуванням) — розмітка рушія як була.

```yaml
app.page_schema:
  locales: [en]                # мови з графом; інші — без JSON-LD (FAQ — за faq_locales); [] — усі
  nodes:                       # однаково на кожній сторінці, після BreadcrumbList
    - {'@context': https://schema.org, '@type': Organization, '@id': '{base}/#org', name: …, url: '{base}/'}
  website: {'@context': https://schema.org, '@type': WebSite, '@id': '{base}/#website', …}   # лише головна
  webpage: {isPartOf: {'@id': '{base}/#website'}, author: {…}, reviewedBy: {…}, speakable: {…}}  # домішується у WebPage
  fields: {datePublished: published, dateModified: modified, lastReviewed: reviewed, name: ld_name}  # поле WebPage: ключ extra сторінки
  home: {datePublished: '2026-07-31', dateModified: '2026-10-31'}                            # поля WebPage головної
  crumbs_after_home: [{name: {en: 'Section name'}, url: /}]   # крихти між «Home» і сторінкою
  crumb_parent: crumb_parent   # ключ extra зі шляхом логічного батька (у крихтах; адреса сторінки не змінюється)
  faq_locales: [en]            # FAQPage з <details><summary>питання</summary>відповідь</details> тексту сторінки
  pages: {benefit-calculator: [{'@type': WebApplication, …}]}   # вузли окремих сторінок (слаг; home — головна)
```

- Порядок: BreadcrumbList, WebSite (головна), `nodes`, WebPage, `pages.<слаг>`, FAQPage. `{base}` у рядках — `https://хост`.
- WebPage: `name` = `<title>` сторінки (meta title або назва), `description` = meta description (або лід), `url` = canonical,
  `inLanguage` = `app.locale_codes.<мова>.schema`, поля з `fields` (дати, а також `name`/`description`, коли вони в розмітці інші, ніж `<title>`/meta) — з `extra` сторінки (seed `pages[].extra: {published: '2026-07-31'}`); нема значення — поле як вище або без нього.
- FAQPage — питання в тому ж порядку, що на сторінці; відповідь — текст без тегів. Окремого поля FAQ не треба.
  Вкладені `<details>` (FAQ усередині відповіді) не розбираються — у FAQ лише плоский список.
- Видимі крихти паку беруть того самого батька: `{% set _p = page_crumb_parent(page) %}`.
- Хибна форма (невідомий ключ, вузол без `@type`, крихта без `url`) — помилка на старті, не мовчазний пропуск.

### Швидкість (рецепт для всіх сайтів, 11.10.2026)

Виведено на сайті з Joomla-імпортом (PSI mobile 69–77 → 81–100):
1. `app.theme.stylesheet_inline: true` і `app.analytics_defer: true` — **лише разом** (окремо кожне дає половину ефекту:
   без inline лишається ланцюжок link → woff2, без defer — 310 КБ gtm+gtag у ланцюжку LCP).
2. Шрифти — лише `@font-face` з `font-display: swap|optional`, без `<link rel=preload>` (у headless Chrome блокує кадр на 2 с).
3. Текст акцентним кольором — через `--accent-ink` (контраст 4.5+), не `--accent`.
4. Фото послуги — рушій сам віддає webp через Liip (`item_hero`), оригінал лишається для og:image.
   Адреса файлу в кеші має розширення формату фільтра (26.11.2026): `/media/cache/item_hero/media/…/x.jpg.webp`
   (jpg-фільтр з PNG — `x.png.jpg`; де тип уже збігається — без змін), тож веб-сервер віддає правильний `Content-Type`.
   Адреси беріть лише з `imagine_filter` (не складайте руками); формат задавайте у `filter_sets`, не в runtime-конфігу
   фільтра. Стара адреса без файлу на диску → 301 на генерацію; стара адреса `rc/<хеш>/…` → 301 на готовий файл
   нового імені або 404.
5. Після вмикання на проді — `/analytics-healthcheck`: page_view без взаємодії через 10 с, `gtm.js` = 1 при взаємодії на 0-й с.
`site-template` для нових паків ставить обидва `true`; на вже живих сайтах — вмикати лише з «так» власника сайту.

### Параметри `config/parameters.yaml` (дефолти рушія в `config/services.yaml`)

- `app.hsts: 'max-age=31536000; includeSubDomains'` — `Strict-Transport-Security` з кожною відповіддю рушія (з 02.12.2026; за замовчуванням порожньо — нема).

| Параметр | Дефолт | Для чого |
|---|---|---|
| `app.catalog.url_scheme` | `flat` | `flat` = `/services/<послуга>/`; `nested` = `/services/<категорія>/<послуга>/` + сторінки категорій; `root` = `/<категорія>/<послуга>/` від кореня (як у сайтів з Joomla; фіксовані сторінки мають пріоритет, невідомий `/<x>/` — legacy-редирект або 404); `slug` = послуга `/<послуга>/` і категорія `/<категорія>/` від кореня одним сегментом (старі CMS, де кожна сторінка жила на `/<слаг>/`; невідомий `/<x>/` — legacy-редирект або 404, не категорія; див. «Адреси від кореня» нижче). Послуга під чужою категорією — 301 на справжню адресу (nested/root). Маршрути — `config/routes/catalog/<scheme>.yaml`, вибір у `Kernel::configureRoutes`. У коді посилання на послугу — лише `service_path(item, locale)` (Twig) / `CatalogUrls::itemParams()` (PHP). |
| `app.site_verification` | `''` | `<meta name="google-site-verification">` у `<head>`. |
| `app.lead_events` | `[generate_lead]` | події dataLayer на `/thanks` після заявки (усі з `lead_type`, `city`, `site_host`; з полями форми `service`/`context` — ще `lead_service`, `lead_context`); чужий GTM з ціллю на `form_submit` — `[generate_lead, form_submit]`. |
| `app.lead_mail_locale` | `uk` | Мова листа-сповіщення про заявку. Для `uk` лист українською, для решти локалей — англійською. Назва міста береться за вказаною локаллю, якщо є переклад. |
| `app.lead.extra_fields` | `[]` | Довільні поля форми заявки: перелік дозволених ключів (рядок або `{key, label}`) — див. «Форма заявки» нижче. Невалідний чи зайнятий ключ (`phone`, `email`, `utm_*`…) — помилка збирання контейнера. |
| `app.lead_spam` | `false` | Захист форм заявок від спаму — див. «Форми заявок: захист від ботів» нижче. Вимкнено — форми й заявки як до нього. `true` — правила з дефолтами (`{min_seconds: 3, max_age_hours: 24, max_urls: 3, latin_only: true, phone_min_digits: 9, phone_country_codes: [], ip_per_hour: 5, dedup_seconds: 600, turnstile: {site_key: '', secret_env: TURNSTILE_SECRET}}`); мапа — лише змінені ключі (`{phone_country_codes: ['380', '0']}`), теж увімкнено. |
| `app.lead_files` | `{enabled: false, max_files: 5, max_file_mb: 10, max_total_mb: 25, mime: [image/jpeg, image/png, image/webp, image/gif, image/heic, image/heif, application/pdf], retention_days: 0}` | Файли в заявці — див. «Форма заявки: послуга, контекст, файли» нижче. Пак задає лише змінені ключі (`{enabled: true}`). |
| `app.lead_fields` | `[]` | Додаткові поля форми заявки: запис на прийом (послуга, лікар, дата), запит на розрахунок (маршрут, вага). Див. «Поля форми заявки й згода» нижче. Порожньо = форма як була. |
| `app.lead_consent` | `{enabled: false}` | Обов'язковий чекбокс згоди на обробку персональних даних у формах заявки й калькулятора; текст і посилання на політику — з паку. Див. нижче. |
| `app.analytics_defer` | `false` | `true` = GTM/gtag і Clarity стартують після `window.load` + 800 мс або на першу взаємодію (прапорець проти подвійного старту; пасивні візити рахуються таймером). Знімає ~310 КБ з ланцюжка LCP (PSI mobile 69–75 → 89–94). Для нових паків `site-template` ставить `true`. Після вмикання на проді — `/analytics-healthcheck` (page_view без взаємодії через 10 с). |
| `app.viber_plus` | `true` | Viber-посилання `viber://chat?number=%2B<номер>` (так чат відкривають усі клієнти). `false` — без плюса, лише якщо чужий тригер GTM шукає `number=380…`. |
| `app.clarity_id` | `''` | id проєкту Microsoft Clarity — тег у `<head>` поруч із GTM на всіх хостах сайту (коли Clarity не в GTM). |
| `app.theme` | `{}` | ключі `SiteTheme::DEFAULTS`: `key`, `colors{accent, accent2, accent_ink, dark, navy, footer_bg, footer_line, footer_text, footer_ink}`, `logo`, `favicon_ico`, `favicon_png`, `apple_touch_icon`, `og_image`, `hero_image`, `hero_srcset`, `hero_width`, `hero_height`, `stylesheet`, `stylesheet_inline` (true = CSS у `<style>` замість `<link>`, відносні `url(…)` переписуються від теки файлу), `options` (довільна мапа для шаблонів паку, `theme.option('ключ')`). Шляхи — від `public/`. `theme.url()` додає `?v=<хеш файлу>` (кеш статики на місяці). |
| `app.schema` | див. нижче | JSON-LD бізнесу; часткова мапа доповнюється defaults. `legal_name`, `founder`, `opening_hours`: типово `''` (рядки). |
| `app.schema.price_range` | `'$$'` | Рядок `priceRange`; порожній — не виводиться. Для `Organization` не виводиться завжди. |
| `app.schema.address` | `{}` | Мапа рядків `{street, locality, region, postal_code, country}`. Заповнений `street` замінює всю міську адресу на PostalAddress; інакше поведінка як раніше. |
| `app.schema.area_served` | `''` | Рядок або список рядків → Place або список Place; порожнє — City поточного міста. |
| `app.schema.name_with_city` | `true` | `false` — назва бізнесу лише `site.name`, без міста. |
| `app.sitemap_split_locales` | `false` | `true` — карта на кожну мову розгортання: `/sitemap.xml` — індекс `/sitemap-<мова>.xml` (lastmod — найновіший у мові), у карті мови — лише її адреси з `xhtml:link` усіх мов і `x-default`; `robots.txt` називає всі карти. `false` — одна карта, `/sitemap-<мова>.xml` — 404. Шаблони `services/sitemap.xml.twig` (змінні `entries` з `route` і `record` кожного запису — запис сторінки, послуги, поста; `null` для головної й розділів; `sitemapLocale` — мова карти або `null`) і `services/sitemap-index.xml.twig` пак може перекрити (свої lastmod/changefreq/priority). `robots.txt` — шаблон `services/robots.txt.twig` (`rules`, `sitemaps`); місто під noindex і хост без тенанта однаково отримують `Disallow: /`. |
| `app.fixed_pages` | `{faq: true, contacts: true, reviews: true, privacy: true, terms: true, services: true, districts: true}` (+ `about`, типово `true`) | Ключі без `sv_`; `services`, `districts` — індекси розділів `/services/` і `/districts/` (сайт без каталогу чи районів: `false`; хлібні крихти сторінок послуг і районів на індекс не зважають — для сайту, де ці сторінки є, розділ не вимикайте); `true` — як раніше; `false` — 404 без посилань, а адреса розділу (`/faq/`, `/about/`…) звільняється для сторінки `app.pages` з тим самим слагом (перенесений сайт, де це звичайні сторінки; адмінка й seed такий слаг приймають); шлях `/…` — 301 на той самий хост, посилання ведуть одразу на ціль. Обидва варіанти прибирають сторінку з XML/HTML-карти. Ціль без мовного префікса отримує префікс поточної мови (типова мова — без нього); явний префікс зберігається. Інші типи та зовнішні URL заборонені. |
| `app.legacy_redirects` | `{}` | 301 зі старого сайту (`App\ServiceSite\LegacyUrls`, спрацьовує до роутингу). Ключ = старий шлях без слешів по краях (`старий-слаг`, `services/heating/old-slug`, `ru/services/x`), exact-match зі слешем і без. Значення: цільовий шлях рядком (`/services/heating/new-slug/`), `{ path: … }` або старий формат `{city, item, route, locale}`. Збирається з `seo/legacy-redirects.yaml` паку командою `app:site:redirects` (нижче). |
| `app.gone_prefixes` | `[]` | Прибрані розділи старого сайту → 410 Gone (`['/n/']` — дорвеї зламу). |
| `app.seo_not_found_limit`, `app.seo_not_found_days` | `10000`, `90` | Журнал 404 в адмінці (розділ «SEO → Журнал 404»): скільки адрес на сайт і скільки днів з останнього звернення зберігати; решта прибирається сама (див. «Редиректи зі старого сайту»). |
| `app.clean_urls` | див. services.yaml | Гігієна URL: `trailing_slash` (301 на адресу зі слешем, крім файлів із розширенням і `skip_prefixes`), `strip_query` на сторінках за `strip_query_paths` (зрізає `?task=no`, лишає трекінг `keep_query`: `utm_*`, `gclid`, `fbclid`…; слеш і query зрізаються одним 301), `cross_city` (404 району на хості одного міста, а район є в іншому місті сайту → 301 на його хост). Пак перекриває лише потрібні ключі. |
| `app.home_faq_limit` | `8` | Скільки питань FAQ міста на головній (FAQPage теж); `0` = усі. |
| `app.district_faq_fallback` | `false` | Район без власного FAQ показує FAQ міста (з FAQPage-розміткою). |
| `app.catalog.faq_city_fallback` | `true` | Послуга в місті без власного FAQ (адмінка «Тексти послуг у містах», поле FAQ) показує FAQ послуги — один на всі хости. `false` — на неапексних містах лише місцевий FAQ, без нього нема ні блоку, ні FAQPage; апекс (сайт без активного апексу — будь-яке місто) завжди бере FAQ послуги. Для мультиміських сайтів: спільний FAQ робить сторінки послуг міст майже копіями апексу. Порядок мов — як у `ov()`: місцевий ru → ru послуги → місцевий uk → uk послуги. Пак, що перекриває `catalog/item.html.twig`, має брати FAQ зі змінної `serviceFaq`, інакше параметр діє лише на FAQPage. FAQ категорій параметр не зачіпає. |
| `app.legal_noindex_cities` | `false` | Юридичні сторінки (privacy, terms) на неапексних містах — `noindex, follow` (заголовок `X-Robots-Tag` і `<meta name="robots">` через `pageNoindex` у base) і поза sitemap: текст однаковий на всіх хостах. Апекс і сайт без активного апексу не змінюються. |
| `app.team_pages` | `[about]` | Де показувати блок «Наша команда»: `about`, `contacts`, `home` (можна кілька; на головній — після відгуків). |
| `app.gbp_reviews` | `{token: '', base: 'https://gbp-manager.app', cities: {}}` | Віджет відгуків gbp-manager на /reviews/: `token` — публічний токен віджета (gbp-manager → картка → «Відгуки на сайті» → Код вставки). Заданий — блок віджета (Google + відгуки з сайту, загальна оцінка з мікророзміткою, форма) замість власних форми й списку рушія, і власна оцінка рушія (рядок + `aggregateRating`/`review[]`) вимикається на всіх сторінках: на сторінці одна оцінка, розмітка = видима. Перед увімкненням імпортуйте відгуки сайту в gbp-manager (вкладка «Відгуки з сайту» → імпорт). Параметр один на весь пак, тобто на всі міста-піддомени: картка Google лише одного міста — не сюди, а перекриття `templates/services/page/reviews.html.twig` (`extends '@engine/…'`, віджет при `city.slug == '<місто>'`, інакше `parent()`). `cities: {slug-міста: токен}` — токен для окремого міста (мультиміський сайт, картка Google лише в одному місті): віджет на /reviews/ і загальна оцінка gbp-manager на головній і послугах лише в цих містах, решта міст — оцінка рушія. На головній біля рядка оцінки gbp-manager — посилання «Усі відгуки» на /reviews/. |
| `app.reviews.own_rating` | `true` | Власна загальна оцінка рушія: рядок «Середня оцінка X з 5 за N відгуками» (/reviews/, головна) і `aggregateRating` + `review[]` у JSON-LD (LocalBusiness на головній і /reviews/, Product на сторінці послуги). `false` — коли оцінку з мікророзміткою дає віджет (gbp-manager, «Яку оцінку показувати»): на сторінці лишається одна оцінка, і розмітка збігається з видимою. Самі картки відгуків рушія це не ховає. |
| `app.brand_name` | `{}` | Коротка назва бренду `{uk: …, ru: …}` для текстів, якщо в адмінці (Сайти-бренди → «Коротка назва бренду») порожньо; нема й тут — назва сайту. Підставляється як `%site%` у title/H1 сторінки відгуків: «Відгуки клієнтів про компанію %site%» (типово з 18.10.2026; інший шаблон — ключі `title.reviews` / `reviews.h1` у перекладах паку, доступні `%site%`, `%city%`, `%in%`). Загальне слово беріть у лапки: `'«Майстри»'`. |
| `app.reviews.title_city` | `auto` | Місто в title/H1/og:title сторінки відгуків (з 18.10.2026): `auto` — «Відгуки клієнтів про компанію %site% у Києві», якщо в сайту більше одного активного міста або це хост не апексного міста (інакше на піддоменах міст заголовки однакові); `always` — завжди з містом (сайт одного міста, де місто в заголовку потрібне); `never` — без міста (загальнонаціональна компанія з містом-заглушкою). Місто — місцевий відмінок з ServiceCity («Києві», «Чернівцях»), прийменник `%in%` узгоджується з кінцем назви бренду: «Майстри» **в** Чернівцях, Cleanmax **у** Києві, перед голосною — «в Одесі». Тексти: `title.reviews_city` / `reviews.h1_city` (з містом) і `title.reviews` / `reviews.h1` (без) — пак, що перекриває одну пару, перекриває й другу. |
| `app.home_lead_position` | `after_works` | Форма заявки на головній (один блок): `after_works` (як було) або `after_hero` — лід-магніт одразу під першим екраном. На головній форма має ключі паку `lead.subtitle` (абзац під заголовком) і `lead.messengers_hint` (підпис до месенджерів міста під формою); порожні = нема. На `/thank-you/` з неї `lead_type: magnet`. |
| `app.footer_catalog` | `false` | `true` = у футері повний каталог: категорії (посилання в nested) з усіма послугами колонками, назви без міста; на мобільному категорії згорнуті (`details`). Заголовок — ключ `footer.catalog_title` (порожній = без). Футер обгорнуто в `{% block footer %}` — пак може дописати своє через `extends '@engine/services/base.html.twig'`. |
| `app.home_districts` | `{}` | Чипи районів на головній: `{kyiv: [pozniaky, obolon, …], chernivtsi: '*'}` — slug міста → список `slug_uk` у порядку показу або `'*'` (усі активні). Нема ключа = лише primary-райони. |
| `app.locales` | `[uk, ru]` | Мови розгортання (з 22.10.2026): перша — **без префікса** в адресі, решта — `/<мова>/`. Маршрути рушія оголошені як `uk` + `/ru/`; інший набір (англомовні сайти: `[en]`) переписує їх один раз при компіляції роутера (`App\ServiceSite\LocalizedRoutes`, `Kernel::loadRoutes`): варіант без префікса стає першою мовою, мови поза набором зникають (404). Бренд вмикає підмножину в адмінці (Сайти-бренди → «Мови сайту», `ServiceSite.locales`; порожньо = усі): вимкнена мова → 404, hreflang, sitemap і перемикач мов — лише увімкнені мови, бренд з однією мовою — без hreflang. На хостах брендів мова розгортання за замовчуванням діє й там, де маршрут мови не має (404, `/lead`, sitemap); адмінка лишається українською. Усі бренди розгортання мають одну мову без префікса — бренд з іншою = окреме розгортання. Тексти записів англійською — поля `*En` (бренд, міста, статті, каталог, райони, сторінки та контентні блоки). |
| `app.locale_codes` | uk/ru/en | Коди мови для розмітки: `{ <мова>: { hreflang, og, schema, label } }` — `hreflang` (`uk-UA`), `og:locale` (`uk_UA`), `inLanguage` JSON-LD (`uk-UA`), підпис у перемикачі (`UA`). Дефолти дають колишні значення uk/ru, для `en` — `en`/`en_US`/`en`/`EN`. Пак перекриває мапу цілком (`en_GB` — тут). |
| `app.blog_prefix` | `blog` | Сегмент розділу статей: `/blog/` або інший (`news` → `/news/`, `/ru/news/`). З `app.post_sections` ігнорується. |
| `app.post_sections` | `{}` | Кілька розділів статей зі своїми адресами: `{ news: { prefix: news }, blog: { prefix: blog } }`. Порожньо — один розділ з `app.blog_prefix`, як було. Див. «Розділи статей» нижче. |
| `app.post_section_default` | `~` | Ключ розділу для статей без розділу; порожньо — перший ключ `app.post_sections`. |
| `app.page_meta` | `{}` | `<title>`/description фіксованих сторінок 1:1 зі старого сайту: `{ sv_blog: { title_uk, title_ru, desc_uk, desc_ru }, sv_about: {…}, sv_privacy: {…} }` (ключ — маршрут без локалі). Порожньо = як будує шаблон. |
| `app.pages` | `false` | Сторінки від кореня (адмінка → «Сторінки»): вакансії, ліцензії, будь-який текст поза каталогом на `/<слаг>/` і `/<батько>/<слаг>/` (ru — `/ru/…`), без `/page/`. Див. «Адреси від кореня» нижче. `false` — маршрут не спрацьовує, пункту меню нема, футер і карта як були. |
| `app.custom_fields` | `{}` | Додаткові поля записів без міграцій (рішення власника 13.10.2026; `page` — з 20.10.2026; `work` (роботи/кейси) і `member` (команда) — з 10.12.2026, потрібна міграція `Version20261210100000`): `{ item\|post\|category\|page\|work\|member: [ { key, label: {uk, ru}, suffix: {uk, ru}, localized, filter, categories: [slug_uk…] } ] }`. Значення — JSON-колонка `extra` запису; адмінка показує вкладку «Додаткові поля» сама; шаблони — `custom_fields(entity, locale)` → `[{key, label, value, raw, filter, type, data}]` (`filter: true` — для фільтра/групування списку, напр. група автопарку), значення одного поля — `custom_field(entity, key, locale)`, сирий текст — `entity.extraValue(key, locale)`. Типи полів (`type`: `text` за умовчанням, `textarea`, `html`, `select`, `url`, `number`, `checkbox`, `image`, `file`, `gallery`, `link`, `group`, `list`, вкладені `fields` довільної глибини) — розділ «Типи додаткових полів» нижче. |
| `app.blog_per_page` | `12` | Статей на сторінці списку блогу (`/blog/`, `/blog/page/N/`); `0` = усі на одній. У sitemap лише `/blog/`. |
| `app.district_suburb_groups` | `[]` | `/districts/`: список `group_uk`, які є передмістям. Заданий → усі інші групи міста показуються акордеоном «Райони %cityGen%» з чипами місцевостей (назва групи веде на її primary-сторінку), а ці — розділом «Передмістя». Порожньо → стара схема (картки primary-районів + групи без primary у «передмісті»). |
| `app.crm` | `{system: auto, bitrix24: {}}` | Куди йдуть заявки форм і калькулятора — див. «CRM сайту» нижче. `auto` = Pipedrive, якщо в `.env.local` є `PIPEDRIVE_API_TOKEN`, інакше без CRM. Пак задає мапу цілком. |
| `app.site_receiver` | `false` | Приймач `POST /__lead` (форми з власною розміткою) і `POST /__visit` (звіти `visit.js`) для сайту, що переїхав зі свого бекенда чи воркера. `false` — адрес нема (404). `{default_next: '/thanks/', store: true, telegram: true, email: false}` — увімкнено, канали заявки вмикаються окремо; див. «Приймач форм і візитів» нижче. |
| `app.source_stats` | `false` | Облік джерел: денні лічильники переходів (пошук, AI-чати, інші сайти, `utm_source`, AI-асистенти, що читають сторінку) у БД, адмінка → SEO → «Джерела трафіку» з CSV. `{timezone: 'America/New_York', days: 400}` — увімкнено, див. «Облік джерел» нижче. |
| `app.pipedrive` | порожні | `title_prefix`, `fields{city, deal_type, source, utm_source, object}` (хеші кастомних полів), `source_option`, `city_options{host: id}`, `type_by_slug{slug: id}`. Порожні `fields` = у CRM ідуть лише контакт, лід і примітка. |
| `app.calculator.mode` | `auto` | Калькулятор вартості (див. «Калькулятор» нижче): `auto` — «за площею», якщо в сайту є типи прибирання, інакше «за прайсом», якщо в прайсі міста є позиції з «У калькуляторі»; `area` / `pricelist` — лише один режим; `off` — калькулятора нема (404, посилань нема). |
| `app.calculator.path` | `{}` | Адреса калькулятора `{uk: '/…/', ru: '/ru/…/'}`. Порожньо = типова за режимом: площа — `/calculator-cleaning/`, прайс — `/calculator/` (інша типова → 301). Задана паком — статична, обидві типові адреси → 301 на неї з переносом query; перший сегмент резервується серед слагів категорій (схема `root`). |
| `app.calculator.area` | `{quote: true, quantity: true, min: 10, max: 5000, lead_fields: false}` | Режим «за площею»: `quote: false` — без ціни, заявка на розрахунок (вибір типу й коефіцієнтів без сум і без платних опцій; міні-калькулятор — типи посиланнями на сторінку); `quantity: false` — без кроку площі; `min`/`max` — межі площі; `lead_fields: true` — у формі калькулятора й додаткові поля заявки (`app.lead_fields`). Див. «Калькулятор» нижче. |
| `app.html` | `{strip_comments: true}` | Чистий HTML (стандарт рушія з 25.10.2026, див. «Чистий HTML» нижче): з відповідей на хостах сайтів прибираються коментарі розробника — HTML, CSS у `<style>`, JS в інлайн-скриптах; статика теми в релізі чиститься при deploy. `strip_comments: false` — лишити коментарі (пак, якому вони потрібні для чужого інструменту). |
| `app.ru_mode` | `full` | Російська версія (02.11.2026): `full` — як є; `noindex` — ru ще без перекладу (тексти записів падають на uk, на проді це дублі): кожна `/ru/`-сторінка `noindex, follow` (meta і `X-Robots-Tag`), hreflang нема на обох мовах, `sitemap.xml` лише з uk-адресами, перемикач мов лишається; `off` — ru вимкнено: `/ru/…` → 404 (legacy-301 і 410 паку спрацьовують раніше), перемикач мов і hreflang зникають, sitemap лише uk. Пак зі своїм перемикачем мов перевіряє Twig-глобал `ru_mode`. |
| `env(PIPEDRIVE_OWNER_ID)` | `'0'` | id власника лідів (не секрет). |

**Дочірні послуги (батьківська послуга).** У послуги в адмінці є поле «Батьківська послуга» (`service_item.parent_id`). Якщо його заповнено, адреса сторінки
наслідує шлях батьківської: `root` — `/<категорія>/<батьківська>/<дочірня>/`, `nested` — `/services/<категорія>/<батьківська>/<дочірня>/`,
`flat` — `/services/<батьківська>/<дочірня>/`; у схемі `slug` адреса лишається `/<дочірня>/`. Один рівень вкладеності, та сама категорія.
Коротка адреса без батьківської й адреса під чужою батьківською віддають 301 на справжню. Дочірні не показуються в списку категорії, каталозі,
на головній і в районах; у sitemap і HTML-карті вони є. Шаблон послуги отримує `parent` (батьківська або null) і `children` (активні дочірні);
`related` для дочірньої — сусідні дочірні тієї ж батьківської. Зміна slug батьківської записує авто-301 і для дочірніх.


### Форма заявки: послуга, контекст, файли (02.11.2026), email і довільні поля (26.11.2026)

`POST /lead` крім `phone`, `name`, `message` приймає (усе необов'язкове, CSRF `sv_lead`, пастка `website` і ліміт частоти —
як були):

| Поле | Що | Де видно |
|---|---|---|
| `email` | адреса людини; порожнє — можна, заповнене невалідне (формат, довше 180) — флеш `lead_error` «Перевірте адресу email», заявка не створюється | колонка «Email» заявки, лист (рядок `Email:` і `Reply-To`), CRM: контакт Pipedrive (новий) і Bitrix24 (джерело `email` у `contact_fields`), рядок у примітці/Telegram |
| ключі з `app.lead.extra_fields` | довільні поля форми паку: `app.lead.extra_fields: [address, topic, {key: showing_day, label: 'День показу'}]` — ключ `[a-z][a-z0-9_]*` до 40, не власне поле форми; значення — рядок без тегів і переносів, до 500. Незнайомі ключі відкидаються | JSON-колонка `service_lead.extra` (`{ключ: значення}`), «Поля форми» в перегляді заявки, рядки `<підпис чи ключ>: значення` у листі й CRM |
| `service` | назва послуги з кнопки «Замовити» (до 255, без тегів) | колонка заявки «Послуга», лист, CRM (Bitrix24 — поле `service` з пріоритетом над послугою за адресою сторінки; Pipedrive — примітка), dataLayer `/thank-you/` — `lead_service` |
| `context` | звідки заявка: блок чи форма сторінки («шапка», «картка ціни»…) | «Звідки» в заявці, листі, CRM; dataLayer — `lead_context` |
| `files[]` | лише з `app.lead_files.enabled: true`: до `max_files` файлів, кожен до `max_file_mb`, разом до `max_total_mb`, тип **за вмістом** із `mime` (типово фото й PDF; ще можна `application/msword`, `…wordprocessingml.document`) | «Файли» в перегляді заявки (адмінка → Заявки → 👁), у листі й CRM — посилання `https://<ADMIN_HOST>/admin/lead-file/<id>` (відкривається лише після входу модератора) |

Форма рушія (`partials/_lead_form.html.twig`) з увімкненими файлами сама стає `multipart/form-data` і показує поле
(`lead.files` — підпис з `%count%`, `%mb%`); `service`/`context` — параметри include `lead_service`, `lead_context`.
Поля `email` і довільні форма рушія не виводить — їх додає форма паку (`<input type="email" name="email">`,
`<input name="address">`); телефон лишається обов'язковим.
Свої форми паку: `enctype="multipart/form-data"`, `<input type="file" name="files[]" multiple accept="{{ lead_files().accept }}">`
лише коли `lead_files().enabled`. Невдалий файл — флеш `lead_error` з причиною, заявка не створюється (людина повторює без нього).

**Зберігання:** поза `public/` — `app.lead_files_dir` (типово `var/lead-files`, на проді `shared/lead-files`, див. site-ops),
ім'я на диску випадкове, оригінальне — лише в БД. Віддає `/admin/lead-file/<id>` (модератор, хост адмінки; nosniff,
зображення — sandbox-CSP). Видаляються разом із заявкою (адмінка); `retention_days` > 0 — ще й через N днів
(`app:lead-files:prune`, крон раз на добу), заявка лишається. Без `enabled` поле `files[]` ігнорується — інші сайти без змін.

### Приймач форм і візитів (`app.site_receiver`, 02.12.2026)

Для сайту, що переїжджає на рушій зі своїми формами (`<form action="/__lead" method="POST">`) і скриптом візитів, а
розмітку форм пак переносить як є. Звичайна форма рушія (`/lead`, CSRF, сторінка подяки) не змінюється.

- `POST /__lead`:
  - `Origin` (або `Referer`) лише свого домену, з `www.` чи без; чужий або без обох заголовків — 403;
  - ліміт 6 запитів за хвилину з IP (`site_receiver_lead_ip`), інакше 429; адреси з `LEAD_RATE_LIMIT_ALLOWLIST` — без ліміту;
  - honeypot `_honey`: заповнений — 303 без заявки й повідомлення;
  - поля без `_` на початку → заявка `ServiceLead` і повідомлення в Telegram. `name`, `phone`, `email`, `message` ідуть
    у свої колонки; `phone_or_email` — у телефон чи email, на що схоже; решта — у `extra`. Телефон,
    довший за 32 символи (люди пишуть «телефон або пошта» разом), та ім'я, довше за 128, повністю є і в `extra`. Мова — з `_next`
    (`/es/…`, `/ru/…`, інакше en);
  - у БД і листі `message` — до 10 000 символів, решта полів — до 3000; у Telegram кожне поле — до 400. Довільних полів —
    перші 30 (решта відкидається), ім'я поля обрізається до 40 символів;
  - 303 на `_next`, якщо це шлях від кореня або адреса свого домену, інакше на `default_next`;
  - «надіслано» (303) — лише коли заявку прийняв хоча б один канал. Запис у БД не вдався → лист, без нього → Telegram
    (одразу, з повним повідомленням). Не прийняв жоден — 503 «заявку не надіслано» з телефоном міста мовою форми
    (`services/receiver_failed.html.twig`) і запис `critical` у лозі. `MAILER_DSN=null://…` вважає прийнятим будь-який лист;
  - CSRF-токена нема: захист — `Origin` і ліміт.
  - згода `app.lead_consent`: не вимагається (показати помилку приймач не може — лише 303). Поле `consent` зі значенням
    `1` чи `on` → `consent_at` заявки, у `extra` воно не йде. Без `app.lead_consent` `consent` — звичайне поле в `extra`;
  - захист `app.lead_spam`: лише правила вмісту (`LeadSpamGuard::contentReason`) — сміття й SQL в `name`, `message`,
    посилання, `latin_only` за мовою `_next`, Turnstile, якщо задано ключі (тоді віджет має бути й у формі паку). Спам
    зберігається зі `spam_reason` (не більше `ip_per_hour` записів з IP), у Telegram і лист не йде, відповідь — та сама 303.
    Мітка `_ft`, пастка `website` (у формі паку це може бути звичайне поле) і правила телефону на приймач не діють.
    Без `app.lead_spam` вміст не фільтрується;
  - поля `app.lead_fields` приймача не стосуються;
- `POST /__visit` (JSON `{p: [шляхи], lang, dur, r}` або натиснутий дзвінок `{event: call, p, lang}`) → Telegram,
  завжди 204. Мовчки відкидаються: інші події (форма йде лише через `/__lead`), боти (порожній чи службовий User-Agent, міста дата-центрів), чужий `Origin`,
  порожній `p`, не JSON, понад 30 запитів за хвилину з IP.
- Telegram — `TELEGRAM_BOT_TOKEN` і `TELEGRAM_CHAT_ID` у `.env.local` сайту (ті самі, що в конектора `telegram`).
  Повідомлення йдуть після відповіді відвідувачу (крім заявки, яку більше ніхто не прийняв, — вона йде до відповіді). Без доступів заявки однаково пишуться в БД.
- Місто відвідувача в повідомленні — із заголовків Cloudflare `cf-ipcity`, `cf-region`, `cf-ipcountry`, тобто лише
  коли в зоні ввімкнено «Add visitor location headers». Без них — «Unknown location».
- Канали заявки вмикаються окремо:
  - `store` (типово `true`) — запис `ServiceLead`;
  - `telegram` (типово `true`, працює лише з доступами) — повідомлення про заявки й візити;
  - `email` (типово `false`) — лист, як від `/lead`, але **лише** на адреси «Пересилка заявок» міста (`lead_emails`).
    Без них листа нема: email міста, показаний на сайті, адресатом не стає.
- CRM сайту (`app.crm`) приймач не викликає, щоб із конектором `telegram` не було двох повідомлень. Крон `app:crm:sync`
  такі заявки теж минає: у них `crm_system = site_receiver`.

### Облік джерел (`app.source_stats`, 02.12.2026)

Звідки приходять на сторінки сайту, за днями. Перенесено з воркера, що писав це в KV.

- **Що рахується.** GET-сторінка сайту з кодом 200 і `text/html`. Запис іде після відповіді, на швидкість сторінки не
  впливає. Рахуються два види:
  - `fetch` — AI-асистент читає сторінку за запитом людини (UA `ChatGPT-User`, `OAI-SearchBot`, `Perplexity-User`,
    `Claude-User`, `MistralAI-User`, `DuckAssistBot`);
  - `ref` — перехід з AI-чату (за реферером або `utm_source`), Google, Bing, іншого пошуку, іншого сайту, або
    `utm:<значення>`.
- **Що не рахується.** Прямий захід, внутрішній перехід, боти, 404, статика, POST.
- **Що зберігається.** Рядок на день (за `timezone` сайту), вид, джерело й шлях сторінки, з лічильником. IP, user agent
  і параметрів запиту нема. Дні, старші за `days`, прибирає `app:source-stats:prune` (cron, `docs/site-ops.md`).
- **Адмінка** → SEO → «Джерела трафіку»: фільтри за днем, видом, джерелом, сторінкою. «Експорт CSV» — сайт за період
  (`?site=<id>&from=РРРР-ММ-ДД&to=РРРР-ММ-ДД`), рядки `day;kind;source;path;hits`.
- **Обмеження.** Сторінка, яку віддає кеш CDN (наприклад, правило Cloudflare «кешувати HTML»), до рушія не доходить і не
  рахується.

### Анкети: форми не про послугу (`app.applications`, 02.11.2026)

Анкета перекладача, резюме, заявка партнера — не заявка клієнта: окремий запис `ServiceApplication`, адмінка → «Анкети»
(пункт є, лише коли в паку описана форма), **не йде в CRM** і **не рахується конверсією**. Лист — на «Адресу для анкет»
(адмінка → Налаштування → Форми, `forms.applications_email`, одна чи кілька через кому), інакше на `email` форми з паку;
без обох — лише в адмінці (попередження в лозі). Адреси заявок міста анкету не отримують.

```yaml
parameters:
    app.applications:
        translator:                                   # ключ форми: POST /application/translator
            title: {uk: Анкета перекладача, ru: Анкета переводчика}
            email: hr@example.com                     # запасна адреса
            required: [name, phone, email, languages] # базові name/phone/email і свої поля; типово [name, phone]
            consent: true                             # обов'язкова позначка згоди (поле consent)
            files: {max_files: 5, max_file_mb: 10, max_total_mb: 25,
                    mime: [application/pdf, application/msword, application/vnd.openxmlformats-officedocument.wordprocessingml.document, image/jpeg, image/png]}
            fields:                                   # лише ці поля потрапляють в анкету, решта з запиту відкидається
                city: {label: {uk: Місто, ru: Город}}                                  # type: text (типово), до 500
                languages: {label: {uk: Мови, ru: Языки}}
                work: {label: {uk: Види робіт, ru: Виды работ}, type: list,            # чекбокси work[]; лише значення з options
                       options: {written: {uk: Письмовий, ru: Письменный}, oral: {uk: Усний, ru: Устный}}}
                about: {label: {uk: Про себе, ru: О себе}, type: textarea}             # до 5000
```

- Захист — як у `/lead`: CSRF `sv_application`, пастка `website`, той самий ліміт частоти. Перевірки: обов'язкові поля,
  телефон (9–15 цифр), email, згода; помилка — флеш `application_error` на сторінці форми.
- `context` (звідки анкета) приймається завжди. Поля зберігаються з українськими підписами в порядку форми (`data`),
  у шаблоні — `application.value('languages')`.
- Файли — як у заявках (поза `public/`, `/admin/lead-file/<id>`, видалення з анкетою, `app:lead-files:prune`), ліміти —
  `files` форми поверх `app.lead_files`; DOC/DOCX, які finfo бачить як OLE/zip, уточнюються розширенням.
- Успіх — `/thank-you/?src=app-<ключ>`: подія `application_submit` (`form`, `city`, `site_host`), без `app.lead_events` і
  без конверсій Ads/Pixel; текст — ключ `thanks.text.<ключ>` паку (нема — загальний `thanks.text`).
- Шаблон: `services/partials/_application_form.html.twig` (параметри `form`, `lead_context`) — поля з конфігурації;
  `application_form(ключ, locale)` у Twig — опис форми для своєї розмітки (поля `name`, `phone`, `email`, свої, `consent`,
  `files[]`, `context`, дія `path('sv_application', {form: ключ})`, `enctype="multipart/form-data"`).
  Сторінка `app.pages` з шаблоном `form:translator` — один рядок у паку, `templates/services/page/form/translator.html.twig`:
  `{{ include('services/partials/_application_form.html.twig', {form: 'translator'}) }}`.

### Чистий HTML: без коментарів розробника (стандарт рушія з 25.10.2026)

Вимога власника: у `view-source` сторінок сайтів не має бути коментарів розробника — ні HTML `<!-- -->`, ні CSS `/* */`, ні JS
`/* */` та `// …`. Рушій робить це сам, на всіх сайтах, без правок паків:

- **Відповіді сайту** (`App\EventSubscriber\HtmlCommentsSubscriber`, після `CityWordsSubscriber`, лише `text/html` на хостах
  сайтів — не адмінка, не `/api`, не `/mcp`, не редиректи): один прохід по тексту без DOM (`App\ServiceSite\Html\CommentStripper`,
  сторінка 130 КБ — частки мілісекунди). Прибирається: HTML-коментарі (і маркери `<!--city-raw-->`, уже спожиті підміною міста),
  `/* */` у `<style>` з схлопуванням порожніх рядків, `/* */` і `// …` у `<script>` без `type` або з JS-типом. Контент з БД (тексти
  менеджерів) чиститься так само.
- **Не чіпається:** умовні коментарі `<!--[if …]>…<![endif]-->`, вміст `<pre>`, `<textarea>`, `<code>`, атрибути, JSON-LD
  (`application/ld+json`), `text/template`, ліцензійні `/*! … */`; `<noscript>` обробляється як HTML.
- **JS без ризику:** маленький токенайзер розрізняє рядки (`' " \``), шаблонні рядки з `${…}`, регулярні вирази (за попереднім
  токеном: після `( , = : [ ! & | ? { } ;`, `return` тощо) і URL у рядках. Якщо розбір непевний (незакритий рядок, regex без
  кінця) — скрипт лишається як є: краще коментар, ніж зламаний JS.
- **Статика теми** (`public/themes/<key>/*.css|*.js`, nginx віддає з `?v=`): при deploy, після `composer install`, у теці релізу
  виконується `app:html:strip-static public/themes` — тією ж логікою. Оригінали в паку не змінюються; `?v=` рахується з файлу
  релізу, тож кеш браузерів оновиться. Руками: `php bin/console app:html:strip-static <тека> [--dry-run]`.
- **Twig-шаблони рушія:** коментарі `{# … #}` на окремому рядку написані як `{#- … #}`, щоб не лишати порожніх рядків у виводі;
  у шаблонах паку (`templates/`) робіть так само.
- **Вимкнути** в паку: `app.html: { strip_comments: false }` (коментарі лишаться і в HTML, і в статиці теми — deploy команду
  викликає завжди, але вона прибирає лише коментарі, тож для «потрібних» коментарів вимикайте параметр і тримайте їх у
  `templates/` паку, а не в `themes/`). Перевірка на живому сайті — `bin/site doctor <key>` («коментарі у HTML: 0»).

### Калькулятор (стандарт рушія з 24.10.2026)

Калькулятор є на кожному сайті, де його є чим наповнити; режим обирає `App\ServiceSite\CalculatorAvailability` для міста запиту:

| Режим | Коли | Адреса (типова) | Що на сторінці |
|---|---|---|---|
| «за площею» (`area`) | у сайту є активні типи прибирання (адмінка → Калькулятор → Типи) | `/calculator-cleaning/`, `/ru/calculator-cleaning/` | тип × площа × коефіцієнти + додаткові послуги (клінінг, як було); міні-калькулятор на головній/послузі/районі |
| «за прайсом» (`pricelist`) | типів нема, але в прайсі міста є активні позиції з прапорцем **«У калькуляторі»** (`in_calculator`) | `/calculator/`, `/ru/calculator/` | акордеони категорія → послуга → нумеровані позиції прайсу: назва, ціна з прайсу (не редагується), обсяг з одиницею, «Разом» за рядок; «Сума» під послугою, «Всього» під категорією, загальна сума в підсумку; форма «Надіслати заявку з розрахунком» |
| нема | ні типів, ні позицій з прапорцем (або `app.calculator.mode: off`) | — | сторінка 404; кнопка «Повний розрахунок» під цінами, пункт меню, футер, sitemap — без калькулятора |

**Як увімкнути режим «за прайсом»** (santekhniky, elektryky та будь-який сайт «за позиціями»): в адмінці → Прайс (або REST/MCP `in_calculator: true`)
поставити «У калькуляторі» потрібним позиціям міста. Зважайте на одиниці: «Одиниця» (`unit_uk`/`unit_ru`: м², м. п., точка…) показується біля
поля обсягу, порожня = «шт.»; «Макс. кількість» (`max_qty`, типово 30) обмежує обсяг; ціна множиться на обсяг (обсяг 0 = позиція не обрана).
Позиція без числа (лише «Текст ціни», напр. «За домовленістю») обирається, у сумі йде як «+ ціна уточнюється». Поважаються «Не надається в містах»
і «Ціни не показувати в містах» послуги. Більше нічого вмикати не треба: кнопка під таблицею цін, пункт меню, sitemap і 301 зі старої адреси
`/calculator-cleaning/` з'являються самі. Заявка йде тим самим шляхом, що й з калькулятора площі (`sv_calc_lead`, лист + CRM, `lead_type: calculator`);
сума перераховується на сервері з цін БД — з форми приймаються лише id позиції й обсяг.

**Тексти** (ключі `servicesite`, пак перекриває в `translations/`): `prices.note` — примітка під таблицями цін на головній і сторінці послуги
(типово «Ціни на сайті орієнтовні. Остаточну вартість називає майстер після уточнення деталей.»; порожньо = не показувати); `calc.disclaimer` — та
сама примітка в підсумку калькулятора (обох режимів); `calc.pricelist.*` — підписи режиму «за прайсом» (`intro`, `col_*`, `unit_default` «шт.»,
`price_tbd`, `subtotal`, `group_total`, `submit`…); `meta.calculator_pricelist` — description сторінки. Для клінінгу («менеджер», а не «майстер»)
пак перекриває `prices.note` і `calc.disclaimer` своїм текстом. H1 обох режимів — `calc.h1` (`'%title% %in% %city%'`: «Калькулятор вартості
в Дніпрі», прийменник — `city_in` з урахуванням слова перед ним; `%title%` = `calc.title` паку; повернути H1 без міста — `calc.h1: '%title%'`);
на сайті з кількома живими містами (місто в розробці не рахується) під вступом — `calc.city_note` (`%cityGen%`: «Ціни в калькуляторі - для
Дніпра. В інших містах, де ми працюємо, вартість може бути іншою.»; порожній рядок — не показувати), бо прайс у кожного міста свій
(стандарт рушія з 25.10.2026).

**Умова лише для одного міста** (з v0.9.41): тексти паку спільні на всі міста, тому рядок на кшталт «Мінімальний виклик — від 1500 грн»
тільки для Києва задається в місті — адмінка «Міста» → «Контакти» → «Умова про ціни для міста» (`ServiceCity.priceNoteUk/Ru`, у сіді міста
ключі `price_note_uk` / `price_note_ru`; ru порожнє = uk). Заповнене поле виводиться рядком `.city-note` під таблицями цін (головна, послуга,
поруч із `prices.note`), над `calc.disclaimer` в підсумку калькулятора обох режимів і під заголовком форми заявки (інлайн і модалка).
Порожнє — нічого не виводиться, сайти без поля не змінюються.

**Без ціни й без площі** (сайт, якому калькулятор потрібен як структурована заявка, а тарифів ще нема): `app.calculator.area:
{quote: false, quantity: false, lead_fields: true}`. Сторінка «за площею» показує типи й коефіцієнти без сум, без повзунка площі й без платних
опцій, вступ — `calc.no_quote_intro`, у підсумку — `calc.no_quote_note`; у формі — поля `app.lead_fields` (значення в `ServiceLead.details`,
у CRM — `detail.<key>`). У заявці замість суми — рядок `calc.no_quote_note`, площі нема. Міні-калькулятор (`_calc_mini`) — типи посиланнями
на сторінку калькулятора з передвибором (`?type=`).

**Адреса** — `app.calculator.path` (таблиця вище). У шаблонах і паках посилання лишається `path('sv_calculator')`; показувати його — лише коли
`calculator_available()` (Twig; `site_has_calculator(site)` — старе ім'я з тим самим змістом).

### CRM сайту (`app.crm`, 13.10.2026)

Заявка спершу зберігається в БД і йде листом, потім — best effort — у CRM через конектор
(`App\ServiceSite\Crm\LeadCrmConnector`: `none`, `pipedrive`, `bitrix24`, `telegram`; нова CRM = новий клас конектора). Помилка CRM
заявку не губить: текст лягає в «Помилка CRM» в адмінці, добирає `app:crm:sync` (крон, `docs/site-ops.md`). Поля заявки
нейтральні: `crm_external_id` (id ліда/угоди), `crm_system`, `crm_synced_at`, `crm_error`.

| `system` | Що робить | Налаштування | Доступ (`.env.local`) |
|---|---|---|---|
| `auto` (дефолт) | як до конекторів: Pipedrive за наявності токена, інакше `none` | — | — |
| `none` | лише БД і лист | — | — |
| `pipedrive` | контакт (без дубля за номером) + лід у Leads Inbox + примітка | `app.pipedrive` | `PIPEDRIVE_API_TOKEN`, `PIPEDRIVE_OWNER_ID` |
| `bitrix24` | `crm.contact.add` → `crm.deal.add` з `CONTACT_ID`; `crm_external_id` = id угоди | `app.crm.bitrix24` | `BITRIX24_WEBHOOK_URL` |
| `telegram` | повідомлення в чат (Bot API `sendMessage`): ім'я, телефон, послуга, сторінка, джерело/UTM, текст; `crm_external_id` = `message_id`. Це сповіщення, не CRM; активний лише один конектор, тож разом з Bitrix24/Pipedrive не працює | — | `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID` |

`app.crm.bitrix24` (усі ключі необов'язкові; рушій не знає UF-кодів клієнта — вони лише тут):
`category_id` (воронка), `stage_id`, `title` (дефолт `'Lead from: {host}'`), `source_id` (`website`), `utm_medium_default`
(`'_organic'` — коли в заявці нема utm_medium), `register_sonet_event` (`true`), `contact_fields` і `deal_fields` —
мапи «поле Bitrix → значення». Значення: назва джерела (`page_url` — повна адреса сторінки форми, `site_url` —
`https://<хост>/`, `host`, `city`, `service` — послуга, обрана в полі форми з `source: services`, інакше назва послуги зі
сторінки форми, `name`, `phone`, `email` (перше поле `type: email` з `app.lead_fields`), `details` (усі додаткові поля
блоком «Поле: значення»), `detail.<key>` (значення одного поля: `detail.doctor`, `detail.date` у форматі Y-m-d), `message`, `comments` (зведення для менеджера), `utm_source|medium|campaign|content|term`, `click_id`, `referrer`,
`landing_url`, `locale`, `lead_id`); шаблон з `{джерело}` (`'Замовлення дзвінка: {service}'`, висячий `: ` без
значення прибирається); `'=текст'` — константа дослівно (навіть якщо збігається з назвою джерела); інший рядок чи
число — константа. Порожні значення не передаються. Стандартні поля угоди (`TITLE`, `SOURCE_ID`, `CATEGORY_ID`,
`STAGE_ID`, `COMMENTS`, `UTM_*`) `deal_fields` може перекрити. Адресу вебхука в пак класти заборонено (`bin/site validate`
відмовить).

```yaml
parameters:
    app.crm:
        system: bitrix24
        bitrix24:
            category_id: 29
            stage_id: 'C29:NEW'
            contact_fields:
                UF_CRM_AAAA: 'Замовлення дзвінка: {service}'   # без послуги поле не шлеться (усі підстановки порожні)
                UF_CRM_BBBB: page_url
                UF_CRM_CCCC: 'Україна'
            deal_fields:
                UF_CRM_BBBB: page_url
                UF_CRM_DDDD: site_url
```

### Поля форми заявки й згода (`app.lead_fields`, `app.lead_consent`, 20.10.2026)

Для сайтів, де форма — це запис на прийом (послуга, лікар, дата) чи запит на розрахунок (маршрут, вага, габарити), а не
лише «телефон, ім'я, повідомлення». За замовчуванням обидва параметри вимкнені — форми як були.

Поля з'являються в типовій формі рушія (`_lead_form.html.twig`: інлайн-форма й модалка) і в будь-якій формі паку з
`action="{{ path('sv_lead') }}"`, де вставлено `{% include 'services/partials/_lead_fields.html.twig' %}` (поля + згода),
або цикл по `lead_fields(locale)` зі своєю розміткою (ім'я поля — `details[<key>]`, елемент: `name`, `label`,
`label_full`, `type`, `required`, `group`, `placeholder`, `options[{value, label, selected}]`, `min`/`max` для дати).
Коротка форма паку без полів (лише телефон та ім'я — «передзвоніть мені») `details[…]` не шле, і обов'язкові поля їй не
вимагаються; форма з полями шле `details` і перевіряється повністю.

| Ключ поля | Що це |
|---|---|
| `key` | `[a-z0-9_]`, унікальний; не `phone`, `name`, `message`, `website`, `lead_type`, `consent` |
| `label`, `group`, `placeholder`, `unit` | `{uk, ru, en, es…}` (порожнє ru = uk; мова без підпису — українською) або рядок для всіх мов; `group` — підзаголовок групи (fieldset), `unit` — у підписі через кому («Вага, кг») |
| `type` | `text` · `number` (`1200`, `12,5`) · `email` · `tel` · `select` · `date` |
| `required` | `true` — без значення заявка не приймається (у браузері й на сервері) |
| `source` (select) | `services` — послуги, що надаються в місті запиту (на сторінці послуги вона обрана сама); `team` — блок «Команда» міста («Ім'я (посада)»); `list` — свій список `options` |
| `options` (list) | рядки або `{ value, label: {uk, ru, en…} }` |
| `min_days`, `max_days` (date) | найраніша й найпізніша дата від сьогодні (дефолт 0 і 366) |

Помилка в описі полів (ключ, тип, `list` без `options`) — сайт не стартує з текстом помилки, тож smoke `bin/site deploy`
зупинить викладку; перевіряйте на стенді.

Філія = місто запиту (`ServiceLead.city`, хост), окремого вибору філії нема: варіанти `services`/`team` — лише цього міста.
Джерело, якого рушій не знає (розділ ще не злитий), або порожній список у місті — поле не показується й не перевіряється,
форма не ламається (у лозі попередження). Новий розділ (лікарі, майстри) додає своє джерело класом з
`App\ServiceSite\LeadOptionSource` (`name()` + `options(city)`), реєструвати нічого не треба.

**Разом з `app.lead.extra_fields` (#80).** Набори незалежні: поля `app.lead_fields` форма шле як `details[<key>]`, вони
лягають у `ServiceLead.details` і перевіряються (тип, обов'язковість); ключі `app.lead.extra_fields` — полями верхнього рівня
(`address`), у `ServiceLead.extra`, без перевірки. Обидва набори є в листі, адмінці й CRM; калькулятор теж приймає обидва
(поля заявки — з `app.calculator.area.lead_fields: true`). Пак лише з одним із наборів поводиться як раніше. Той самий
ключ в обох наборах (або `details` в `app.lead.extra_fields` поруч із полями заявки) — помилка `bin/site validate` і
збирання контейнера, а не мовчазне перекриття.

Що бачить менеджер: значення лягають у `ServiceLead.details` (select — підпис обраного варіанта українською, дата — Y-m-d)
і рядками «Поле: значення» в кінець `message` (дата — 25.10.2026). Тож лист, «Повідомлення» в адмінці, примітка
Pipedrive і COMMENTS Bitrix24 показують їх без налаштувань; у списку заявок адмінки — колонка «Поля форми». У мапі
`app.crm.bitrix24` — джерела `detail.<key>`, `details`, `email`, `service` (див. «CRM сайту»). Події аналітики не
змінюються: `/thank-you/` і `app.lead_events` як були.

Згода (`app.lead_consent.enabled: true`): чекбокс у формі заявки й обох формах калькулятора; без галочки сервер заявку не
приймає, час згоди — `ServiceLead.consentAt` (адмінка, рядок у листі). Тексти: `text` з `{policy}` на місці посилання,
`policy_text`, `policy_url` — `{uk, ru, en…}` (ru порожнє = uk); мова без тексту в паку — переклади рушія `lead.consent` /
`lead.consent_policy` цією мовою і політика конфіденційності сайту мовою сторінки (`sv_legal_path('privacy')`; текст політики —
адмінка, Сайти-бренди). **Перед увімкненням** перевірте свої шаблони
паку з формами `sv_lead`/`sv_calc_lead`: у кожній має бути `_lead_fields.html.twig` або `_lead_consent.html.twig`, інакше
заявки з такої форми сервер відхилить.

```yaml
parameters:
    app.lead_fields:
        - { key: service, label: { uk: Послуга, ru: Услуга }, type: select, source: services, required: true, placeholder: { uk: Оберіть послугу, ru: Выберите услугу } }
        - { key: doctor, label: { uk: Лікар, ru: Врач }, type: select, source: team, placeholder: { uk: Будь-який лікар, ru: Любой врач } }
        - { key: date, label: { uk: Бажана дата, ru: Желаемая дата }, type: date, min_days: 0, max_days: 60 }
        - { key: time, label: { uk: Зручний час, ru: Удобное время }, type: select, options: [ { value: am, label: { uk: Зранку, ru: Утром } }, { value: pm, label: { uk: Після обіду, ru: После обеда } } ] }
    app.lead_consent:
        enabled: true
        text: { uk: 'Погоджуюсь на обробку персональних даних відповідно до {policy}', ru: 'Соглашаюсь на обработку персональных данных в соответствии с {policy}' }
        policy_text: { uk: політики конфіденційності, ru: политикой конфиденциальности }
        policy_url: { uk: /privacy-policy/, ru: /ru/privacy-policy/ }
    app.crm:
        system: bitrix24
        bitrix24:
            deal_fields: { UF_CRM_DOCTOR: detail.doctor, UF_CRM_DATE: detail.date, TITLE: 'Запис: {service}' }
```

Категорія в nested-схемі має прапорець «Посадкова сторінка» (адмінка, `ServiceCategory.landing`, типово так): ні — сторінка
`/services/<кат>/` лишається (адреси послуг не змінюються), але noindex,follow, без sitemap і без посилань з каталогу й крихт.
Верх сторінки категорії — як у послуги (H1, лід = `desc` без HTML, кнопки; картинка справа) на всіх сайтах.

Послуга по містах (14.10.2026): в адмінці послуги, блок «Міста» — «Не надається в містах» (послуги там нема в каталозі,
категорії, на головній, у районах, футері, sitemap, «інших послугах», калькуляторі; сторінка послуги на хості такого міста →
301 на місто, де вона є, апекс першим, або 404; категорія без жодної послуги в місті зникає) і «Ціни не показувати в
містах» (послуга є, але без таблиці цін, вкладки цін на головній, Offer у JSON-LD і калькулятора; прайс лишається).
Ціни самі по собі теж за містом (ServicePrice.city): місто без рядків прайсу показує послугу без таблиці.

Тексти під місто (10.2026, проти дублів між хостами): `ServiceItemCity` (назва/лід/описи/FAQ/SEO послуги для міста),
`ServiceCategoryCity` (те саме для категорії), `ServiceCity.about` (власний «Про нас» міста) — у БД, адмінка «… тексти по містах»;
порожнє поле = значення з базової сутності (Twig `ov(override, base, 'поле', locale)`); у списках послуг (каталог,
категорія, головна, «інші послуги») назва — з самої послуги, без міста (власник 11.10.2026: «у списку назва міста виглядає
спамно»), лід у картках категорії — `item_text(item, 'lead', locale)` з перевизначенням поточного міста; H1/title/крихти/JSON-LD
сторінки послуги — з перевизначення.

### Адреси від кореня: схема `slug` і сторінки `app.pages` (20.10.2026)

Для сайту, що переїжджає зі старої CMS з адресами `/<слаг>/` (послуги, хвороби, напрями, «Вакансії», «Ліцензії») 1:1.
Дві незалежні можливості, обидві вимкнені за замовчуванням і на наявних сайтах нічого не змінюють:

| Що | Параметр | Адреси |
|---|---|---|
| Послуги й категорії від кореня | `app.catalog.url_scheme: slug` | послуга `/<слаг>/`, `/ru/<слаг ru>/`; категорія `/<слаг>/` (сторінка категорії як у nested, у карті сайту; `landing: false` — noindex). Крихти: Головна → категорія → послуга (без «Каталог», як у root). `/services/` лишається сторінкою «Усі послуги» |
| Сторінки | `app.pages: true` | `/<слаг>/`, дочірня `/<батько>/<слаг>/` (один рівень), ru — `/ru/…`; працює з будь-якою схемою каталогу |

Порядок розбору `/<x>/`: фіксовані сторінки рушія (`/about/`, `/services/`, `/contacts/`, префікс блогу …) → сторінка
`app.pages` → послуга → категорія (схема `slug`) / `/<категорія>/` (схема `root`) → 301 з `app.legacy_redirects` → 404.
`app.gone_prefixes` (410) і legacy-301 спрацьовують ще до роутингу. Маршрути з однаковим шаблоном розводить умова
маршруту `service('root_slugs').matches(…)` (`App\ServiceSite\RootSlugs`): маршрут спрацьовує лише для наявного активного
запису з таким слагом цієї мови, інакше роутер іде далі — невідомий слаг не стає «категорією» і не дає 500.

**Збіги слагів.** У корені живуть фіксовані розділи (`CatalogUrls::RESERVED_SEGMENTS` + префікс блогу), сторінки, категорії
(root, slug) і послуги (slug). Два записи на одній адресі (з урахуванням ru: порожній `slugRu` = uk-слаг) — одна з
адрес недосяжна. Адмінка не дає зберегти такий слаг (послуга, категорія, сторінка: помилка біля поля «Слаг uk/ru» з тим,
чим адреса зайнята); дані, що прийшли імпортом/seed, показує `bin/console app:site:slugs [slug сайту]` (код 1 — є збіги)
і `bin/site doctor` (FAIL «слаги в корені»). Слаг послуги й категорії — до 160 символів (було 64; міграція 20261020161500).

**Сторінки** (`ServicePage`, адмінка → «Сторінки», пункт є лише з `app.pages: true`): сайт, батько (лише сторінка верхнього
рівня), заголовок і слаг uk/ru, вступ, текст (редактор), обкладинка, **галерея** (вкладка «Галерея»: скани ліцензій і
сертифікатів — сіткою без обрізання, Liip `page_gallery`, клік відкриває оригінал), «У футері» (посилання в нижньому меню),
порядок, «Не показувати в містах» (на хості такого міста — 404, нема в карті й футері), SEO, `app.custom_fields.page`.
Сторінка з дочірніми показує їх списком (вакансії); вимкнений батько вимикає дочірні; батька з дочірніми адмінка не видаляє.
Карта сайту — на кожному хості свої видимі сторінки. Шаблон — `services/page/show.html.twig` (пак перекриває цілком або
блоками через `extends '@engine/services/page/show.html.twig'`: `title`, `metaDescription`, `page_body` — вступ і текст,
`page_extra` — частина за шаблоном; різні сторінки — розгалуження за `page.slugUk` або `page.template`).
Наповнення з YAML — `pages:` у `app:site:seed` (`slug`, `slug_ru`, `parent`, `title_uk`, `h1_uk`, `lead_uk`, `desc_uk` або
`body_uk`, `meta_*`, `template`, `items`, `noindex`, `in_sitemap`, `position`, `footer`, `active`, `hidden_cities`).

**Поля, обкладинка й галерея сторінки з seed** (26.11.2026) — каталог на сторінках (будинки, вакансії, авто) наповнюється
одним `app:site:seed`, без SQL і скриптів паку:

```yaml
pages:
  - slug: 390-edge-of-woods
    parent: homes-for-sale
    title_en: 390 Edge Of Woods
    extra: { price: 11950000, village: Water Mill, note: { uk: 'Нова', en: 'New build' } }
    cover: { file: img/390-front.jpg, alt: 'Front of the house' }
    gallery:
      - { file: img/390-front.jpg, caption: 'Вид спереду', caption_en: 'Front view' }
      - { file: img/390-kitchen.jpg, caption_en: 'Kitchen' }
```

- `extra` — значення `app.custom_fields.page`. Скаляр пишеться мовами розгортання (`app.locales`; ru окремо не пишеться —
  бере uk; на розгортанні без uk, напр. `[en, es, ru]`, пишеться й ru), мапа `{uk, ru, en}` — як є. Ключі, яких у файлі нема, лишаються (внесене в адмінці); `null` чи порожній
  рядок прибирає ключ.
- `cover` (`файл` або `{file, alt}`) і `gallery` (`file`, `caption` = `caption_uk`, `caption_ru`, `caption_en`, `position`):
  шлях файлу — відносно теки `seed.yaml`, далі — кореня паку (коли seed лежить у `content/`), лише в межах паку;
  JPG/PNG/WebP до 10 МБ. Копія лягає в `media/service_page` під унікальним іменем, як з адмінки. Повторний seed упізнає
  вже залитий файл за вмістом: нічого не дублює, оновлює підпис і порядок. Зображення, яких у файлі нема, не
  видаляються (це робить адмінка). `--dry-run` файлів не копіює. Seed запускати там, де лежать файли паку.
- Підпис галереї: `img.caption(locale)` — підпис мовою сторінки, порожній англійський чи російський = український
  (`img.loc('caption', locale)` для en фолбеку не має). Поле «Підпис en» у вкладці «Галерея» є на розгортаннях з `en`.

**Шаблони сторінок, H1, noindex** (02.11.2026; поля сторінки — адмінка, seed, REST/MCP `kind=pages`):

| `template` | Що під текстом | Перекрити в паку |
|---|---|---|
| `page` (типово) | нічого — лише вступ і текст | — |
| `hub` | картки обраних послуг (поле «Послуги хаба», `items:` у seed — slug послуг будь-яких категорій сайту) у порядку каталогу; вимкнені й не надавані в місті не показуються | `templates/services/page/_hub.html.twig` (змінна `hubItems`) |
| `sitemap` | HTML-карта: категорії → послуги, сторінки з дочірніми, статті (лише на апексі), розділи (послуги, райони, калькулятор, про нас, відгуки, FAQ, контакти). Ті самі правила, що в `sitemap.xml`: без noindex-записів, непосадкових категорій і сторінок «не в карті» | `templates/services/page/_sitemap.html.twig` (змінна `htmlSitemap`: `catalog`, `pages`, `posts`, `fixed`) |
| `form:<ключ>` | форма `services/page/form/<ключ>.html.twig` (з паку чи рушія; файлу нема — сторінка без форми). У рушії: `form:lead` — стандартна форма заявки | свій файл у `templates/services/page/form/` паку (контекст: `site`, `city`, `page`, `locale`) |
| `view:<ключ>` | уся сторінка шаблоном паку `services/page/view/<ключ>.html.twig` замість `show.html.twig` (з 02.12.2026; калькулятор, своя розмітка, свій JS у `block javascripts`); файлу нема — звичайна сторінка | `{% extends 'services/page/show.html.twig' %}` і свої блоки (`page_body`, `page_extra`, `javascripts`); змінні ті самі, що в `show.html.twig` |

- **H1** — поле «H1» (`h1_uk/ru`), порожньо = заголовок; заголовок лишається назвою в меню, крихтах, списках і `<title>`.
- **noindex** сторінки (і всіх її дочірніх): `noindex, follow` у meta і `X-Robots-Tag`, поза `sitemap.xml` і HTML-картою;
  **«У карті сайту»** вимкнено — сторінка індексується, але її нема в обох картах.
- **Авто-301** при зміні слага сторінки — як у постів (адмінка, API, seed); разом з батьком переїжджають і дочірні.
  Зміна батька правила не створює — додати вручну (SEO → Редиректи).

**noindex послуги й категорії** (02.11.2026): прапорець «Не індексувати» в адмінці, `noindex: true` у seed (`items:`,
`categories:`), REST/MCP поле `noindex`. Сторінка жива (меню, каталог, хаб, крихти), але `noindex, follow` у meta (через
`pageNoindex` у base) і `X-Robots-Tag`, поза `sitemap.xml` і HTML-картою. Для категорії — окремо від «Посадкова сторінка»:
посадкова з noindex лишається з посиланнями, непосадкова (`landing: false`) — як і раніше. Пак, що перекриває
`catalog/item.html.twig` і сам виводить `<meta name="robots">`, може прибрати свій тег — заголовок рушій ставить сам.

**H1 і noindex інших записів.** Поле «Заголовок H1» (`h1_uk/ru/en/es`; порожньо = заголовок) є також у послуг, категорій і
статей; місто з власним заголовком послуги чи категорії показує свій. «Не індексувати» є також у статей і районів: те саме
`noindex, follow`, поза `sitemap.xml` і HTML-картою. У районів H1 — поле «Заголовок». Поля — адмінка й REST/MCP. Пак, що
перекриває ці шаблони, виводить H1 через `item.h1(locale)`, `category.h1(locale)`, `post.h1(locale)`.

**Як увімкнути на паку** (новий сайт або переїзд; на живому сайті — спершу `app:site:slugs` на копії БД):

```yaml
# config/parameters.yaml паку
parameters:
    app.catalog.url_scheme: slug      # послуги й категорії від кореня (за потреби; сторінки працюють і з flat/nested/root)
    app.pages: true                   # сторінки від кореня
    app.blog_prefix: novosti          # якщо в старого сайту інший розділ новин
```

Далі: `bin/site validate <key>` → деплой (міграція створить таблиці сторінок) → адмінка «Сторінки» або `pages:` у seed →
`bin/console app:site:slugs` (0 збігів) → `bin/site doctor <key>` → жива перевірка `/<послуга>/`, `/<категорія>/`,
`/<сторінка>/`, `/ru/…`, невідомого `/<x>/` (404) і `sitemap.xml` кожного хоста.

Що лишається в БД (адмінка), а не в паку: назва й апекс-домен бренду, schema.org-тип, «Про нас», юридичні тексти
(`ServiceSite`); хости, телефони, email, адреси, GTM/gtag, карти, noindex, тексти головної, FAQ (`ServiceCity`);
каталог, ціни, райони, відгуки, блог, роботи, калькулятор.

### Розділи статей: `app.post_sections` (з 12.12.2026)

Кілька списків статей зі своїми адресами: новини на `/news/`, блог на `/blog/` тощо. Стаття належить одному розділу.

```yaml
parameters:
    app.post_sections:
        news: { prefix: news }      # ключ: [a-z][a-z0-9-]*, до 32 символів; prefix — перший сегмент адреси
        blog: { prefix: blog }
    app.post_section_default: news  # розділ статей без розділу; порожньо — перший ключ
```

- **Не задано (типово)** — усе як до розділів: один розділ з `app.blog_prefix`, без нових маршрутів, полів в адмінці
  й рядків у карті сайту. Значення `ServicePost.section` тоді ігнорується.
- **Задано** — `app.blog_prefix` не діє. Якщо він поруч і відрізняється від префікса типового розділу, `bin/site validate`
  попереджає. Помилка validate і збирання контейнера:
  - ключ не за шаблоном;
  - два розділи з одним префіксом;
  - префікс збігається з фіксованим розділом сайту (`CatalogUrls::RESERVED_SEGMENTS`), мовою (`app.locales`) чи першим сегментом калькулятора;
  - `app.post_section_default` не з `app.post_sections`.
- Сторінки `app.pages` і корінь каталогу не можуть зайняти префікс розділу (він у зарезервованих сегментах).
- **Адреси.** Список `/<префікс>/`, сторінки `/<префікс>/page/<n>/`, стаття `/<префікс>/<слаг>/` — усіма мовами й на
  всіх хостах, як і раніше. Стаття під префіксом іншого розділу → 301 на свою адресу (та сама мова й хост). Невідомий
  слаг → 404. Розділ статті без розділу (`null`) чи з розділом, якого вже нема в паку, — типовий.
- **Списки** показують лише свої статті. Пагінація, `rel=prev/next`, canonical, hreflang і `app.page_meta` теж свої.
  `app.page_meta` бере спершу `sv_blog.<ключ>` (`sv_blog_page.<ключ>`), а голий `sv_blog` — лише для типового розділу.
- **Карта сайту** (`sitemap.xml`, `sitemap-<мова>.xml`, HTML-карта): список кожного розділу, де є статті, і кожна стаття
  лише під своїм префіксом. Хлібні крихти статті (HTML і JSON-LD) ведуть на її розділ.
- **Адмінка**, коли розділів більше одного: поле «Розділ» у формі статті, колонка й фільтр у списку. Зміна розділу
  правила редиректу не створює: стара адреса й так відповідає 301. Зміна слага разом із розділом записує авто-301 зі
  старої адреси старого розділу.
- **API.** REST `/api/admin/v1` і MCP: поле `section` у читанні й записі (`null` — типовий розділ), невідомий ключ — 422.
  content-studio (`PUT /api/studio/articles/{id}`): необов'язкове `section`; без нього нова стаття йде в типовий розділ,
  наявна лишає свій.
- **Seed:** `posts[].section`.

**Шаблони блогу** (`services/blog/index.html.twig`, `show.html.twig`) отримують `section`:

| Ключ | Що |
|---|---|
| `section.key` | ключ розділу; без розділів — `null` |
| `section.prefix` | префікс адреси (`news`) |
| `section.has_posts` | чи є в розділі опубліковані статті поточною мовою |
| `section.default` | чи це типовий розділ |

Функції Twig (дозволені й у живій темі):

| Функція | Що |
|---|---|
| `site_has_posts(site, '<ключ>')` | чи є статті в розділі поточною мовою (меню не показує порожній розділ); невідомий ключ — `false`; без розділів — як `site_has_blog(site)` |
| `post_path(post, locale?)`, `post_url(post, locale?)` | адреса статті під префіксом її розділу. Замість `path('sv_blog_post', {slug})`: та веде на типовий розділ, а стаття іншого відповість 301 |
| `post_section_trans(section, field, fallback, params?)` | переклад `blog.section.<ключ>.<field>` (домен `servicesite`), без нього — `fallback` |

Посилання на список розділу: `path('sv_blog', {blog_section: '<префікс>'})`. Без параметра — типовий розділ.

Заголовки розділу пак задає в `translations/servicesite.<мова>.yaml`:

```yaml
blog.section.news.title: 'Новини компанії'   # <title> списку; без нього — title.blog
blog.section.news.h1: 'Новини'               # H1; без нього — blog.h1
blog.section.news.nav: 'Новини'              # крихти й меню; без нього — nav.blog
blog.section.news.meta: 'Новини компанії…'   # description; без нього — meta.blog
```

Міграція `Version20261212100000` (колонка `service_post.section`, індекс `site_id, section`) — адитивна.

### Власні сторінки кейсів і команди: `app.entity_pages`

```yaml
app.entity_pages: { work: case, member: master }   # тип => перший сегмент адреси; типи лише work і member
```

Адреса — `/<префікс>/<slug>/` (ru — `/ru/<префікс>/<slug>/`). Сторінка є лише в активного запису із заповненим «Слаг uk»;
порожній слаг іншої мови = слаг uk. Слаг унікальний у місті запису, а кейс без міста — серед усіх міст. Такий кейс
відкривається на кожному міському хості, але canonical і sitemap — лише апексу. Посилання: `entity_url(record, locale)` →
адреса або `null` (сторінки нема). Типові галерея робіт і блок команди посилаються самі; шаблон паку викликає
`entity_url()` сам. Шаблон сторінки — `services/entity/show.html.twig`. Префікс не може збігатися з маршрутами сайту,
мовами, префіксами статей і калькулятора, а в `url_scheme: root` — зі слагами розділів послуг із seed
(`bin/site validate` відмовляє). Сторінка з тим самим слагом (`/case/` як список) дозволена.

### Зв'язки між записами: `app.relations` (з 10.12.2026)

Пак описує, які записи з якими пов'язані («стаття → автор», «кейс → послуги», «стаття → рубрики»), а рушій дає таблицю
`service_relation`, вкладку «Зв'язки» в адмінці, функцію Twig і запис через seed та API. Без `app.relations` нічого не змінюється.

```yaml
app.relations:
    post_items:                  # ключ зв'язку: [a-z0-9_], до 40 символів
        from: post               # звідки: item | post | category | page | work | member | review | district
        to: item                 # куди — той самий перелік
        multiple: true           # false — одне значення (за замовчуванням true)
        ordered: true            # порядок вибору зберігається (інакше — за ід)
        primary: true            # перший у списку — основний (related_primary); потребує multiple
        label: { uk: Послуги статті, ru: Услуги статьи }
        reverse: { key: item_posts, label: { uk: Статті послуги } }     # читання з протилежного боку
    author:
        from: post
        to: page
        to_parent: team          # to: page — лише сторінки з батьком team (slug_uk)
        multiple: false
        label: { uk: Автор }
        reverse: { key: author_posts, label: { uk: Публікації автора }, editable: true }   # двосторонній: статті обирають і в картці автора
    case_items:
        from: page
        from_parent: cases       # from: page — зв'язок є лише в сторінок з батьком cases
        to: item
        to_category: [svc]       # to: item — лише послуги цих розділів (slug_uk)
        label: { uk: Послуги кейсу }
    case_districts: { from: page, from_parent: projects, to: district, reverse: { key: district_cases } }
```

Для цілей `to: district` необов'язковий список `to_city: [kyiv]` обмежує вибір районами цих міст за їхніми слагами.
Без `to_city` доступні райони всіх міст сайту. В адмінці поруч із назвою району показано місто.

- **Twig:** `related(entity, key)` — пов'язані записи в порядку зв'язку, лише активні й ті, що є мовою сторінки; необов'язковий
  третій аргумент — мова. Зворотний бік читається тією ж функцією за `reverse.key`, наприклад `related(district, 'district_cases')`.
  `related_primary(entity, key)` — основний запис (`primary: true`) або перший у списку. Для районів на en/es потрібне заповнене поле `name_en` або `name_es` відповідно.
- **Адмінка:** за замовчуванням зв'язок односторонній: вкладка «Зв'язки» лише на записах, з яких він виходить (`from`).
  `reverse.editable: true` робить його двостороннім: такий самий вибір є і в картці цілі (запис у `service_relation` один).
  Вибране з боку цілі стає в кінець списку джерела, порядок і основний у ньому не змінюються; при `multiple: false` вибір
  замінює попереднє значення. На новому записі зворотний список з'являється після першого збереження. Seed і API
  записують лише з боку `from`. Вибір із пошуком, порядок = порядок вибору. Для сторінки зв'язок із `from_parent` видно, коли
  батьківську сторінку вже обрано й збережено: на новій сторінці вкладка з'явиться після першого збереження.
- **Seed:** `relations: {ключ: [slug_uk…]}` у `categories`, `items`, `posts`, `pages`, `districts` (записуються після основного
  збереження; список у файлі замінює попередній, ключі, яких у файлі нема, не чіпаються). Цілі шукаються за `slug_uk` на тому
  ж сайті. Якщо після фільтра `to_city` одному слагу району відповідають кілька міст, seed повертає помилку з їхнім переліком.
  Типи без slug (`work`, `member`, `review`) у seed не підтримуються.
- **API:** `PATCH /{site}/<вид>/{id}` приймає `relations: {ключ: [slug_uk…]}`, відповідь PATCH і GET віддають `relations: {ключ: [ід…]}`, зокрема для `districts`.
- **Цілісність:** зв'язок не мовний, зовнішніх ключів нема. Видалення запису в адмінці чи API прибирає його зв'язки з обох
  боків. Видалення цілого сайту каскадом БД рядки `service_relation` лишає (читання їх ігнорує).
- **Один сайт.** Зв'язок можливий лише між записами одного сайту (бренду): у виборі адмінки чужих записів нема, API і seed відповідають помилкою.
- **`primary` не змінює адресу сторінки.** Це лише позначка «основний» у списку (`related_primary`, порядок читання). Адреса, хлібні
  крихти й JSON-LD статті, лічильники й списки рубрик (запит satelits «кілька рубрик у статті») на ньому поки не побудовані: шаблон
  паку бере `related_primary(post, 'post_categories')` сам.
- `service_page_item` (послуги хаба сторінки) — окремий вбудований зв'язок, у `app.relations` не входить.

### Списки записів: `record_list()`

`record_list(тип, параметри, мова)` — записи поточного сайту будь-якого з типів `category`, `item`, `page`, `post`, `work`,
`member`, `review`. Показується лише те, що й у типових списках: активні записи (статті — опубліковані), доступні в місті
запиту та є мовою сторінки (як у `related()`); категорії — лише з послугами в місті; сторінки — без технічних сторінок
глобальних блоків. Повертає `{items, total, page, pages}`.

| Параметр | Значення |
|---|---|
| `where` | `{поле: значення}` або `{поле: [значення…]}`: поле запису (`title`, `slugUk`, `category`, `parent`, `section`, `city`…; пов'язаний запис — сам запис або ід, `null` — порожнє) чи ключ `app.custom_fields` |
| `related` | `{ключ app.relations: запис}` — лише записи, які повернув би `related(запис, ключ)`, у порядку зв'язку |
| `sort` | `'поле'`, `'-поле'` — за спаданням; без нього — порядок типових списків або зв'язку |
| `limit`, `page` | записів на сторінці (0 — усі) і номер сторінки з 1 |
| `exclude` | запис або список записів, які не показувати (наприклад, поточний) |

```twig
{% set list = record_list('post', {limit: 6, page: app.request.query.get('page', 1), exclude: post}) %}
{% for p in list.items %}<a href="{{ post_path(p) }}">{{ p.loc('title', sv_locale()) }}</a>{% endfor %}
{% set siblings = record_list('page', {where: {parent: page.parentPage}, exclude: page, sort: 'title'}).items %}
```

Невідомий тип, параметр, поле чи зв'язок — помилка рендера.

#### Коли район має власну сторінку: `app.district_live`

Типово `app.district_live: ~`: усі активні райони доступні, навіть без зв'язків. Щоб публікувати сторінку району
після появи першого кейса, додайте до `config/parameters.yaml` паку:

```yaml
app.relations:
    case_districts:
        from: page
        from_parent: projects
        to: district
        reverse: { key: district_cases }

app.district_live:
    relation: district_cases
    min: 1
    redirect: /projects/
```

Призначте кейсу район у вкладці «Зв'язки» або через `relations: {case_districts: [slug-району]}` у seed. Поле `relation`
приймає прямий ключ від району або `reverse.key`, що читається від району. `min` — ціле число від 1. Поріг рахує
активні пов'язані записи, доступні мовою сторінки, за тими самими правилами перекладу, що й `related()`.

На `/districts/` неопубліковані райони залишаються в групах як назви з позначкою. Twig-функція `district_live(district)`
перевіряє доступність мовою запиту. Прямий запит до неопублікованого району повертає 301 на шлях `redirect`
мовою запиту (наприклад, `/ru/projects/`) або 404, якщо `redirect: null`. Посилання на такі райони відсутні
в сусідах, блоках послуг, XML-карті та HTML-карті. При ввімкненому порозі HTML-карта виводить доступні
сторінки районів під посиланням на розділ районів.

### Порядок підключення паку (що робить `bin/site deploy`; руками — лише для локального стека)

1. `cp site-<key>/config/parameters.yaml <рушій>/config/site/parameters.local.yaml`
2. `rsync -a site-<key>/themes/<key>/ <рушій>/public/themes/<key>/`
3. `cp site-<key>/translations/*.yaml <рушій>/translations/site/`
4. `.env.local` на сервері (секрети), `composer install --no-dev -o`, `bin/console cache:clear`,
   `bin/console doctrine:migrations:migrate`.
5. Жива перевірка (головна, каталог, послуга, район, форма, адмінка, sitemap, robots, hreflang) + `/analytics-healthcheck`.

### Локальний стек рушія

`docker-compose.local.yml`: проєкт `service-engine`, nginx на `8113`, MySQL на `33113` (БД/юзер/пароль `service_engine`).
Dev-хости: `<slug>.localhost:8113` (апекс-місто сайту), `<city>.<slug>.localhost:8113`, адмінка `service-sites.localhost:8113`.
Пак підключається тими самими трьома копіюваннями, що й на проді.

## Розширення: додатковий бандл сайту з окремого репо (з 10.12.2026)

Сайту потрібен свій PHP (звіти, інтеграція, свій розділ адмінки), але рушію ця функція не потрібна. Тоді код живе в
окремому git-репо як Symfony-бандл, а пак підключає його на тезі чи коміті:

```yaml
# site.yaml паку
extensions:
    - name: reports                        # з латинської літери, далі a-z, 0-9, '-': тека extensions/<name>, config/extensions/<name>.yaml
      repo: acme/reports                   # GitHub owner/name (через ssh, як repo паку) або шлях: /…, ./…, ../… (від теки паку)
      ref: v1.2.0                          # тег версії або повний sha (40 hex); гілки заборонені — реліз має відтворюватись
      bundle: Acme\Reports\ReportsBundle   # клас бандла у своєму просторі імен (не App\)
```

Конфіг бандла — необов'язковий `config/extensions/<name>.yaml` паку, звичайний конфіг Symfony під alias бандла.
Файл без запису в `extensions` — помилка `bin/site validate`.

```yaml
# config/extensions/reports.yaml паку
reports:
    title: 'Звіти'
```

**Що робить `bin/site deploy`:**
1. validate паку: формат записів, імена без повторів, ref — тег версії чи sha, конфіг без запису. Рушій коміту, що деплоїться,
   має підтримувати розширення (`src/Extension/SiteExtensions.php`); старіший рушій + пак з `extensions` — відмова до відправки.
2. `git fetch --depth 1` тегу чи sha. У реліз `extensions/<name>/` іде лише `composer.json`, `src/`, `templates/`,
   `migrations/`, `translations/`, `config/`, `LICENSE*`; тести, README і `.git` — ні.
3. Звірка з рушієм, поки на сервер нічого не пішло. Кожен пакет із `require` розширення (крім `php`, `ext-*`, `lib-*`) має
   бути в `composer.lock` рушія з версією, що задовольняє обмеження (`^`, `~`, `*`, `>=`, `||`, діапазон `a - b`); віртуальний
   пакет (`provide`/`replace`, напр. `psr/log-implementation`) — з обмеженням постачальника, що перетинається з потрібним. Клас
   бандла має знаходитись за `autoload.psr-4` розширення: файл оголошує саме цей простір імен і клас. Інакше деплой зупиняється й називає пакет чи клас. Своїх
   залежностей розширення не ставить: потрібен новий пакет — PR у рушій.
4. `config/site/extensions.php` релізу (ім'я → бандл, шлях, ref, sha, PSR-4) і конфіг → `config/site/extensions/<name>.yaml`.
   ref і sha входять у хеш паку (новий тег розширення = новий тег релізу, і `bin/site sync` його бачить) та в `SITE_RELEASE`
   рядком `extension.<name>=<ref> <sha12>`.

**Що робить ядро** (`src/Kernel.php`, `App\Extension\SiteExtensions`). Реєструє PSR-4 розширення (composer рушія про
нього не знає) і додає бандл після бандлів рушія. Далі імпортує `config/site/extensions/<name>.yaml` та маршрути з
`config/routes.yaml` (чи `.php`) розширення. Без `config/site/extensions.php` ядро таке саме, як до цієї функції. Клас
бандла не знайдено — ядро не піднімається з повідомленням, де є ім'я розширення й клас: smoke кандидата падає, `current`
не перемикається.

**Як писати розширення:**
- бандл (`AbstractBundle`) у своєму просторі імен; шаблони з `templates/` доступні як `@<ім'я бандла без Bundle>/…`
  (`@Reports/index.html.twig`);
- маршрути — `config/routes.yaml` у корені репо (напр. `resource: ../src/Controller/`, `type: attribute`); розділ адмінки
  — шлях `/admin/…`, тоді його закриває firewall рушія;
- міграції: бандл сам додає свою теку в `prependExtension` → `doctrine_migrations.migrations_paths`
  (`'Acme\Reports\Migrations' => $this->getPath().'/migrations'`), і migrate деплою їх виконує. Міграція з DDL на MySQL —
  з `isTransactional(): false`, бо MySQL комітить DDL сам і migrate падає з «There is no active transaction». Таблиці — зі
  своїм префіксом (`acme_…`);
- приклад з усім цим — фікстура `tests/Fixtures/extension-reports`: сервіс із конфігом, контролер, шаблон, функція Twig, міграція.

**Живі шаблони розширень не бачать.** Шаблон, який пише студія чи адмінка (`theme:write`), не може викликати функцій
Twig розширення чи підключати `@<бандл>/…`: білий список `LiveThemePolicy` не розширюється. Своє розширення показує на своїх
маршрутах.

**Відкат.** Реліз без розширення після релізу з ним працює. Таблиці розширення й записи його міграцій у
`doctrine_migration_versions` лишаються, migrate попереднього релізу на них не падає, маршрути розширення дають 404.
Прибрати дані можна лише вручну й свідомо.

## Форми заявок: захист від ботів (`app.lead_spam`, з 08.11.2026; у main — з 10.12.2026, типово вимкнено)

**Типово вимкнено** (`app.lead_spam: false`): форми й заявки — як до захисту. Пастка `website` мовчки повертає на форму без
запису, номер коротший за 9 цифр — «Перевірте номер телефону», дубль номера в місті — 600 с, 5 заявок з IP за годину;
мітки `_ft`, Turnstile, спам-записів і фільтра «Спам» в адмінці нема. Увімкнути — `app.lead_spam: true` (правила з
дефолтами) або мапою змінених ключів (`{phone_country_codes: ['380', '0']}` — теж увімкнено); `{enabled: false, …}` — ключі
лишаються, захисту нема.

**Дія для паків зі stage/lead-calc: дописати `app.lead_spam: true` (або мапу правил), інакше захист вимкнеться** — на stage
захист діяв без параметра.

На приймачі `/__lead` (`app.site_receiver`) з увімкненим захистом діють лише правила вмісту — див. «Приймач форм і візитів».

`/lead` і `/calculator/lead` з увімкненим захистом перевіряють CSRF, ліміт з IP (`LeadRateLimit`) і правила `LeadSpamGuard`.
Правила (дефолти — `LeadSpamGuard::DEFAULTS`; пак перекриває лише потрібні ключі):

| ключ | типово | правило; як вимкнути |
|---|---|---|
| `min_seconds` | `3` | мітка часу показу форми `_ft` (підписана, Twig `lead_form_ts()`): заповнено швидше — `too-fast`; людина бачить «спробуйте ще раз», повтор проходить. `0` — не перевіряти |
| `max_age_hours` | `24` | `_ft` старша — `time-old` (вкладка з учора, збережена сторінка): «спробуйте ще раз». `0` — не перевіряти. Підроблений підпис (`time-token`) — спам завжди |
| `phone_min_digits` | `9` | менше цифр у номері — `phone:short`, «Перевірте номер телефону». Символи поза цифрами й `+()-. ` — `junk:phone` |
| `phone_country_codes` | `[]` | дозволені префікси (цифри після `+` чи `00`): `['380', '0']` — міжнародний український або національний з 0; інший — `phone:country`. `[]` — не перевіряти |
| `max_urls` | `3` | посилань у повідомленні (http, www, домен поширеної зони) — спам (`url:message`) від цієї кількості; посилання в імені — `url:name` завжди; повідомлення без кирилиці з посиланням на uk/ru-сторінці — спам одразу (разом з `latin_only`). `0` — посилання не перевіряти |
| `latin_only` | `true` | повідомлення від 40 символів без жодної кирилиці на uk/ru-сторінці — `latin-only`. На сторінках інших мов (en-сайти, контентні бренди) не діє — за `locale` сторінки форми. `false` — вимкнути |
| `ip_per_hour` | `5` | заявок з однієї IP за годину (ковзне вікно, «Забагато заявок поспіль»); свої адреси — `LEAD_RATE_LIMIT_ALLOWLIST` у `.env.local`. Стільки ж спам-записів з IP за годину зберігається в БД, далі лише лог. `0` — без ліміту |
| `dedup_seconds` | `600` | той самий номер (останні 9 цифр) у місті за цей час — дубль: другої заявки нема, подяка `src=dup` без повторної конверсії |
| `turnstile` | `{site_key: '', secret_env: TURNSTILE_SECRET}` | Cloudflare Turnstile, див. нижче |

Завжди, коли захист увімкнено: honeypot `website` (`honeypot`), SQL-проби, теги й 8+ цифр поспіль в імені (`junk:name`), SQL і
теги-посилання в повідомленні (`junk:message`).

**Спам не губиться.** Заявка, яку відсіяв захист, зберігається зі `spam_reason` (причина з таблиці вище; поля як прийшли,
без файлів і без розрахунку калькулятора), але **не йде** в пошту, CRM (`app:crm:sync` її теж не бере) і сповіщення. Бот
отримує звичайний редирект на подяку `/thank-you/?src=ok` — та сама сторінка, але без `app.lead_events`, конверсії Ads і
Pixel (щоб не підбирав обхід). Людина з автозаповненням чи застарілою вкладкою (`too-fast`, `time-old`) або з коротким
номером (`phone:short`) бачить помилку на формі й повторює — повтор проходить, спам-запис дублем не вважається.
Адмінка → Заявки: бейдж «спам» з причиною, фільтр «Спам» (так/ні), дія **«Не спам»** — знімає позначку й відправляє
заявку листом і в CRM тим самим шляхом, що звичайну (що робити з хибним спамом — `docs/site-ops.md`). У лог іде
`lead.blocked` (reason, form, stored, ip, ua).

**Cloudflare Turnstile — опційно, типово вимкнено.** Пак задає `app.lead_spam.turnstile.site_key` (публічний ключ сайту),
а в `.env.local` сайту лежить секрет у змінній `secret_env` (типово `TURNSTILE_SECRET`). Коли є обоє — у чотирьох формах
рушія (заявка, калькулятор обох режимів, міні-калькулятор) з'являється віджет (`partials/_turnstile.html.twig`, без
коментарів у HTML), `base.html.twig` підключає `api.js` з `defer` один раз, а сервер перевіряє відповідь на `siteverify`
(таймаут 3 с; Cloudflare недоступний чи `internal-error` — заявку пропускаємо з warning у лог, бо захист не має губити
клієнтів). Без відповіді віджета — `turnstile:missing`, провалена — `turnstile:failed` (спам-запис, подяка без конверсії).
Без ключів нічого не рендериться й не перевіряється. У Twig — `lead_turnstile()` → `{enabled, site_key}`.

Пак, що перекриває шаблон форми, додає поруч із `_token`:

```twig
<input type="text" name="website" value="" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px" aria-hidden="true">
<input type="hidden" name="_ft" value="{{ lead_form_ts() }}">
{{ include('services/partials/_turnstile.html.twig') }}
```

Без `_ft` форма працює, але без перевірки часу; без include — без Turnstile (решта правил діє на сервері незалежно від
шаблону). Міграція `Version20261211150100` (адитивна; на stage/lead-calc була `Version20261108100000`, колонку вдруге не додає): `service_lead.spam_reason`.

## Редиректи зі старого сайту

Пак тримає правила у зручному для зняття з `.htaccess` вигляді — `seo/legacy-redirects.yaml`:

```yaml
legacy_redirects:
    '/services/heating/montazh-hazovoho-kotla': '/services/heating/gas-boiler-installation/'
    '/ru/services/artemivka': '/ru/districts/artemivka/'
```

`bin/console app:site:redirects <тека паку>` перевіряє правила (ціль зі слеша, не дорівнює джерелу, без ланцюжків 301→301
і дублів з/без слеша) і перезаписує блок `app.legacy_redirects` у `config/parameters.yaml` паку між маркерами
`# >>> app.legacy_redirects` … `# <<< app.legacy_redirects` (решта файлу не чіпається). `--check` — лише звірити,
чи блок актуальний (для CI паку). Правило спрацьовує на будь-якому місті бренду й лишається на поточному хості.

### Редиректи в адмінці й журнал 404 (з 23.10.2026, модель shop-engine E3)

Крім мапи паку, правила живуть у БД і правляться без розробника: адмінка → **SEO → Редиректи** і **Журнал 404**
(`ROLE_MODERATOR`), REST `/api/admin/v1/{site}/redirects` і MCP (`docs/admin-api.md`). Таблиці `service_redirect` і
`service_not_found` (міграція `Version20261023100000`, адитивна). Без правил у БД поведінка сайту та сама, що до цього.

**Порядок спрацювання на запит хоста міста:**

1. **Пак, до роутингу** (`LegacyUrlSubscriber`, як і раніше): 410 за `app.gone_prefixes` → `/index.php` → мапа
   `app.legacy_redirects` → слеш, зайвий query, `prefix_redirects`, район в іншому місті без слеша.
2. Маршрут і контролер. Жива сторінка — 200; правила з БД живих сторінок **не перекривають**.
3. **404 → правило з БД** (`NotFoundRedirectSubscriber`): спершу правило для цього міста, потім правило сайту (місто
   порожнє). 301/302 — на нову адресу (query їде далі за правилами паку: трекінг лишається, `?Itemid=` зрізається;
   `Cache-Control: no-store`, бо правила змінні), 410 — сторінка `services/error410.html.twig` (пак перекриває як
   404), 404 — звичайна 404 без запису в журнал. Правило, заведене без слеша, спрацьовує і на адресу зі слешем.
4. Правила нема, але нормалізована адреса (нижній регістр, без подвійних слешів) жива → 301 на неї, без журналу.
5. Район є в іншому місті сайту → 301 туди (`cross_city`, як і раніше).
6. Інакше — адреса в **журнал 404** (хост міста + шлях, звернення, останній referer без параметрів; без IP, UA і query;
   сканування ботів, `/admin`, `/api`, статика не пишуться). Ліміт на сайт — `app.seo_not_found_limit` /
   `app.seo_not_found_days`: прибирається саме й командою `app:seo:not-found:prune` (cron, `docs/site-ops.md`).

**Що лишається в паку, що йде в БД.** У паку — структурні правила про схему URL: слеш, query, `/index.php`,
`prefix_redirects` (`/uk/` → `/`), 410-префікси цілих розділів, масові переїзди з Joomla (сотні рядків
`seo/legacy-redirects.yaml`, перевіряються в CI паку). У БД — усе, що править спеціаліст після запуску: окремі адреси з
журналу 404 і GSC, 410 на видалені сторінки, тимчасові 302, правила лише для одного міста. Мапа паку має перевагу: доки
адреса є в `app.legacy_redirects`, правило з БД для неї стоїть у резерві. Адреса, яку впізнає лише пак (мапа,
`prefix_redirects`, невідомий `/<x>/` root-схеми), для перевірки «жива» живою не вважається — тому правило в БД для неї
заводиться (і з паку переноситься), а спрацює, щойно її приберуть із паку.

**Авто-301.** Зміна слага (uk або ru) послуги, категорії (схеми nested/root — разом з її послугами), поста → правило
«авто» зі старої адреси на нову для всіх міст сайту; району — лише для хоста його міста. Повернули слаг — правило
знімається, зворотне записується. Видалення чи вимкнення сторінки правил не створює: 410 — вручну. Приховали послугу
в місті (`hiddenCities`) — як і раніше, 301 у місто, де вона є.

**Перенесення з паку.** Адмінка → Редиректи → «Перенести з паку» (або `bin/console app:seo:redirects:from-pack <slug>`
на сервері сайту): `app.legacy_redirects` з цільовим шляхом → правила 301 «з паку», корені `app.gone_prefixes` → 410.
Ідемпотентно; ручні й авто-правила з тією ж адресою не чіпаються; правила старого формату `{city, item, route}` лишаються
в паку. Після перенесення блок `app.legacy_redirects` у паку можна очистити (тоді правлять лише в адмінці) або лишити
як запасний (рішення власника сайту); 410-префікси паку діють на всі вкладені адреси й лишаються в паку.

**CSV.** Експорт та імпорт `source;code;target[;city]` (`;`, UTF-8, до 5000 рядків з адмінки; більше —
`app:seo:redirects:import <slug> <файл>`). `city` — slug міста для правила на один хост, порожньо — усі міста.
Наявні правила з тією ж адресою замінюються; ланцюги зливаються (ціль одразу кінцева), цикли й живі адреси — у звіті.
Правило на всі міста перевіряється на цикл і через правила кожного міста (місто `B→A` + сайт `A→B` — відмова), бо на
хості міста воно діє поверх них; кінцеву ціль правила сайту правила міст не змінюють (на такому хості можливі два стрибки).

## Імпорт сайту з Joomla/Seblod (`app:joomla:import`)

Generic-імпортер для сайтів на Joomla + Seblod. Джерело — дамп таблиць Joomla (`aim_*`), залитий у
сусідню схему того самого MySQL (`joomla_src`); усе сайтове — у YAML-мапінгу паку `seo/joomla-mapping.yaml`
(`App\ServiceSite\Import\JoomlaMapping`): id міст (`domains` → ServiceCity, `site_id` з `cck_core_sites`), категорії
Joomla → URL-слаги й тексти, шляхи до FAQ-JSON, правила цін, нормалізація посилань, шаблон H1 головної.

```
bin/console app:joomla:import --mapping=<пак>/seo/joomla-mapping.yaml [--source-schema=joomla_src] \
    [--media-root=<корінь Joomla з images/>] [--with-leads] [--only=domains,catalog,area,iblog,ipage,prices,reviews] [--dry-run]
```

Переносить: бренд і міста (NAP, відмінки, мета головної, тексти, міський FAQ з маркерного формату Seblod, команду), категорії,
послуги (усі поля uk/ru: lead/desc/desc_2/desc_3/tabtitle/utp/мета + FAQ з JSON або маркерів; ru-мета з колонок-запасників
`joomla_import.ru_fallback_columns: [en]`, коли `_ru` порожнє), райони з групами (`apl_district`)
і FAQ, пости, «Про нас» (ipage), прайс (`apl_prices`: сума/безкоштовно/за домовленістю, «від»/«до»), відгуки, заявки
(`--with-leads`). Ідемпотентно по `legacyId` (команда — по місту й позиції). Чернетки Joomla імпортуються вимкненими.
Картинки з `--media-root` копіюються в `public/media/<тип>/` (ім'я `<тип>-<legacy id>-<файл>`). Наприкінці — таблиця
кількостей і список «не лягло» (сирітські ціни, сторінки без місця в рушії, дублі головних сторінок районів).

**Кілька Seblod-типів і сайти без `domains`** (з 13.10.2026, перший сайт з кількома типами; зразок — `seo/joomla-mapping.yaml`
його пака). Без нових розділів мапінг працює як раніше (перевірено на першому сайті з Joomla/Seblod: імпорт старим і новим
кодом дає однакову БД).
- `items:` — список типів, що стають послугами: `{type, slug: item_content|content_alias, category: catid|<id>, fields, specs}`.
  `fields` — поле рушія → основа колонки (`<type>_<основа>_<мова>`) або `{uk: колонка, ru: колонка}`; поля: title, lead, desc,
  desc2, desc3, tab_title, meta_title, meta_desc, faq, img, utp, name (коротка назва для карток). `extra` — значення
  додаткових полів (`app.custom_fields` нижче): `{ключ: {value: колонка|{uk, ru}, prefix: {column, map}}}`; ключі, яких
  у мапінгу нема (заповнені в адмінці), повторний імпорт не чіпає.
- `category_source: {type, fields}` — тексти категорії (title, lead, desc, мета, FAQ, картинка) із Seblod-типу на категорії
  Joomla; `pages.categories: {<id категорії>: <id ipage>}` — те саме з ipage; значення в `categories.<id>` мають пріоритет;
  `category_defaults.landing` / `categories.<id>.landing` — прапорець «посадкова».
- `cities[]` без `legacy_id` — місто лише з мапінгу (`name_nom_uk` … `name_loc_ru`, `phone`, `email`, `hours`, `address_*`,
  `viber`, `telegram`, `whatsapp`); `pages.home` — SEO, текст і FAQ головної з ipage; `pages.privacy` — політика.
- `posts: {type: inews, fields: {meta_title: meta_title}}` — тип постів; `reviews: {table, city: legacy|location}`
  (`location` — колонка city = текст «звідки автор» → `ServiceReview.location`, без колонки stars — 5);
  `team: {table: apl_team}` + тип `team` у `types` — команда з таблиці на апекс.
- FAQ-маркери Seblod: `template_faq_*` і `tmpl_faq_*`.
- `app.clean_urls.prefix_redirects: { '/uk/': '/' }` — префіксні 301 (мовний префікс Joomla для мови за замовчуванням).
Тека `local/` у паку (дамп джерела) git-ignored і `bin/site validate` її не перевіряє.

## Англійський каталог і контентні блоки

Для англомовного розгортання задайте `app.locales: [en]`: адреси без `/en/`.
Після міграції `Version20261106100000` поля `*En` є в `ServiceItem`, `ServiceCategory`,
`ServiceDistrict`, `ServicePage`, `ServiceItemCity`, `ServiceCategoryCity`, `ServicePrice`,
`ServiceTeamMember`, `ServiceReview`, `ServiceWork`; раніше додані `ServiceSite`, `ServiceCity`, `ServicePost`
також підтримують англійську. Нові поля повторюють типи й довжини uk, усі nullable; FAQ — JSON `[{q, a}, …]`.

В адмінці заповніть поля з підписом «… en». Вони з'являються лише коли `en` є в `app.locales`.
Поля uk/ru залишаються видимими. На розгортанні без uk обов'язковість uk у формі знята;
`ServicePage` дозволяє порожні uk-слаг/заголовок за наявності відповідних en-полів.
Старі uk-колонки та індекси не змінюються: для кількох англомовних записів задавайте різні технічні `slugUk`,
оскільки порожній рядок uk теж підпадає під UNIQUE(site/city, slug_uk). Це не переклад і не текст сторінки.

REST admin API та MCP `get/update` використовують `*_en` (наприклад `title_en`, `meta_desc_en`, `faq_en`).
Слаги категорій, послуг, районів і сторінок доступні як `slug_en` (читання та PATCH/update);
формат, унікальність у межах сайту/міста і конфлікти кореневих адрес перевіряються перед записом.
Приклад PATCH для послуги: `{"slug_en":"local-movers","title_en":"Local movers","lead_en":"Plan your move"}`.
Для `item-texts/category-texts` англійські тексти можна заповнювати тим самим upsert API, що й uk/ru.
Пошук `q` у списках враховує англійські назви та слаги; GET повертає доступні поля.

**Порожній slugEn = адреса з slugUk.** Це працює для категорій, послуг, районів, сторінок,
кожного сегмента вкладеної сторінки, sitemap, перемикача мов і hreflang.
Заповнений `slugEn` використовується і для генерації, і для пошуку; старий uk-слаг не стає другою живою en-адресою.
Зміна слага через ORM створює auto-301 для увімкнених мов, як для uk/ru. Статті зберігають правило #10: для існування en-статті потрібні власні slugEn і titleEn.

**Порожній текст en = порожньо, не українською.** Це стосується H1, SEO, FAQ та міських перевизначень:
`override.en → base.en`, без `override.uk/base.uk`. Шаблон може згенерувати типовий текст англійською.
Пак має читати тексти через `loc(field, locale)`, `item_text()`, `ov()`, адреси — через `slug(locale)/path(locale)`.
Додаткові поля `extra` також мають значення `en` без uk-фолбеку; у паку можна задати `label.en/suffix.en`.
Для `[uk, ru]` правила текстового фолбеку та форми залишаються попередніми.

### Англійська третьою мовою: `[uk, ru, en]` (з 23.11.2026)

```yaml
parameters:
    app.locales: [uk, ru, en]   # uk без префікса, /ru/…, /en/…
```

Бренд може вимкнути мову в адмінці (ServiceSite.locales). На розгортанні, де en не перша мова, **запис існує англійською лише
з заповненим `title_en`** (у районів — `name_en`):

- без перекладу `/en/<слаг>/` дає 404, навіть коли адреса збігається з uk-слагом (порожній `slugEn` бере uk-слаг лише для
  перекладених записів);
- на uk/ru-сторінці такого запису нема `hreflang="en"` і пункту EN у перемикачі; у sitemap.xml нема en-адреси;
- у списках на `/en/` (головна, `/en/services/`, категорія, «інші послуги», дочірні сторінки, `footer_catalog()`, `footer_pages()`)
  неперекладених послуг, категорій і сторінок нема;
- юридичні сторінки: типовий текст рушія є лише uk/ru, тож `/en/privacy-policy/` і `/en/terms-of-service/` існують лише з
  англійським текстом бренду (адмінка → бренд, поля privacy/terms en; seed `privacy_en`, `terms_en`). Без нього посилання
  футера й банера згоди на en-сторінках ведуть на uk-версію (`sv_legal_path('privacy')`).

Шаблони паку: перемикач і hreflang будуйте з `altUrls` (там уже нема мов без перекладу), підпис — `sv_locale_code(l, 'label')`
(UA / RU / EN). Для власних меню й списків — `sv_has(entity)`: запис є мовою сторінки. Посилання на сторінки app.pages
не будуйте як `path('sv_page', {path: '<uk-слаг>'})` (на `/en/` uk-слаг не адреса): `sv_page_path('<uk-шлях>')` дає адресу
мовою сторінки або null, коли сторінки цією мовою нема — тоді посилання не виводьте. Назви й адреси міст англійською
(`name_nom_en`, `address_en`) заповнюйте для всіх міст: без `name_nom_en` назва на en — зі slug міста латиницею (kyiv → Kyiv),
без `address_en` адреси на en нема (українська не показується).

Seed: кожне поле `<key>_uk` приймає пару `<key>_en`, адреси — `slug_en` (категорії, послуги, райони, сторінки).
Розгортання `[uk, ru]` і `[en]` поводяться як раніше.

### Іспанська: `es` (з 02.12.2026)

`es` — друга мова з власними колонками без фолбеку на uk (`SiteLocales::OWN_CONTENT = [en, es]`): усе, що вище сказано про
en, діє і для es — поля `*Es`, `slug_es`, «запис існує іспанською лише з `title_es` (`name_es`)», 404 без перекладу,
hreflang і sitemap лише перекладених записів, юридичні сторінки лише з текстом бренду `privacy_es`/`terms_es`.
Мови в будь-якому порядку, перша — без префікса:

```yaml
parameters:
    app.locales: [en, es, ru]          # en без префікса, /es/…, /ru/…
    app.locale_codes:                  # мапа цілком: hreflang / og:locale / inLanguage / підпис
        en: { hreflang: en, og: en_US, schema: en-US, label: EN }
        es: { hreflang: es, og: es_US, schema: es-US, label: ES }
        ru: { hreflang: ru, og: ru_RU, schema: ru, label: RU }
```

ru на такому розгортанні — як і раніше, з фолбеком на uk-колонки (на англомовному сайті вони технічні: заповнюйте `*_ru`
для всіх записів). UI-рядки рушія — `translations/servicesite.es.yaml` (пак перекриває своїми). Повідомлення про помилки форм
рушія (`/lead`, анкети, файли) для es — поки англійською.

## Типи додаткових полів (`app.custom_fields`)

Поле — це `key` (`[a-z0-9_]`, до 40) плюс `type`. Без `type` поле текстове, як було. Значення лежать у JSON-колонці `extra` запису;
міграцій новий тип не потребує.

| `type` | Що це | Значення в `extra[key]` | У Twig (`custom_field(entity, key, locale)`) |
|---|---|---|---|
| `string` | однорядковий текст, одне значення на всі мови | `{data: "…"}` | рядок |
| `text`, `textarea`, `html` | текст; `localized: true` — окремі uk/ru, en/es — з `app.locales`; `html` у формі — код як є (`HtmlSourceType`) | `{uk, ru, en}` | рядок мовою сторінки (ru → uk, en/es без фолбеку) |
| `select` | вибір зі списку: `options: [{value, label: {uk, ru, en}}]` або `{a: Підпис, b: Підпис}` | `{data: "a"}` | код варіанта; підпис — у `custom_fields()` (`value`) |
| `url`, `number`, `checkbox` | одне значення на всі мови | `{data: "…"}` (checkbox — `"1"`) | рядок |
| `image`, `file` | завантаження в `public/media/service_extra/` (або шлях/URL, вписаний вручну) | `{data: "/media/service_extra/….jpg"}` | шлях |
| `gallery` | список зображень, порядок зберігається | `{data: ["/media/…", …]}` | список шляхів |
| `link` | `url`, `title` (за мовами), `target` (`_self`/`_blank`) | `{data: {url: {data}, title: {uk…}, target: {data}}}` | `{url, title, target}` |
| `group` | набір підполів `fields: [ {key, type, …} ]` | `{data: {підключ: вузол}}` | `{підключ: значення}` |
| `list` | повторюваний рядок із підполями `fields`, порядок зберігається | `{data: [ {підключ: вузол}, … ]}` | список `{підключ: значення}` |
| `records` | вибір записів сайту прямо в полі, з порядком; `of`: `item`, `post`, `category`, `page`, `work`, `member`, `review`, `district` | `{data: ["12", "7"]}` (ід) | `["member:12", "member:7"]` → `records(значення, locale)` |
| `blocks` | впорядкований список блоків різних типів, див. нижче | `{data: [ {type, disabled, langs, name, shared, fields}, … ]}` | список `{type, name, shared, data}` лише активних блоків цієї мови |

`fields` мають ті самі ключі опису, що й поле верхнього рівня, тож вкладеність довільна: `list` у `list`, `group` у `list` тощо
(підключ `data` зарезервований). Приклад — блок FAQ:

```yaml
app.custom_fields:
    page:
        - key: faq
          type: group
          label: {uk: Часті питання}
          fields:
              - {key: title, type: text, localized: true}
              - {key: image, type: image}
              - key: items
                type: list
                fields:
                    - {key: question, type: text, localized: true}
                    - {key: answer, type: html, localized: true}
```

Twig: `{% set faq = custom_field(page, 'faq', locale) %}` → `{title, image, items: [{question, answer}, …]}`; порожні підполя
в мапі відсутні. `custom_fields(entity, locale)` повертає для структур `value`/`raw` порожні, значення — у `data`.

Seed (`pages|items|categories|posts[].extra`): значення поля пишуться як звичайний YAML за описом поля — скаляр лягає в усі мови розгортання, мапа
`{uk, ru, en}` — як є, `list` — список мап, `group`/`link` — мапа; `image`/`file` — шлях чи URL як є (файл не копіюється).
Невідоме підполе — помилка seed. Повторний seed замінює значення поля цілком (`null` — прибирає).

```yaml
pages:
  - slug: about
    title_uk: Про нас
    extra:
      faq:
        title: Часті питання
        items:
          - {question: Як замовити?, answer: '<p>Через форму.</p>'}
```

### Мовні значення: `localized` для `select`, `url`, `image`, `file`, `gallery`, `list`, `link`

`localized: true` дає окреме значення для кожної мови (форма: uk, ru, en/es з `app.locales`; ru порожнє — береться uk, en/es без
фолбеку). Для `list` це ще й **своя кількість і порядок рядків на мову**. У `link` мовний завжди `title`, а `localized: true`
робить мовним і `url`. Значення, збережене до увімкнення `localized`, лишається одним на всі мови (у формі це uk). Зберігання:
`{data: {uk: <вузол>, ru: <вузол>}}`.

### `records` — записи прямо в блоці (приклад «Команда»)

```yaml
              - key: team
                label: {uk: Команда}
                fields:
                    - {key: people, type: records, of: member, label: {uk: Люди}}
```

```twig
{% set people = records(d.people|default([]), sv_locale()) %}
{% for m in people %}
    {% set url = entity_url(m, sv_locale()) %}
    …
{% endfor %}
```

Редактор обирає людей пошуком і міняє порядок стрілками. Значення лежить у даних блока, тому в глобальному блоці людей
обирають один раз на всі сторінки. `records()` віддає записи в заданому порядку, лише активні, цього сайту й доступні
мовою сторінки; на міському хості люди, кейси й відгуки — лише цього міста й без міста. Seed — слаги: `{type: team, data: {people: [anna, oleh]}}`; запис без слага шукається за `name_uk`
(відгук — за `author_uk`), тож такий запис має бути в seed або в базі.

### `show_if` — умовні підполя

У підполя `group`/`list`/типу блока: `show_if: {field: <ключ сусіднього підполя>, equals: <значення або список>}` (`in` — синонім).
Без `equals` — підполе показується, коли сусіднє заповнене. Форма ховає підполе (`public/assets/admin-blocks.js`); значення
не стираються, але на сайті приховане підполе в `custom_field()` не віддається.

### `blocks` — список блоків і глобальні блоки

```yaml
app.custom_fields:
    page:
        - key: layout
          type: blocks
          label: {uk: Блоки сторінки}
          shared: {page: shared-blocks}      # необов'язково: slug службової сторінки з глобальними блоками
          types:                              # тип блока = група підполів (ті самі ключі, що в group)
              - key: hero
                label: {uk: Герой}
                fields:
                    - {key: title, type: text, localized: true}
                    - {key: mode, type: select, options: {image: Картинка, text: Текст}}
                    - {key: image, type: image, localized: true, show_if: {field: mode, equals: image}}
                    - {key: items, type: list, localized: true, fields: [{key: q, type: text}]}
              - key: faq
                label: {uk: FAQ}
                fields: [{key: items, type: list, fields: [{key: question, type: text, localized: true}]}]
```

Рядок списку: тип (у формі видно підполя лише обраного типу), «Вимкнути блок», мови `langs` (порожньо = усі), `name`
(назва), `shared` (назва глобального блока). Порядок рядків перетягується/додається так само, як у `list`. У формі зверху —
тип і вміст, решта («Вимкнути блок», мови, назва, глобальність) згорнута в «Налаштування блока»; у блока-посилання
зверху вибір глобального блока й посилання «Редагувати глобальний блок».

Twig: `custom_field(page, 'layout', locale)` → `[{type: 'hero', name: 'Головний', shared: null, data: {title, mode, image, items}}, …]`.
Читати blocks слід через `custom_field()`/`custom_fields()`: сирий `entity.extraData('layout', locale)` не знає ні про вимкнені блоки, ні про `show_if`, ні про глобальні. `show_if` у формі стежить за скалярним сусіднім полем (для мовного — за першим заповненим). `langs` приймає лише uk, ru, en, es (мова поза цими чотирма бере uk). Вимкнені блоки, блоки іншої мови й блоки з неіснуючим типом не віддаються; приховані `show_if` підполя відсутні.

**Глобальні блоки.** Блок, який вставляється на багато сторінок, лежить у тому ж полі (`layout`) **службової сторінки**
`shared.page` (`ServicePage` цього ж бренду, `in_sitemap: false`, зазвичай `noindex`); рядок із `name` на ній — глобальний блок
(один тип може мати скільки завгодно, назви унікальні). У рядку будь-якої сторінки `shared: <назва>` підставляє тип і дані
глобального блока; `disabled` у глобального вимикає його скрізь, `langs` береться з рядка-посилання. Службову сторінку шукати
в шаблоні не треба: підстановка автоматична, один запит на бренд за запит сторінки. Вкладені посилання (глобальний блок
з `shared`) не розкриваються. Редагування: «Додати блок» і поле «Глобальний блок» у формі запису: випадаючий список названих блоків службової сторінки (коли вона є й має блоки з назвою), інакше вільне поле назви; «Редагувати
глобальний» — це пункт меню **«Глобальні блоки»** (службова сторінка, вкладка «Блоки»; пункт є, коли в паку задано `shared`
і сторінка існує). Біля назви кожного блока там перелічено, на яких записах він стоїть, з посиланнями на них.

У формі запису (вкладка «Блоки»):
- у списку «Глобальний блок» біля кожної назви видно, скільки записів сайту її використовують: `Назва (використано: 3)`; такий самий значок є в заголовку картки блока на самій службовій сторінці;
- прапорець **«Зробити глобальним»** (є лише в власного блока, потрібні тип і унікальна назва): при збереженні тип, назва й поля блока переходять у список службової сторінки, а в записі лишається посилання `shared` (мови й «вимкнено» запису зберігаються); на самій службовій сторінці прапорця нема;
- прапорець **«Зробити власну копію»** (є лише в блока-посилання): при збереженні дані глобального блока копіюються в рядок, `shared` зникає, далі зміни глобального блока його не зачіпають;
- результат кожної дії показується повідомленням після збереження; якщо дію виконати не можна (немає назви, назва зайнята, службової сторінки нема), блок лишається як був, а повідомлення пояснює чому;
- видалення картки глобального блока, який використовується, спершу питає підтвердження. Назву використаного блока міняти не слід: посилання на стару назву лишаються порожніми (блок не виводиться, помилки нема).

Seed (`pages|items|categories|posts[].extra`): `layout: [{type: hero, name: Головний, data: {title: Привіт, mode: image, image: {uk: /a.jpg, ru: /b.jpg}}, langs: [uk], enabled: false}, {shared: Головний}]`. `data` рядка — мапа підполів
типу (`fields` — синонім); `enabled: false` = вимкнено. Невідомий тип чи `shared` без опису `shared` у полі — помилка seed.

Файли з форми адмінки: лише безпечні розширення (зображення: jpg, jpeg, png, gif, webp, avif; файли ще pdf, doc(x), xls(x), ppt(x),
txt, csv, zip). Форма файлів не видаляє (помилка валідації не має їх губити). Сироти (замінений файл, видалений рядок галереї чи запис)
прибирає `app:extra-media:prune` (`--dry-run`; файли старші за добу без посилання з жодного запису), крон раз на добу.
