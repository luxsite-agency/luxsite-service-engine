# Персональні API-токени менеджерів і REST адмінки (15.10.2026)

Рішення власника 15.10.2026: менеджери проєктів отримують персональний токен, як у shop-engine (`docs/admin-api.md` там), і
самі підключають сайт до content-studio, правлять контент через Claude Code чи скрипт. Токен дає рівно те, що може сам
менеджер в адмінці, і не більше: дозволи токена ∩ роль власника (`ScopeVoter`). Заявки, користувачі, сайти/міста,
медіа, налаштування (адмінка → «Налаштування сайту», лише `ROLE_ADMIN`, `docs/site-ops.md`) — не через API.

## Для менеджера

1. Адмінка (`https://<ADMIN_HOST>/admin`) → меню **API → API-токени → Створити токен**: назва («content-studio»,
   «Claude Code на ноутбуці»), дозволи, строк (до 90 днів).
2. Значення `svc_…` показується **один раз** — скопіюйте в змінну оточення чи налаштування студії, не у файл проєкту.
3. **content-studio (lingualcloud.com):** у студії додати сайт з движком `service_sites`, адреса `https://<сайт>/api/studio`,
   токен — ваш `svc_…` (потрібен дозвіл `studio:write`). Перевірка: `curl -H "Authorization: Bearer $TOKEN"
   https://<сайт>/api/studio/ping` → `{"ok":true,…}`. Спільний `STUDIO_API_TOKEN` з `.env.local` працює, як і раніше.
4. **Claude Code (MCP):** один раз на ноутбуці
   ```bash
   export SVC_TOKEN='svc_…'
   claude mcp add --transport http service https://<ADMIN_HOST>/mcp --header "Authorization: Bearer ${SVC_TOKEN}"
   ```
   далі в Claude Code: «подивись послуги example», «онови лід послуги 12» — інструменти `me`, `list`, `get`, `update`,
   `upsert_city_texts` (ті самі дозволи, що в REST). Сервер без сесій і SSE: кожен запит самодостатній.
5. **Скрипт (REST):**
   ```bash
   export SVC_TOKEN='svc_…'
   curl -sS -H "Authorization: Bearer $SVC_TOKEN" https://<ADMIN_HOST>/api/admin/v1/me          # хто я, дозволи, сайти й міста
   curl -sS -H "Authorization: Bearer $SVC_TOKEN" https://<ADMIN_HOST>/api/admin/v1/example/items?q=унітаз
   curl -sS -X PATCH -H "Authorization: Bearer $SVC_TOKEN" -H 'Content-Type: application/json' \
        -d '{"lead_uk":"Новий лід","meta_title_uk":"…"}' https://<ADMIN_HOST>/api/admin/v1/example/items/12
   ```
6. Строк минув — створіть новий токен, старий відкликайте. Загубили — відкликайте одразу (рядок → «Відкликати»).
   У списку видно лише свої токени: префікс, дозволи, стан, останній запит і адреса (анонімізована).

## Для адміністратора

- Той самий список показує токени **всіх** користувачів з колонкою «Власник»; відкликати можна будь-який.
- Деактивація користувача (Користувачі → Активний = ні) відкликає всі його токени; чинний токен вимкненого користувача
  й так не проходить (`ActiveUserChecker`).
- Події — у логах каналу `app` (`api_token.created|revoked|auth_failed|new_ip`, `admin_api.update|create` з полями, без
  значень токенів і без текстів).

## Бренди користувача й токена (22.10.2026)

Розгортання з кількома брендами (мережа контентних сайтів): **Користувачі → «Сайти»** (`User.sites`;
порожньо — усі) — межа для REST, MCP і студії. Токен при створенні може звузити список (**«Бренди»** у формі, коли брендів
більше одного), але не розширити: бренд поза брендами користувача — відмова; токен без списку отримує бренди користувача на
момент створення. Перевірка — `AdminApiToken::allowsSite()` (бренди токена **і** поточні бренди власника): REST/MCP —
403 на чужий бренд, `/me` показує лише свої.

**Адмінка (07.12.2026).** Не адміну (модератору) з непорожнім «Сайти» розділи адмінки показують лише ці сайти: списки,
картки, випадні списки й пошук за id (Doctrine-фільтр `site_scope`, `App\Security\AdminSiteScope`; запис належить сайту
через `site`, `city`, `item` чи `page`). Чужий запис за прямим посиланням — 404. На дашборді — «Ваші сайти». Розділ
«Мережа» («Сайти-бренди», «Міста сервісів») модератору відкритий, але створення й видалення сайтів і міст, а також
slug, домен, хост, апекс, активність, режим, мови, розділ статей, noindex і лічильник аналітики — лише адміну (у формі
модератора лише для читання). «Налаштування» й «Користувачі» — лише адміну. Порожнє «Сайти» — усі сайти, як раніше;
адміна поле в адмінці не обмежує.

**Студія через адмін-хост:** `https://<ADMIN_HOST>/api/studio/<slug>/ping|articles/{id}|pages` — бренд зі шляху; лише
персональні токени зі `studio:write` і доступом до бренду (спільний `STUDIO_API_TOKEN` тут — 401). На доменах бренду
`/api/studio` працює, як раніше, якщо пак не вимкнув його (`app.brands.<slug>.studio_on_public_host: false` → 404).
Зовнішні посилання статті — `nofollow`, крім доменів `app.brands.<slug>.outbound.follow` (і їхніх піддоменів), «Джерела» —
за тією самою політикою; посилання на хости бренду — без змін (і через адмін-хост). Картинки — лише публічний `https`
(`NoPrivateNetworkHttpClient`, до 3 редиректів, до 10 МБ, `app.studio.image_hosts` — allowlist, порожньо = будь-який
публічний); картинки тексту статті з чужих хостів копіюються в `/media/service_post/studio-<sha>.<ext>`.

**Рубрики з панелі (24.10.2026, лише контентні бренди; сервісні сайти `category_slug` ігнорують, як раніше):** `category_slug`
статті шукається серед рубрик бренду (будь-якої активності) — спершу слагом мови статті, далі слагом будь-якої мови (переклад
тієї самої рубрики: порожні поля цієї мови дописуються з `category_name`); якої нема — створюється активна рубрика в кінці
меню з назвою `category_name` (назву наявної панель не переписує). Без
`category_name` для нової — 422 `fields.category_name`; слаг фіксованого розділу при `category_url: root` — 422
`fields.category_slug`. Без `category_slug` рубрика поста не змінюється. `/pages` контентного бренду віддає його активні
рубрики (`type: category`, адреса з урахуванням `category_url`); відповідь PUT має поле `category`.

**Додаткові рубрики статті (09.12.2026, лише контентні бренди):** `extra_category_slugs: ["sport", "culture"]` — наявні рубрики
бренду (слаг будь-якої мови, до 10); невідомий слаг — 422 `fields.extra_category_slugs`. Основна (`category_slug`) лишається
в адресі, крихтах і JSON-LD; додаткові лише додають статтю до списку, лічильників і sitemap своєї рубрики. Основна в наборі
не зберігається. Є поле — набір замінюється повністю (`[]` — без додаткових); нема поля — не чіпаємо. Відповідь PUT має
`extra_categories` (слаги мовою запиту). В адмінці — поле «Додаткові рубрики» статті.

**Теги з панелі (24.10.2026, лише контентні бренди; сервісні сайти `tags` ігнорують):** `tags: [{"name": "Олег Григоров",
"slug": "oleh-hryhorov"}, …]` — до 3 (новинні бренди: люди, чию пряму мову наведено). Тег шукається серед тегів бренду
(`ServicePostTag`, будь-якої активності) так само, як рубрика: слагом мови статті, далі слагом будь-якої мови; нема —
створюється активний з назвою `name` (назву наявного панель не переписує, повтор слагу в списку — один тег). Набір тегів
статті належить **мові, якою його задано** (`service_post.studio_tags_lang`, перший PUT із полем `tags`): PUT цією мовою
**замінює набір повністю** (`[]` — без тегів, самі теги лишаються в бренді). PUT іншою мовою — переклад: лише дописує порожні
назву й слаг своєю мовою тегам, що вже є в статті (за слагом будь-якої мови), нічого не знімає й не створює — студія пише
оригінал мовою свого сайту, не переносить `tags` у переклад (шле `[]`), а слаг перекладу — транслітерація імені. Виняток: тегів
у статті нема, а переклад їх приніс — набір задає він. Тег, створений ru-статтею (uk-поля = ru), отримує uk-назву з першого uk PUT. Поля нема або
`null` — теги не змінюються. Рубрика й теги незалежні. 422 `fields.tags`: не список, слаг не `^[a-z0-9-]+$` або довший за 160, новий тег без
`name`, більше 3 тегів. Відповідь PUT має поле `tags` (слаги мовою статті). Сторінка тегу — `/<розділ>/tag/<slug>/`
(+ `/page/N/`), однакова й при `category_url: root`; індексується й є в sitemap з першої статті мовою сторінки (рішення власника 25.10.2026), без статей — `noindex, follow`.
hreflang сторінки тегу — лише мови, де тег індексується й є ця сторінка списку. У статті — рядок тегів-посилань під текстом
(`post.tagsIn(locale)`) і `keywords` у JSON-LD. Адмінка → «Теги статей» (унікальний слаг у бренді, назва з брендом у підказці;
у статті — до 3 тегів свого бренду). Адресу злитого чи перейменованого тегу можна перенаправити 301 (`SiteLiveUrls`).

## Дозволи (скоупи)

| Скоуп | Що дає | Потрібна роль |
|---|---|---|
| `content:read` | `GET` списків і записів: послуги, категорії, райони, пости, прайс, тексти по містах, редиректи, журнал 404 | ROLE_MODERATOR |
| `content:write` | `PATCH` текстів, SEO, FAQ, активності; `POST` текстів послуги/категорії для міста; `POST`/`DELETE` правил редиректів | ROLE_MODERATOR |
| `prices:write` | `PATCH` прайсу (разом із `content:write`) | ROLE_MODERATOR |
| `studio:write` | приймач content-studio `/api/studio` на хостах сайту (статті в блог) | ROLE_MODERATOR |
| `theme:write` | живий дизайн: шаблони `services/**`, `partials/**` і `theme.css` сайту (`/theme`, MCP `theme_*`) | ROLE_MODERATOR |

У коді: `#[IsGranted('scope:content:write')]` на дії → `ScopeVoter` (скоуп у токені **і** роль власника через `role_hierarchy`).

## MCP `/mcp` (лише на `ADMIN_HOST`, той самий firewall)

JSON-RPC 2.0 поверх POST (Streamable HTTP без потоку подій: GET → 405). Методи `initialize`, `ping`, `tools/list`,
`tools/call`; інструменти — обгортка `ContentService` (спільне ядро з REST): `me`, `list(site, kind, q|city|category|item)`,
`get(site, kind, id)`, `update(site, kind, id, fields)`, `upsert_city_texts(site, kind, item_id|category_id, city_id, fields)`,
фото — `image_put(site, kind, id, url|data+filename, alt, alt_ru)` і `image_delete(site, kind, id)` (розділ «Зображення»).
SEO (23.10.2026): `redirects_list(site, city|code|kind|q)`, `redirect_create(site, source, code?, target?, city?)`,
`redirect_delete(site, id)`, `not_found_list(site, city|q|limit)` — обгортка `RedirectService`, ті самі перевірки й
дозволи, що в REST (`content:read` / `content:write`).
Помилки операції — `isError` з текстом (403 без дозволу, 404, 422 з переліком дозволених полів); «нічого не змінено» — не помилка.

## Дизайн під токеном (`theme:write`, 15.10.2026)

Власник: «варто додати можливість правити шаблон сайту з-під токена; ризики є, але мінімальні». Живі файли — у
`<root>/shared/theme` сайту (переживають релізи): `templates/**` Twig бере **першими** (перед `templates/` паку і рушія),
`public/theme.css` підключається після стилів рушія й паку як `/theme-live/theme.css?v=`. Запобіжники: лише `services/**`,
`partials/**` (*.twig) і `theme.css`; шаблон до запису проходить страж (синтаксис і allowlist, нижче) — інакше 422 з
переліком рядків; після запису рендеряться головна, каталог, райони, FAQ, блог, перша послуга й район через HTTP — 5xx чи
обірваний HTML → файл повертається, відповідь 422; кожна попередня версія — в `history/` (до 20), `revert` (з тим самим
стражем: стара версія із забороненим — 422); компільований кеш скидається одразу. У git паку ці правки не
потрапляють — розробник переносить у `templates/` паку (`theme_get` віддає поточний текст). Відповідальність за
зовнішній вигляд — на менеджері; після правок на проді — `/analytics-healthcheck`.

| Метод і шлях | Що |
|---|---|
| `GET /{site}/theme` | перелік шаблонів рушія з позначкою `engine|pack|live`, `theme.css`, кількість версій |
| `GET /{site}/theme/{path}` | поточний текст (звідки — `source`) і версії в історії |
| `PUT /{site}/theme/{path}` | тіло — текст файлу (`text/plain`) або JSON `{"content": …}` |
| `DELETE /{site}/theme/{path}` | прибрати живе перекриття |
| `POST /{site}/theme/{path}/revert` | `{"version": "YYYYMMDD-HHMMSS"}` |

MCP: `theme_list`, `theme_get`, `theme_put`, `theme_delete`, `theme_revert`. Порада Claude Code: extends `@engine/…`
з перевизначенням блоків, а не повна копія — виправлення рушія доходитимуть у неперекриті блоки.

### Що можна в живому шаблоні (allowlist, з 22.10.2026)

Порт виправлень shop-engine PR #108 (рев'ю M1–M3). До того страж перевіряв лише синтаксис, і живий шаблон міг вивести
`{{ app.request.server.get('DATABASE_URL') }}` — `$_SERVER` з усім оточенням (`APP_SECRET`, ключі) — на публічній сторінці,
або викликати `{{ render(controller('App\\…::метод')) }}`: sub-request не проходить firewall (той працює лише для main
request), тож будь-який контролер ішов би без входу. Тепер `ThemeTemplateGuard` іде по AST і дозволяє лише те, що є в
`src/AdminApi/LiveThemePolicy.php`; невідоме ім'я = відмова:

- теги, фільтри, функції, тести — зі списків; `render`, `render_*`, `controller`, `include_only`, `attribute`, `source`,
  `dump`, `|invoke`, тест `constant` — нема; `constant()` — лише `JSON_*`; `filter`/`map`/`reduce`/`sort`/`find` і оператори
  `has some`/`has every` — лише зі стрілочною функцією (не рядок `'system'`);
- `app` — лише точні ланцюжки: `app.request.locale|pathInfo|uri|requestUri|host|schemeAndHttpHost`,
  `app.request.query.get|has|all`, `app.user` (далі — властивості зі списку, напр. `email`, `displayName`), `app.flashes`,
  `app.current_route`, `app.locale`; саме `app.request` — лише як умова (`{% if app.request %}`, `is null`, `not`, `and/or`).
  `app` чи `app.request` у `set`, аргументі, `with`, `app.session`, `app.token`, `app.request.server|headers|cookies|attributes`
  — відмова; `_context`, `_parent` і `_self` (крім `{% import _self %}`) — відмова; `loop` — лише `loop.index|index0|revindex|
  revindex0|first|last|length` (`loop.parent` — весь контекст); присвоєння у виразі (`x = …`, деструктуризація `{key: v} = obj`,
  `[a, b] = …`) — відмова: вона читає властивість об'єкта за ключем повз список (`{request: r} = loop['parent']['app']`);
- властивості й методи `x.name` — лише імена зі списку (немає `parent`, `token`, `request`, `session`, `password`, `roles`,
  `settings`, сетерів); ключ масиву — `x['token']` (на об'єкті Twig так методу не викличе);
- `extends`/`include`/`embed`/`import`/`use`/`block(name, template)` — лише літерал `services/**`, `partials/**` або те саме
  з `@engine/` — не адмінка, не листи, не шаблони бандлів, не вираз.

Шаблони рушія (`templates/services/**`, `templates/partials/**`) проходять страж як є — це перевіряє тест
`ThemeTemplateGuardTest::testEveryOverridableEngineTemplatePasses`: нова функція чи властивість у шаблоні рушія = свідомо
додати ім'я в `LiveThemePolicy` у тому ж PR. Шаблони паків стражем не перевіряються (вони йдуть через git і рев'ю); дизайнер,
який бере шаблон паку за основу, може отримати 422 з точним рядком (найчастіше `app.request.attributes.get('_route')` →
`app.current_route`, `x.key` масиву → `x['key']`).

**Замок (M3).** `put`/`delete`/`revert` — під одним замком на живу тему сайту (`symfony/lock`, `FlockStore` у `var/theme` =
`shared/theme`, ключ `theme-live`): без нього два PUT паралельно знімали той самий `previous`, і провал першого відкочував
успішний другий. Другий запис чекає до `app.theme_lock_wait` с (30), далі **409** + `Retry-After: 5`, файл не змінено.
Загальний `framework.lock` вимкнено (`lock: false`) — rate limiter-и працюють як раніше.

**Прийняті ризики (як у shop-engine, ADR п. 9).** Менеджер з `theme:write` (або той, хто вкрав токен) керує HTML/JS/CSS
сайту: фішинг-форма чи скрипт, що читає введене, страж не ловить — пом'якшення: `ROLE_MODERATOR`, строк токена, журнал,
історія. Методи об'єктів контексту з allowlist-у (геттери сутностей) доступні шаблону. Між записом і відкатом після провалу
рендера (кілька секунд) відвідувач може побачити зламану сторінку. `theme.css` не перевіряється (може `@import` чужий URL).

## REST `/api/admin/v1` (лише на `ADMIN_HOST`, firewall `admin_api`, stateless)

| Метод і шлях | Що |
|---|---|
| `GET /me` | користувач, токен (без значення), дозволи, активні сайти з містами і `studio_api_url` |
| `GET /{site}/{kind}` | список; `kind` = `items`, `categories`, `districts`, `posts`, `prices`, `item-texts`, `category-texts`, `works` (роботи), `team` (команда), `reviews` (відгуки). Фільтри: `?q=` (назва/слаг), `?category=<id>` (items), `?city=<slug>` (districts, prices, тексти, works, team, reviews), `?item=<id>` (prices, works) |
| `GET /{site}/{kind}/{id}` | запис з усіма дозволеними полями; у items, categories, posts, works, team, reviews — ще блок `image` (див. «Зображення») |
| `PATCH /{site}/{kind}/{id}` | JSON `{поле: значення}` лише з дозволених полів (перелік у 422 на невідоме поле); FAQ — `[{"q":"…","a":"…"}]`; відповідь — запис після змін + `changed` |
| `POST /{site}/item-texts` | `{item_id, city_id, …поля}` — створити/оновити тексти послуги для міста (upsert) |
| `POST /{site}/category-texts` | `{category_id, city_id, …поля}` |
| `GET /{site}/redirects` | правила редиректів (SEO, 23.10.2026): `id, source, target, code, kind (manual|auto|pack), city (slug або null = усі міста), hits, last_hit_at`. Фільтри: `?city=<slug>`, `?code=301`, `?kind=manual`, `?q=<підрядок>` |
| `POST /{site}/redirects` | JSON `{source, code?, target?, city?}` → 201 нове / 200 замінене. Ті самі перевірки, що в адмінці: жива адреса, цикл, редирект на себе — 422 з поясненням; ціль, що сама переадресовується, замінюється кінцевою; чужий домен у цілі — лише власнику з `ROLE_ADMIN`. Потрібен `content:write` |
| `DELETE /{site}/redirects/{id}` | → 204 |
| `GET /{site}/not-found` | журнал 404 (найчастіші першими): `path, city, host, hits, first_seen_at, last_hit_at, referer`. Фільтри `?city=`, `?q=`, `?limit=` (до 1000). Для звірки з GSC перед масовим створенням правил |
| `PUT\|POST /{site}/{kind}/{id}/image` | фото запису: multipart `file` (лише POST), JSON `{url}` або `{data, filename}`; `alt`, `alt_ru` — див. «Зображення» |
| `DELETE /{site}/{kind}/{id}/image` | прибрати фото й alt |

`{site}` — slug сайту з `/me`. Зміни пишуться одразу (як збереження в адмінці); slug, категорія послуги, порядок послуг,
фото «до» у роботах і міста (де надається, де ціни) — лише в адмінці. Робота без міста й послуги (показується всюди)
доступна через будь-який сайт інсталяції.

Відповіді за RFC 6750: 401 `invalid_token` (`WWW-Authenticate: Bearer realm="service-admin-api", error=…`), 403
`insufficient_scope` зі `scope=`, 429 `too_many_requests` + `Retry-After` (понад `app.admin_api_auth_rate_limit` невдалих
автентифікацій з IP за хвилину), 404 на хостах сайтів (`/api/admin` там нема — `AdminHostSubscriber`).

## Зображення (`content:write`, 23.10.2026)

Фото послуги, категорії, поста, роботи, члена команди, відгуку — ті самі поля, що в адмінці (`imageName`, `imageAlt`,
у постів ще `imageAltRu`): запис іде через сутність і Vich, тому ім'я генерує `SmartUniqueNamer`, старий оригінал
видаляється, розміри для шаблонів (`item_hero`, `teaser`, …) LiipImagine будує на першому показі. Міграцій нема.

`kind` — `items`, `categories`, `posts`, `works`, `team`, `reviews` (можна в однині: `item`, `category`, `post`, `work`,
`team`, `review`). Три джерела, одна адреса `/api/admin/v1/{site}/{kind}/{id}/image`:

```bash
A="Authorization: Bearer $SVC_TOKEN"; API="https://$ADMIN_HOST/api/admin/v1/example"

# 1. multipart — лише POST (PHP не розбирає multipart у PUT); поле file, необов'язкові alt, alt_ru (alt_ru — лише posts)
curl -sS -H "$A" -F file=@kitchen.jpg -F alt='Кухня після прибирання' "$API/items/42/image"

# 2. JSON з публічним URL (http/https; приватні, локальні, 169.254.x адреси — 422; до 3 редиректів, таймаут 10 с)
curl -sS -H "$A" -X PUT -H 'Content-Type: application/json' \
  -d '{"url":"https://images.example.com/kitchen.jpg","alt":"Кухня"}' "$API/items/42/image"

# 3. JSON з base64 (можна з префіксом data:image/jpeg;base64,); filename — лише підказка для імені, у шлях не потрапляє
curl -sS -H "$A" -X PUT -H 'Content-Type: application/json' \
  -d "{\"data\":\"$(base64 -w0 kitchen.jpg)\",\"filename\":\"kitchen.jpg\"}" "$API/posts/7/image"

# прибрати
curl -sS -H "$A" -X DELETE "$API/items/42/image"
```

Відповідь: `{"site","kind","id","image":{"url","name","alt","alt_ru","width","height","bytes"}}`; після `DELETE` —
`"image": null` і `"deleted": "<старе ім'я>"` (фото й так не було — `"deleted": null`, теж 200: DELETE ідемпотентний).
Той самий блок `image` є в `GET /{site}/{kind}/{id}`.

Межі й відмови (ті самі, що `Assert\Image` сутностей, перевіряє валідатор): до 10 МБ, JPEG/PNG/WebP **за вмістом**
(finfo + getimagesize; розширення й `Content-Type` не враховуються), до 8000×8000. SVG, GIF, HEIC/HEIF, AVIF — 422 з
поясненням; завеликий файл, base64 чи відповідь URL — 413 (base64 міряється до декодування, URL читається потоком і
обривається); понад `app.admin_api_image_rate_limit` (30) завантажень за хвилину на токен — 429 + `Retry-After`;
без `content:write` — 403. Кожна операція — у `var/log/security_audit.log` (`admin_api.image.put|delete`: хто, токен,
вид, id, джерело, MIME, розмір, яке ім'я замінено). Кеш варіантів Liip старого файлу прибирається (`VichLiipCacheSubscriber`,
і для адмінки). Межа 10 МБ діє з образів рушія цієї версії: `docker/php/*.ini` задають `upload_max_filesize = 10M`,
`post_max_size = 16M` (до того PHP-дефолт 2M/8M обмежував multipart в адмінці й API); nginx образів — `client_max_body_size 32m`.
На сторонньому хостингу перевірити ті самі значення. Multipart понад `post_max_size` → 413 з поясненням (JSON з base64
цей ліміт не зачіпає).

`PATCH` записів (усіх kind) проходить валідатор сутності, як форма адмінки: `stars` поза 1–5, від'ємна `position` тощо → 422
без запису.

Через MCP у Claude Code (після `claude mcp add … /mcp`): «Постав послузі 42 на сайті example фото з
https://images.example.com/kitchen.jpg, alt "Кухня після прибирання"» → модель викликає
`image_put {site: "example", kind: "items", id: 42, url: "…", alt: "…"}` і отримує `image.url` з розмірами; локальний
файл — `image_put` з `data` (base64) і `filename`; прибрати — `image_delete {site, kind, id}`.

## Параметри (`config/services.yaml`, пак — `config/parameters.yaml`)

```yaml
app.admin_api_token_max_days: 90      # найдовший строк токена
app.admin_api_auth_rate_limit: 30     # невдалих автентифікацій з IP за хвилину
app.admin_api_image_rate_limit: 30    # завантажень фото через API на токен за хвилину
```

## Експлуатація

- Таблиця `admin_api_token` (міграція `Version20261015100000`): `user_id` FK CASCADE, `token_hash` unique (sha256),
  `prefix` (12 символів), `scopes` JSON, `expires_at`, `revoked_at`, `revoked_by_id`, `last_used_at`, `last_used_ip`
  (анонімізований; оновлюється не частіше ніж раз на хвилину), `created_at`.
- Токен у логах не буває: лише префікс і причина. Значення після створення живе лише в сесії адмінки до першого показу.
- Після оновлення сайту до тега з цією функцією: міграція йде в `bin/site deploy`; у паку нічого не міняти.
