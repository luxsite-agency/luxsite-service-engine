#!/usr/bin/env bash
# shellcheck disable=SC2016  # бектики в очікуваних рядках — синтаксис правил traefik, не підстановка
# Тести bin/site без сервера (CI job site-ops; локально: bash tests/site/run.sh):
#   перевірка shellcheck усіх скриптів, валідатор на реєстрі-фікстурі й паку-фікстурі, `docker compose config` стенда,
#   сухі прогони DRY_RUN=1 команд і відмови запобіжників (стара схема, невідомий ключ).
set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1
export SITES_FILE=tests/site/sites.yaml DRY_RUN=1 SITE_YES=1 SITE_NO_TLS=1
pass=0 fail=0
t() { # t <опис> <очікуваний код: 0|!0> <команда…>
    local name="$1" want="$2"; shift 2
    local out rc; out="$("$@" 2>&1)"; rc=$?
    if { [ "$want" = 0 ] && [ "$rc" = 0 ]; } || { [ "$want" = '!0' ] && [ "$rc" != 0 ]; }; then
        pass=$((pass + 1)); echo "ok   $name"
    else
        fail=$((fail + 1)); echo "FAIL $name (код $rc)"; echo "$out" | sed 's/^/     | /' | tail -n 25
    fi
    LAST="$out"
}
has() { if grep -qF -- "$1" <<<"$LAST"; then pass=$((pass + 1)); echo "ok     ↳ є «$1»"; else fail=$((fail + 1)); echo "FAIL   ↳ нема «$1»"; fi; }
hasnt() { if grep -qF -- "$1" <<<"$LAST"; then fail=$((fail + 1)); echo "FAIL   ↳ є «$1»"; else pass=$((pass + 1)); echo "ok     ↳ нема «$1»"; fi; }

sc_files=(bin/site bin/site.d/*.sh tests/site/run.sh tests/site/cron.sh tests/site/nginx-gzip.sh tests/site/nginx-static.sh)
if command -v shellcheck >/dev/null; then t "shellcheck" 0 shellcheck -x "${sc_files[@]}"
elif command -v docker >/dev/null; then t "shellcheck (docker)" 0 docker run --rm -e LANG=C.UTF-8 -e LC_ALL=C.UTF-8 -v "$PWD:/mnt" -w /mnt koalaman/shellcheck:stable -x "${sc_files[@]}"
else echo "skip shellcheck: нема ні shellcheck, ні docker"; fi
t "python: синтаксис валідатора" 0 python3 -m py_compile bin/site.d/_validate.py
t "unittest: tests/site/test_*.py (validate: symlink у паку)" 0 python3 -m unittest discover -s tests/site -p "test_*.py"

# Валідатор
t "validate: реєстр-фікстура" 0 bin/site validate
has "validate: OK"
t "validate: пак-фікстура client" 0 bin/site validate client
t "validate: пак-фікстура demo" 0 bin/site validate demo
t "validate: site-template" 0 bin/site validate site-template
t "validate: приклад реєстру sites.example.yaml" 0 env SITES_FILE=sites.example.yaml bin/site validate
bad="$(mktemp -d)"; trap 'rm -rf "$bad"' EXIT
cp -a tests/site/pack-demo "$bad/pack-beta"; sed -i -e 's/\bdemo\b/beta/g' "$bad/pack-beta/site.yaml" "$bad/pack-beta/config/parameters.yaml"
cp -a site-template/. "$bad/"; printf 'DATABASE_URL=mysql://u:secretpass@h/db\n' > "$bad/.env.local"; printf 'parameters:\n    app.nope: 1\n' > "$bad/config/parameters.yaml"
t "validate: пак із секретом і невідомим параметром — відмова" '!0' bin/site validate "$bad"
has ".env.local"; has "невідомий рушію параметр"
printf 'parameters:\n    app.crm: { system: keycrm, bitrix24: { hook: "https://x.bitrix24.ua/rest/1/tok1234/" } }\n' > "$bad/config/parameters.yaml"
t "validate: невідома CRM і вебхук Bitrix24 у паку — відмова" '!0' bin/site validate "$bad"
has "app.crm.system"; has "вебхука Bitrix24"
printf 'parameters:\n    app.blog_prefix: "Новини"\n' > "$bad/config/parameters.yaml"
t "validate: app.blog_prefix не [a-z0-9-] — відмова" '!0' bin/site validate "$bad"
has "app.blog_prefix"
printf 'parameters:\n    app.blog_prefix: services\n' > "$bad/config/parameters.yaml"
t "validate: app.blog_prefix = зарезервований розділ — відмова" '!0' bin/site validate "$bad"
has "зарезервований"
printf 'parameters:\n    app.blog_prefix: news\n    app.catalog.url_scheme: root\n' > "$bad/config/parameters.yaml"; rm -f "$bad/.env.local"
t "validate: app.blog_prefix news + схема root — ок" 0 bin/site validate "$bad"
printf 'CLOUDFLARE_DNS_TOKEN=abcdefghijk1234\n' > "$bad/notes.md"
t "validate: токен Cloudflare у паку — відмова" '!0' bin/site validate "$bad"
has "схоже на секрет"; rm -f "$bad/notes.md"
printf 'parameters:\n    app.calculator.mode: area\n    app.calculator.path: { uk: "/kalkuliator/", ru: "/ru/kalkuliator/" }\n' > "$bad/config/parameters.yaml"
t "validate: app.calculator.* коректні — ок" 0 bin/site validate "$bad"
printf 'parameters:\n    app.calculator.mode: table\n    app.calculator.path: { uk: "/kalkuliator", ru: "/kalkuliator/" }\n' > "$bad/config/parameters.yaml"
t "validate: app.calculator.mode і .path хибні — відмова" '!0' bin/site validate "$bad"
has "app.calculator.mode"; has "app.calculator.path.uk"; has "app.calculator.path.ru"
printf 'parameters:\n    app.blog_prefix: novosti\n    app.catalog.url_scheme: slug\n    app.pages: true\n' > "$bad/config/parameters.yaml"
t "validate: схема slug + app.pages — ок" 0 bin/site validate "$bad"
printf 'parameters:\n    app.catalog.url_scheme: pages\n    app.pages: "yes"\n' > "$bad/config/parameters.yaml"
t "validate: невідома схема і app.pages не bool — відмова" '!0' bin/site validate "$bad"
has "flat|nested|root|slug"; has "app.pages — true|false"
printf 'parameters:\n    app.ru_mode: noindex\n' > "$bad/config/parameters.yaml"
t "validate: app.ru_mode noindex — ок" 0 bin/site validate "$bad"
printf 'parameters:\n    app.ru_mode: hidden\n' > "$bad/config/parameters.yaml"
t "validate: app.ru_mode невідомий — відмова" '!0' bin/site validate "$bad"
has "app.ru_mode має бути full|noindex|off"
sed -e 's/^          extra: \[north-demo.example.org\]$/          extra: north-demo.example.org/' tests/site/sites.yaml > "$bad/sites-extra.yaml"
t "validate: domains.extra не список — відмова" '!0' env SITES_FILE="$bad/sites-extra.yaml" bin/site validate
has "domains.extra"
sed -e 's/^          extra: \[north-demo.example.org\]$/          extra: [demo.example.com]/' tests/site/sites.yaml > "$bad/sites-extra2.yaml"
t "validate: domains.extra = domains.site — відмова" '!0' env SITES_FILE="$bad/sites-extra2.yaml" bin/site validate
has "без повторів"
sed -e 's/^          proxy: edge$/          proxy: nginx/' tests/site/sites.yaml > "$bad/sites-proxy.yaml"
t "validate: невідомий server.proxy — відмова" '!0' env SITES_FILE="$bad/sites-proxy.yaml" bin/site validate
has "server.proxy"
sed -e '/^          runtime: fastpanel$/a\          proxy: edge' tests/site/sites.yaml > "$bad/sites-proxy2.yaml"
t "validate: proxy на fastpanel — відмова" '!0' env SITES_FILE="$bad/sites-proxy2.yaml" bin/site validate
t "site_ctx: proxy на fastpanel — відмова" '!0' env SITES_FILE="$bad/sites-proxy2.yaml" bin/site deploy client HEAD
sed -e 's#^          compose: /opt/stand/compose/beta.yml$#          compose: ""#' tests/site/sites.yaml > "$bad/sites-compose.yaml"
t "validate: порожній server.compose — відмова" '!0' env SITES_FILE="$bad/sites-compose.yaml" bin/site validate
has "server.compose"
sed -e '/^          runtime: fastpanel$/a\          compose: docker-compose.traefik.yml' tests/site/sites.yaml > "$bad/sites-compose2.yaml"
t "validate: compose на fastpanel — відмова" '!0' env SITES_FILE="$bad/sites-compose2.yaml" bin/site validate
t "site_ctx: compose на fastpanel — відмова" '!0' env SITES_FILE="$bad/sites-compose2.yaml" bin/site deploy client HEAD

# compose стенда
if command -v docker >/dev/null; then
    # gzip у nginx стенда: справжній nginx з docker/nginx/traefik.conf (HTML, css, js, json, svg стиснуті лише з Accept-Encoding)
    t "nginx стенда: gzip текстових відповідей" 0 bash tests/site/nginx-gzip.sh
    has "nginx-gzip: OK"
    for conf in traefik edge; do
        t "nginx $conf: статика з ?v= — immutable на рік, без ?v= — ні" 0 bash tests/site/nginx-static.sh "docker/nginx/$conf.conf"
        has "nginx-static: OK"
        t "nginx $conf: static_immutable паку — /assets/* і без ?v=, крім admin-* рушія" 0 bash tests/site/nginx-static.sh "docker/nginx/$conf.conf" pack
        has "nginx-static: OK"
    done
    t "compose config: стенд за traefik" 0 env SITE=demo SITE_ROOT=/tmp/site-demo docker compose -f docker-compose.traefik.yml config --services
    has nginx; has mysql; has mailpit
    t "compose config: хости з реєстру в мітках traefik" 0 env SITE=demo SITE_ROOT=/tmp/site-demo SITE_HOST=demo.example.com SITE_ADMIN=demo-admin.example.com SITE_MAIL_HOST=demo-mail.example.com docker compose -f docker-compose.traefik.yml config
    has 'Host(`demo.example.com`)'; has 'Host(`demo-admin.example.com`)'; has 'Host(`demo-mail.example.com`)'; has '+-demo.example.com$$`)'
    t "compose config: без хостів — дефолти *.localhost" 0 env SITE=demo SITE_ROOT=/tmp/site-demo docker compose -f docker-compose.traefik.yml config
    has 'Host(`demo.localhost`)'; has 'Host(`demo-mail.localhost`)'
    t "compose config: без SITE_ROOT — помилка" '!0' env SITE=demo docker compose -f docker-compose.traefik.yml config -q
    edgeroot="$(mktemp -d)/site-edgedemo"; mkdir -p "$edgeroot/shared"; printf 'MYSQL_ROOT_PASSWORD=x
' > "$edgeroot/shared/db.env"
    t "compose config: прод за edge" 0 env SITE=edgedemo SITE_ROOT="$edgeroot" docker compose -f docker-compose.edge.yml config
    has "service-edgedemo-nginx"; has "external: true"; has "Dockerfile.edge"; has "MYSQL_ROOT_PASSWORD"
    if grep -qE '^ +(ports|labels):' docker-compose.edge.yml; then fail=$((fail + 1)); echo "FAIL   ↳ edge: ports/labels у compose"; else pass=$((pass + 1)); echo "ok     ↳ edge: без ports і міток traefik"; fi
    rm -rf "$(dirname "$edgeroot")"
fi

# Лічильник коментарів у HTML (bin/site doctor: «коментарі у HTML: 0») на фікстурі
t "python: синтаксис лічильника коментарів" 0 python3 -m py_compile bin/site.d/_htmlcomments.py
printf '<!DOCTYPE html><html><head><!--[if IE]><p>x</p><![endif]--><style>/* a */ b{}</style><script type="application/ld+json">{"a":"/* не рахувати */"}</script><script>\n// c\nvar a=1; /* d */</script></head><body><!-- e --><p>t</p></body></html>' > "$bad/dirty.html"
printf '<!DOCTYPE html><html><head><style>b{}</style><script type="application/ld+json">{"a":"/* не рахувати */"}</script><script>var a=1;</script></head><body><p>t</p></body></html>' > "$bad/clean.html"
t "лічильник: брудна сторінка — 4 коментарі" 0 python3 bin/site.d/_htmlcomments.py "$bad/dirty.html"
has "total=4"; has "html=1"; has "block=2"; has "line=1"
t "лічильник: чиста сторінка — 0" 0 python3 bin/site.d/_htmlcomments.py "$bad/clean.html"
has "total=0"

# Диспетчер
t "help" 0 bin/site help
has deploy; has doctor; has cutover
t "невідома команда" '!0' bin/site nope
t "команда з _ не запускається" '!0' bin/site _lib
t "некоректний ключ" '!0' bin/site deploy 'Bad_Key'
t "ключа нема в реєстрі" '!0' bin/site deploy nosuch

# Сухі прогони
t "deploy client (ssh, fastpanel, пак-фікстура)" 0 bin/site deploy client HEAD
has "тег"
has "[dry-run] ssh client.example.com deploy"
t "deploy demo (local, docker, --pack)" 0 bin/site deploy demo HEAD --pack tests/site/pack-demo
has "[dry-run] smoke"; has "перемикання на"
has "https://north-demo.example.org/sitemap.xml"; has "http_check demo.example.com north-demo.example.org"
# Пак із symlink (рев'ю 27.11.2026): deploy робить `cat $pack/config/parameters.yaml` і cp -a теми/шаблонів у реліз від root —
# симлінк на /root/.ssh/id_ed25519, /etc/shadow чи файли іншого сайту віддав би їх будь-кому з push у репо паку. Будь-який symlink
# поза .git — відмова validate, deploy не починається.
for rel in config/parameters.yaml themes/demo/theme.css templates/partials/evil.html.twig translations/messages.uk.yaml content/dir; do
    lp="$bad/pack-link"; rm -rf "$lp"; cp -a tests/site/pack-demo "$lp"; mkdir -p "$lp/$(dirname "$rel")"; rm -f "$lp/$rel"
    if [ "$rel" = content/dir ]; then ln -s /etc "$lp/$rel"; else ln -s /etc/hostname "$lp/$rel"; fi
    t "validate: пак із symlink $rel — відмова" '!0' bin/site validate "$lp"
    has "символьне посилання"; has "$rel"
done
t "deploy demo з паком із symlink — не починається" '!0' bin/site deploy demo HEAD --pack "$lp"
has "символьне посилання"
t "  ↳ без «перемикання на» і без вмісту файла сервера" 0 bash -c '! grep -q "перемикання на" <<<"$1" && ! grep -qF -- "$2" <<<"$1"' _ "$LAST" "$(cat /etc/hostname)"
lp="$bad/pack-link"; rm -rf "$lp"; cp -a tests/site/pack-demo "$lp"; rm -f "$lp/config/parameters.yaml"; ln -s /nonexistent/secret "$lp/config/parameters.yaml"
t "validate: пак із битим symlink — відмова" '!0' bin/site validate "$lp"
has "символьне посилання"
rm -rf "$lp"
# Корінь сайту з паку (public/, 02.12.2026): /assets/*, robots.txt, llms.txt, іконки — у public/ релізу поруч з index.php.
# Лише статика з білого списку розширень, без файлів рушія (index.php, assets/admin-*.js) і без тек, якими керує рушій чи deploy.
lp="$bad/pack-public"; rm -rf "$lp"; cp -a tests/site/pack-demo "$lp"; mkdir -p "$lp/public/assets"
echo 'body{}' > "$lp/public/assets/style.css"; echo 'demo' > "$lp/public/assets/visit.js"; echo '# Demo' > "$lp/public/llms.txt"
t "validate: пак з public/ (assets, llms)" 0 bin/site validate "$lp"
t "deploy demo з public/ паку" 0 bin/site deploy demo HEAD --pack "$lp"
has "корінь сайту з паку: 3 файл."
tag_plain="$(grep -o '→ тег [^,]*' <<<"$LAST")"
# robots.txt і sitemap*.xml віддає рушій: статика з паку обійшла б noindex міста (Disallow: /) і карту з БД
for rel in index.php assets/admin-tabs.js themes/demo/x.css media/x.jpg theme-live/x.css bundles/x.js x.php page.html .htaccess .well-known/x robots.txt sitemap.xml sitemap-en.xml; do
    lb="$bad/pack-public-bad"; rm -rf "$lb"; cp -a "$lp" "$lb"; mkdir -p "$lb/public/$(dirname "$rel")"; echo x > "$lb/public/$rel"
    t "validate: public/$rel — відмова" '!0' bin/site validate "$lb"
    has "public/$rel"
done
t "deploy demo з public/index.php у паку — не починається" '!0' bin/site deploy demo HEAD --pack "$lb"
# site.yaml static_immutable (02.12.2026): префікси, де статика паку кешується на рік і без ?v= (перенесений сайт: /assets/* воркера)
printf 'static_immutable: [/assets/]\n' >> "$lp/site.yaml"
t "validate: static_immutable [/assets/]" 0 bin/site validate "$lp"
t "deploy demo зі static_immutable — префікс у nginx релізу" 0 bin/site deploy demo HEAD --pack "$lp"
has "статика без ?v=, immutable (site.yaml static_immutable): /assets/"
# інший static_immutable — інший тег релізу (інакше upload побачив би «exists» і лишив nginx старого релізу)
tag_immut="$(grep -o '→ тег [^,]*' <<<"$LAST")"
t "  ↳ static_immutable міняє тег релізу" 0 test -n "$tag_plain" -a -n "$tag_immut" -a "$tag_plain" != "$tag_immut"
for v in "[assets/]" "[/assets]" "[/]" "[/media/]" "[/themes/x/]" "[/a b/]" "[/../]" "[]" "/assets/"; do
    lb="$bad/pack-immut-bad"; rm -rf "$lb"; cp -a "$lp" "$lb"; sed -i '/^static_immutable:/d' "$lb/site.yaml"; printf 'static_immutable: %s\n' "$v" >> "$lb/site.yaml"
    t "validate: static_immutable $v — відмова" '!0' bin/site validate "$lb"
    has "static_immutable"
done
rm -rf "$lp" "$lb"
# Розширення паку (site.yaml extensions, 10.12.2026): бандл сайту з окремого git-репо на тезі чи sha. Фікстура —
# tests/Fixtures/extension-reports, тут вона стає окремим репо з тегом; контекст релізу — SITE_CTX_DIR (dry-run його лишає).
ext_repo() { # ext_repo <тека> [composer.json] — репо розширення з тегом v1.0.0
    rm -rf "$1"; cp -a tests/Fixtures/extension-reports "$1"
    [ -z "${2-}" ] || printf '%s\n' "$2" > "$1/composer.json"
    git -C "$1" init -q && git -C "$1" add -A && git -C "$1" -c user.email=ci@example.test -c user.name=ci commit -qm v1.0.0 && git -C "$1" tag v1.0.0
}
ext_pack() { # ext_pack <тека паку> <repo> <ref> [bundle]
    rm -rf "$1"; cp -a tests/site/pack-demo "$1"
    printf 'extensions:\n    - name: reports\n      repo: %s\n      ref: %s\n      bundle: %s\n' "$2" "$3" "${4:-Acme\Reports\ReportsBundle}" >> "$1/site.yaml"
    mkdir -p "$1/config/extensions"; printf "reports:\n    title: 'Звіти'\n" > "$1/config/extensions/reports.yaml"
}
er="$bad/ext-reports" ep="$bad/pack-ext" ctx="$bad/ctx"
ext_repo "$er"
rm -rf "$ctx"; t "deploy demo без extensions (контекст у SITE_CTX_DIR)" 0 env SITE_CTX_DIR="$ctx" bin/site deploy demo HEAD --pack tests/site/pack-demo
t "  ↳ нема extensions/, config/site/extensions.php і рядків extension. у SITE_RELEASE" 0 bash -c '[ -f "$1/src/Kernel.php" ] && [ ! -e "$1/extensions" ] && [ ! -e "$1/config/site/extensions.php" ] && [ ! -e "$1/config/site/extensions" ] && ! grep -q "^extension\." "$1/SITE_RELEASE"' _ "$ctx"
ext_pack "$ep" "$er" v1.0.0
t "validate: пак з розширенням" 0 bin/site validate "$ep"
rm -rf "$ctx"; t "deploy demo з розширенням (локальне репо, тег v1.0.0)" 0 env SITE_CTX_DIR="$ctx" bin/site deploy demo HEAD --pack "$ep"
has "розширення reports: v1.0.0"; has "[dry-run] контекст"
tag_ext1="$(grep -o '→ тег [^,]*' <<<"$LAST")"
t "  ↳ у релізі composer.json, src, templates, migrations, config, LICENSE; без tests, .git, README" 0 bash -c 'e="$1/extensions/reports"; [ -f "$e/composer.json" ] && [ -f "$e/src/ReportsBundle.php" ] && [ -f "$e/templates/index.html.twig" ] && [ -f "$e/migrations/Version20261210000000.php" ] && [ -f "$e/config/routes.yaml" ] && [ -f "$e/LICENSE" ] && [ ! -e "$e/tests" ] && [ ! -e "$e/.git" ] && [ ! -e "$e/README.md" ]' _ "$ctx"
t "  ↳ конфіг розширення з паку → config/site/extensions/reports.yaml" 0 grep -qF "title: 'Звіти'" "$ctx/config/site/extensions/reports.yaml"
# Windows: Python пише в cp1252 і падав на кирилиці в згенерованому extensions.php — bin/site сам ставить UTF-8 для своїх скриптів
rm -rf "$bad/ctx-cp"; t "deploy з розширенням, коли Python налаштовано не на UTF-8 (cp1252, як на Windows)" 0 env PYTHONIOENCODING=cp1252 SITE_CTX_DIR="$bad/ctx-cp" bin/site deploy demo HEAD --pack "$ep"
t "  ↳ extensions.php згенеровано, коментар кирилицею цілий" 0 grep -q "Згенеровано bin/site deploy" "$bad/ctx-cp/config/site/extensions.php"
sha1="$(git -C "$er" rev-parse HEAD)"
t "  ↳ config/site/extensions.php: клас бандла, ref, sha, PSR-4" 0 bash -c 'grep -qF "Acme\\\\Reports\\\\ReportsBundle" "$1" && grep -qF "v1.0.0" "$1" && grep -qF "$2" "$1" && grep -qF "src/" "$1"' _ "$ctx/config/site/extensions.php" "$sha1"
t "  ↳ SITE_RELEASE: extension.reports=v1.0.0 <sha12>" 0 grep -qx "extension.reports=v1.0.0 ${sha1:0:12}" "$ctx/SITE_RELEASE"
if command -v php >/dev/null; then
    t "  ↳ bin/site-extensions.php читає згенерований extensions.php" 0 php "$ctx/bin/site-extensions.php" "$ctx"
    has "ext.reports=ref=v1.0.0 sha=${sha1:0:12} bundle=Acme\\Reports\\ReportsBundle loaded=yes"
else echo "skip bin/site-extensions.php: нема php"; fi
# лише новий ref розширення (новий тег у його репо) → інший тег релізу, у SITE_RELEASE новий ref і sha
echo '// v1.0.1' >> "$er/src/ReportCounter.php"; git -C "$er" -c user.email=ci@example.test -c user.name=ci commit -qam v1.0.1; git -C "$er" tag v1.0.1
ext_pack "$ep" "$er" v1.0.1
rm -rf "$ctx"; t "deploy demo: розширення на v1.0.1" 0 env SITE_CTX_DIR="$ctx" bin/site deploy demo HEAD --pack "$ep"
tag_ext2="$(grep -o '→ тег [^,]*' <<<"$LAST")"; sha2="$(git -C "$er" rev-parse HEAD)"
t "  ↳ інший тег релізу" 0 test -n "$tag_ext1" -a -n "$tag_ext2" -a "$tag_ext1" != "$tag_ext2"
t "  ↳ SITE_RELEASE: extension.reports=v1.0.1 <новий sha12>" 0 grep -qx "extension.reports=v1.0.1 ${sha2:0:12}" "$ctx/SITE_RELEASE"
t "  ↳ код розширення — з тегу v1.0.1" 0 grep -q '// v1.0.1' "$ctx/extensions/reports/src/ReportCounter.php"
ext_pack "$ep" "$er" "$sha1"
rm -rf "$ctx"; t "deploy demo: розширення на повному sha" 0 env SITE_CTX_DIR="$ctx" bin/site deploy demo HEAD --pack "$ep"
t "  ↳ код із цього коміту" 0 bash -c '! grep -q "// v1.0.1" "$1/extensions/reports/src/ReportCounter.php"' _ "$ctx"
# відмови: гілка, неіснуючий ref, пакет поза composer.lock рушія, клас бандла, якого нема — до відправки на сервер
ext_pack "$ep" "$er" main
t "validate: ref main (гілка) — відмова" '!0' bin/site validate "$ep"
has "гілк"
t "deploy: ref main — не починається" '!0' bin/site deploy demo HEAD --pack "$ep"
hasnt "[dry-run] контекст"
ext_pack "$ep" "$er" v9.9.9
t "deploy: ref v9.9.9, якого в репо нема — відмова до відправки" '!0' bin/site deploy demo HEAD --pack "$ep"
has "v9.9.9"; hasnt "[dry-run] контекст"; hasnt "→ тег"
ext_pack "$ep" "$er" 0123456789abcdef0123456789abcdef01234567
t "deploy: sha, якого в репо нема — відмова до відправки" '!0' bin/site deploy demo HEAD --pack "$ep"
hasnt "[dry-run] контекст"
er2="$bad/ext-req"
ext_repo "$er2" '{"name": "acme/reports", "require": {"php": ">=8.4", "acme/nope": "^1.0"}, "autoload": {"psr-4": {"Acme\\Reports\\": "src/"}}}'
ext_pack "$ep" "$er2" v1.0.0
t "deploy: розширення вимагає пакет, якого нема в composer.lock рушія — відмова" '!0' bin/site deploy demo HEAD --pack "$ep"
has "acme/nope"; hasnt "[dry-run] контекст"
ext_repo "$er2" '{"name": "acme/reports", "require": {"symfony/framework-bundle": "^7.0", "ext-intl": "*"}, "autoload": {"psr-4": {"Acme\\Reports\\": "src/"}}}'
t "deploy: версія пакета в composer.lock рушія не задовольняє обмеження — відмова" '!0' bin/site deploy demo HEAD --pack "$ep"
has "symfony/framework-bundle"; has "^7.0"; hasnt "[dry-run] контекст"
ext_pack "$ep" "$er" v1.0.0 'Acme\Reports\NopeBundle'
t "deploy: клас бандла, якого нема в розширенні — відмова до відправки" '!0' bin/site deploy demo HEAD --pack "$ep"
has 'Acme\Reports\NopeBundle'; hasnt "[dry-run] контекст"
ext_pack "$ep" "$er" v1.0.0 'App\Kernel'
t "deploy: бандл у просторі імен рушія App\\ — відмова" '!0' bin/site deploy demo HEAD --pack "$ep"
hasnt "[dry-run] контекст"
# формат і конфіг без запису
ext_pack "$ep" "$er" v1.0.0; printf 'x:\n    a: 1\n' > "$ep/config/extensions/x.yaml"
t "validate: config/extensions/x.yaml без запису x у site.yaml — відмова" '!0' bin/site validate "$ep"
has "config/extensions/x.yaml"
ext_pack "$ep" "$er" v1.0.0; printf '    - name: reports\n      repo: acme/reports\n      ref: v1.0.0\n      bundle: Acme\\Reports\\ReportsBundle\n' >> "$ep/site.yaml"
t "validate: два розширення з одним ім'ям — відмова" '!0' bin/site validate "$ep"
has "reports"
ext_pack "$ep" "$er" v1.0.0 'ReportsBundle'
t "validate: bundle без простору імен — відмова" '!0' bin/site validate "$ep"
has "bundle"
ext_pack "$ep" "$er" v1.0.0; sed -i 's/^    - name: reports$/    - name: Reports_X/' "$ep/site.yaml"
t "validate: ім'я розширення не [a-z0-9-] — відмова" '!0' bin/site validate "$ep"
has "Reports_X"
ext_pack "$ep" "$er" v1.0.0; sed -i 's/^    - name: reports$/    - name: 123/' "$ep/site.yaml"; mv "$ep/config/extensions/reports.yaml" "$ep/config/extensions/123.yaml"
t "validate: ім'я розширення лише з цифр (PHP зробить ключ числом) — відмова" '!0' bin/site validate "$ep"
has "123"
# рев'ю #112: provide/replace у composer.lock рушія — з їхніми версіями, не «будь-яка»
ext_repo "$er2" '{"name": "acme/reports", "require": {"psr/log-implementation": "^4.0"}, "autoload": {"psr-4": {"Acme\\Reports\\": "src/"}}}'
ext_pack "$ep" "$er2" v1.0.0
rm -rf "$ctx"; t "deploy: віртуальний пакет (provide) з версією, якої рушій не дає — відмова" '!0' env SITE_CTX_DIR="$ctx" bin/site deploy demo HEAD --pack "$ep"
has "psr/log-implementation"; has "^4.0"; hasnt "[dry-run] контекст"
ext_repo "$er2" '{"name": "acme/reports", "require": {"psr/log-implementation": "^1.0 || ^3.0"}, "autoload": {"psr-4": {"Acme\\Reports\\": "src/"}}}'
rm -rf "$ctx"; t "deploy: віртуальний пакет (provide) у межах версій рушія — гаразд" 0 env SITE_CTX_DIR="$ctx" bin/site deploy demo HEAD --pack "$ep"
# рев'ю #112: клас бандла — повне ім'я (простір імен у файлі), не лише коротке
ext_repo "$er2"; sed -i 's/^namespace Acme\\Reports;$/namespace Acme\\Other;/' "$er2/src/ReportsBundle.php"
git -C "$er2" -c user.email=ci@example.test -c user.name=ci commit -qam "wrong ns"; git -C "$er2" tag -f v1.0.0 >/dev/null
t "  ↳ фікстура: файл бандла в іншому просторі імен" 0 grep -qx 'namespace Acme\\Other;' "$er2/src/ReportsBundle.php"
ext_pack "$ep" "$er2" v1.0.0
rm -rf "$ctx"; t "deploy: файл за PSR-4 оголошує ReportsBundle в іншому просторі імен — відмова до відправки" '!0' env SITE_CTX_DIR="$ctx" bin/site deploy demo HEAD --pack "$ep"
has 'Acme\Reports\ReportsBundle'; hasnt "[dry-run] контекст"
# рев'ю #112: рушій без підтримки розширень (старий тег) + пак з extensions — відмова до відправки
eng="$bad/eng-old"; rm -rf "$eng"; mkdir -p "$eng"; git archive HEAD | tar -x -C "$eng"; rm -rf "$eng/src/Extension" "$eng/bin/site-extensions.php"
git -C "$eng" init -q && git -C "$eng" add -A && git -C "$eng" -c user.email=ci@example.test -c user.name=ci commit -qm old
ext_pack "$ep" "$er" v1.0.0
rm -rf "$ctx"; t "deploy: рушій без розширень паку + пак з extensions — відмова" '!0' env SITE_CTX_DIR="$ctx" "$eng/bin/site" deploy demo HEAD --pack "$ep"
has "не підтримує розширень паку"; hasnt "[dry-run] контекст"; hasnt "→ тег"
rm -rf "$ctx"; t "deploy: той самий рушій, пак без extensions — як завжди" 0 env SITE_CTX_DIR="$ctx" "$eng/bin/site" deploy demo HEAD --pack tests/site/pack-demo
rm -rf "$eng"
# рев'ю #112: sync для паку з repo (без локального pack) рахує хеш паку з розширеннями, як deploy
# repo: acme/pack-demo → git@github.com:acme/pack-demo.git, а git (url.insteadOf з GIT_CONFIG_*) бере його з локальної теки
gp="$bad/gh/pack-demo.git"; mkdir -p "$bad/gh"; ext_pack "$gp" "$er" v1.0.0
git -C "$gp" init -q && git -C "$gp" add -A && git -C "$gp" -c user.email=ci@example.test -c user.name=ci commit -qm pack
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0="url.$bad/gh/.insteadOf" GIT_CONFIG_VALUE_0="git@github.com:acme/"
printf 'version: 1\nsites:\n    - key: demo\n      server: { host: local, runtime: fastpanel, path: %s, php: php }\n      domains: { site: demo.example.com, admin: admin.demo.example.com }\n      locales: [uk]\n      engine: HEAD\n      repo: acme/pack-demo\n' "$bad/srv/site-demo" > "$bad/sites-repo.yaml"
rm -rf "$ctx"; t "deploy demo з паку repo (для хешу)" 0 env SITE_CTX_DIR="$ctx" SITES_FILE="$bad/sites-repo.yaml" bin/site deploy demo HEAD
hash_r1="$(grep -o '→ тег [0-9a-f]*-[0-9a-f]*' <<<"$LAST" | sed 's/.*-//')"
t "sync demo: пак з repo" 0 env SITES_FILE="$bad/sites-repo.yaml" bin/site sync demo
has "+ пак $hash_r1 → deploy"; hasnt "+ пак ? →"
sed -i 's/^      ref: v1.0.0$/      ref: v1.0.1/' "$gp/site.yaml"; git -C "$gp" -c user.email=ci@example.test -c user.name=ci commit -qam "ext v1.0.1"
t "sync demo: новий ref розширення в паку repo → інший хеш паку" 0 env SITES_FILE="$bad/sites-repo.yaml" bin/site sync demo
hash_r2="$(grep -o '+ пак [0-9a-f]* →' <<<"$LAST" | head -n1 | cut -d' ' -f3)"
t "  ↳ хеш змінився" 0 test -n "$hash_r1" -a -n "$hash_r2" -a "$hash_r1" != "$hash_r2"
unset GIT_CONFIG_COUNT GIT_CONFIG_KEY_0 GIT_CONFIG_VALUE_0
rm -rf "$bad/srv" "$bad/gh"
# рев'ю #112: битий список розширень — doctor пише FAIL і перевіряє далі (php-заглушка: site-extensions.php падає)
droot="$bad/srv/site-extdemo"; mkdir -p "$droot/releases/t1/config/site"; ln -s releases/t1 "$droot/current"
printf 'SITE_TAG=t1\nSITE_PREV_TAG=\n' > "$droot/release.env"; printf '<?php return 5;\n' > "$droot/releases/t1/config/site/extensions.php"
printf 'key=extdemo\nengine_sha=000000000000\n' > "$droot/releases/t1/SITE_RELEASE"
printf '#!/bin/sh\ncase "$*" in *site-extensions.php*) echo "ext.error=config/site/extensions.php: очікується масив розширень"; exit 1 ;; esac\nexit 1\n' > "$bad/fakephp"; chmod +x "$bad/fakephp"
printf 'version: 1\nsites:\n    - key: extdemo\n      server: { host: local, runtime: fastpanel, path: %s, php: %s }\n      domains: { site: extdemo.example.com, admin: admin.extdemo.example.com }\n      locales: [uk]\n      engine: HEAD\n' "$droot" "$bad/fakephp" > "$bad/sites-ext2.yaml"
t "doctor extdemo (список розширень не читається)" '!0' env DRY_RUN=0 SITE_NO_HTTP=1 SITES_FILE="$bad/sites-ext2.yaml" bin/site doctor extdemo
has "[FAIL] розширення: список релізу не читається (config/site/extensions.php: очікується масив розширень)"; hasnt "сервер недоступний"; has "міграції:"
rm -rf "$bad/srv"
# doctor: рядок на розширення (ім'я, ref, бандл завантажується) — на зібраному вище контексті як «сервері» (fastpanel, локально)
if command -v php >/dev/null; then
    ext_pack "$ep" "$er" v1.0.1
    rm -rf "$ctx"; t "deploy demo для doctor" 0 env SITE_CTX_DIR="$ctx" bin/site deploy demo HEAD --pack "$ep"
    droot="$bad/srv/site-extdemo"; rm -rf "$droot"; mkdir -p "$droot/releases"; cp -a "$ctx" "$droot/releases/t1"
    ln -s releases/t1 "$droot/current"; printf 'SITE_TAG=t1\nSITE_PREV_TAG=\n' > "$droot/release.env"
    printf 'version: 1\nsites:\n    - key: extdemo\n      server: { host: local, runtime: fastpanel, path: %s, php: php }\n      domains: { site: extdemo.example.com, admin: admin.extdemo.example.com }\n      locales: [uk]\n      engine: HEAD\n' "$droot" > "$bad/sites-ext.yaml"
    t "doctor extdemo (розширення в релізі)" '!0' env DRY_RUN=0 SITE_NO_HTTP=1 SITES_FILE="$bad/sites-ext.yaml" bin/site doctor extdemo
    has "[OK]   розширення reports: v1.0.1 (${sha2:0:12}), бандл Acme\\Reports\\ReportsBundle завантажується"
    sed -i 's/ReportsBundle/NopeBundle/' "$droot/current/config/site/extensions.php"
    t "doctor extdemo (битий клас бандла)" '!0' env DRY_RUN=0 SITE_NO_HTTP=1 SITES_FILE="$bad/sites-ext.yaml" bin/site doctor extdemo
    has "[FAIL] розширення reports: v1.0.1 (${sha2:0:12}), бандл Acme\\Reports\\NopeBundle не завантажується"
    rm -rf "$bad/srv"
else echo "skip doctor розширень: нема php"; fi
rm -rf "$ctx" "$ep" "$er" "$er2"

t "backup edgedemo (ssh, docker + proxy edge)" 0 bin/site backup edgedemo
has "[dry-run] ssh edge.example.com backup"
t "_remote.sh deploy: docker/edge (сухий прогін на сервері)" 0 env SITE_RUNTIME=docker SITE_PROXY=edge SITE_CRON=0 bash bin/site.d/_remote.sh deploy edgedemo /tmp/nonexistent/site-edgedemo t1
has "рантайм docker/edge"; has "shared/db.env"; has "docker-compose.edge.yml"
t "_remote.sh deploy: docker/traefik — типовий compose і хости стенда" 0 env SITE_RUNTIME=docker SITE_CRON=0 SITE_HOST=alpha.stand.example.net bash bin/site.d/_remote.sh deploy alpha /tmp/nonexistent/site-alpha t1
has "docker-compose.traefik.yml"; has "app:html:strip-static public/themes"
has "build --pull"; hasnt "up -d --build"
t "_remote.sh deploy: fastpanel — статика теми абсолютним шляхом релізу" 0 env SITE_RUNTIME=fastpanel SITE_CRON=0 bash bin/site.d/_remote.sh deploy client /tmp/nonexistent/site-client t1
has "app:html:strip-static /tmp/nonexistent/site-client/releases/t1/public/themes"
t "_remote.sh deploy: SITE_COMPOSE_FILE замість типового" 0 env SITE_RUNTIME=docker SITE_CRON=0 SITE_COMPOSE_FILE=/opt/stand/compose/beta.yml bash bin/site.d/_remote.sh deploy beta /tmp/nonexistent/site-beta t1
has "/opt/stand/compose/beta.yml"
t "deploy beta (local, docker, server.compose з реєстру)" 0 bin/site deploy beta HEAD --pack "$bad/pack-beta"
has "/opt/stand/compose/beta.yml"
t "_remote.sh: proxy edge на fastpanel — відмова" '!0' env SITE_RUNTIME=fastpanel SITE_PROXY=edge bash bin/site.d/_remote.sh doctor edgedemo /tmp/x/site-edgedemo
t "doctor edgedemo (ssh, dry-run)" 0 bin/site doctor edgedemo
has "docker"
t "rollback client" 0 bin/site rollback client
t "cutover client" 0 bin/site cutover client
t "cutover --undo client" 0 bin/site cutover client --undo
t "cutover на docker — відмова" '!0' bin/site cutover demo
t "backup client" 0 bin/site backup client
t "backup --all" 0 bin/site backup --all
t "cron бекапу: від користувача сайту, не root (tests/site/cron.sh)" 0 bash tests/site/cron.sh
t "restore client (файл)" 0 bin/site restore client tests/site/sites.yaml --yes
has "[dry-run] ssh client.example.com restore"
t "restore без архіву" '!0' bin/site restore client
t "archive client без backup_target — відмова" '!0' bin/site archive client
t "archive client із SITE_NO_COPY" 0 env SITE_NO_COPY=1 bin/site archive client
t "doctor --all" 0 bin/site doctor --all
has "[SKIP] стара схема"
t "doctor --all --notify (без каналу)" 0 bin/site doctor --all --notify
t "sync demo (dry-run, фікстурний пак)" 0 bin/site sync demo --notify
has "→ deploy"; has "[dry-run] notify"
t "sync old (стара схема) — пропуск без помилки" 0 bin/site sync old
has "стара схема"
t "sync без ключів" '!0' bin/site sync

# Запобіжники старої схеми
t "deploy old (стара схема)" '!0' bin/site deploy old
has "стара схема"
t "backup old" '!0' bin/site backup old
t "rollback old" '!0' bin/site rollback old
t "_remote.sh: шлях не */site-<key>" '!0' env SITE_RUNTIME=fastpanel bash bin/site.d/_remote.sh doctor old /opt/x/old-app

# new: сухий прогін і справжнє створення в тимчасовій теці
t "new (dry-run)" 0 bin/site new demo3 demo3.example.com --dir="$bad/site-demo3"
t "new: ключ уже в реєстрі — відмова" '!0' bin/site new demo demo.example.com --dir="$bad/site-demo"
newdir="$(mktemp -d)/site-demo2"
t "new demo2 (справжній, без github)" 0 env DRY_RUN=0 bin/site new demo2 demo2.example.com --name=Demo --scheme=flat --dir="$newdir"
has "пак створено"; has "key: demo2"
t "new: пак проходить validate" 0 bin/site validate "$newdir"
t "new: ключ теми підставлено" 0 grep -q 'key: demo2' "$newdir/config/parameters.yaml"
t "new: схема flat" 0 grep -q 'app.catalog.url_scheme: flat' "$newdir/config/parameters.yaml"
# Своя тема в паку (bin/site theme)
t "theme list" 0 bin/site theme list
has "services/home.html.twig"; has "services/partials/_lead_form.html.twig"
t "theme new (заготовки base+home, theme.css)" 0 env DRY_RUN=0 bin/site theme new "$newdir"
has "templates/services/base.html.twig"; has "theme.css"
t "theme new: заготовка успадковує @engine" 0 grep -q "extends '@engine/services/home.html.twig'" "$newdir/templates/services/home.html.twig"
t "theme new: блок body у заготовці" 0 grep -q "{% block body %}" "$newdir/templates/services/home.html.twig"
t "theme new --copy partial" 0 env DRY_RUN=0 bin/site theme new "$newdir" --copy services/partials/_lead_form.html.twig
t "theme new: копія містить форму" 0 grep -q "data-lead-form" "$newdir/templates/services/partials/_lead_form.html.twig"
t "theme new: адмінку перекрити не можна" '!0' env DRY_RUN=0 bin/site theme new "$newdir" admin/dashboard.html.twig
t "theme new: пак із темою проходить validate" 0 bin/site validate "$newdir"
t "theme diff (engine: main)" 0 bin/site theme diff "$newdir"
has "перекрито 3"
rm -rf "$(dirname "$newdir")"

echo "== site-ops: ok $pass, fail $fail"
[ "$fail" = 0 ]
