#!/usr/bin/env python3
# SPDX-License-Identifier: Apache-2.0
# Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.
"""Перевірка реєстру sites.yaml і паку сайту (bin/site validate). Лише python3 + PyYAML.

  _validate.py registry <sites.yaml>
  _validate.py pack <тека рушія> <тека паку> <sites.yaml> [<key>]
  _validate.py extension <composer.lock рушія> <тека розширення> <ім'я> <клас бандла>   (bin/site deploy, код уже взято;
      успіх — JSON {"psr4": …} у stdout)

Правила: docs/site-pack.md. Секретів ні в реєстрі, ні в паку бути не може — тут це перевіряється грубо (назви файлів,
шаблони DSN/токенів), тонке — guard у CI рушія.
"""
import json
import os
import re
import sys

import yaml

KEY_RE = re.compile(r"^[a-z0-9][a-z0-9-]{0,30}$")
HOST_RE = re.compile(r"^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$")
SECRET_FILE_RE = re.compile(r"(^|/)(\.env(\..*)?|.*\.sql(\.gz)?|.*\.pem|id_rsa.*|id_ed25519.*|.*\.p12|\.secrets.*)$")
SECRET_TEXT_RE = re.compile(r"mysql://[^:/\s]+:[^@/\s]{6,}@|(PIPEDRIVE_API_TOKEN|STUDIO_API_TOKEN|APP_SECRET|GOOGLE_CLIENT_SECRET|CLOUDFLARE_DNS_TOKEN)\s*[:=]\s*['\"]?[A-Za-z0-9_-]{12,}")
TEXT_EXT = {".yaml", ".yml", ".md", ".json", ".txt", ".css", ".twig", ".html", ".svg", ".csv"}
# корінь сайту з паку (public/ → public/ релізу): лише статика; теки, якими керує рушій чи deploy, не перекриваються
PUBLIC_EXT = {".css", ".js", ".mjs", ".map", ".txt", ".xml", ".json", ".webmanifest", ".png", ".jpg", ".jpeg", ".gif", ".webp",
              ".avif", ".svg", ".ico", ".woff", ".woff2", ".ttf", ".otf", ".pdf"}
PUBLIC_RESERVED = ("themes", "media", "theme-live", "bundles", "build")
MAX_PACK_MB = 30
# розширення паку (site.yaml extensions): ім'я, джерело, ref (тег версії чи повний sha, не гілка), клас бандла
EXT_KEYS = {"name", "repo", "ref", "bundle"}
EXT_NAME_RE = re.compile(r"^[a-z][a-z0-9-]{0,39}$")  # з літери: суто числове ім'я PHP зробив би цілим ключем
EXT_REPO_RE = re.compile(r"^(?:[\w.-]+/[\w.-]+|/\S+|\.\.?/\S*)$")
EXT_REF_RE = re.compile(r"^(?:[0-9a-f]{40}|v?\d+(?:\.\d+){0,3}(?:[-+][0-9A-Za-z][0-9A-Za-z.-]*)?)$")
PHP_CLASS_RE = re.compile(r"^[A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)+$")
# простори імен рушія: розширення їх не перекриває (класи рушія вантажить composer раніше, але нові класи туди — ні)
ENGINE_NS = ("App\\", "DoctrineMigrations\\")
MAX_FILE_MB = 5

errors = []
warnings = []


def err(msg):
    errors.append(msg)


def warn(msg):
    warnings.append(msg)


def load(path):
    with open(path, encoding="utf-8") as f:
        return yaml.safe_load(f)


def registry_items(data):
    sites = data.get("sites", data) if isinstance(data, dict) else data
    if isinstance(sites, dict):
        return [{"key": k, **(v or {})} for k, v in sites.items()]
    return [s for s in (sites or []) if isinstance(s, dict)]


def check_registry(path):
    try:
        data = load(path)
    except Exception as e:  # noqa: BLE001
        err(f"реєстр {path}: не читається ({e})")
        return []
    if not isinstance(data, dict) or data.get("version") != 1:
        err(f"реєстр {path}: очікується version: 1")
    items = registry_items(data)
    seen = set()
    for s in items:
        key = str(s.get("key", ""))
        where = f"реєстр: {key or '<без key>'}"
        if not KEY_RE.match(key):
            err(f"{where}: некоректний key")
        if key in seen:
            err(f"{where}: ключ повторюється")
        seen.add(key)
        srv = s.get("server") or {}
        for f in ("host", "path"):
            if not srv.get(f):
                err(f"{where}: нема server.{f}")
        runtime = srv.get("runtime", "fastpanel")
        if runtime not in ("fastpanel", "docker"):
            err(f"{where}: server.runtime має бути fastpanel|docker")
        proxy = srv.get("proxy")
        if proxy is not None and (runtime != "docker" or proxy not in ("traefik", "edge")):
            err(f"{where}: server.proxy — лише для runtime docker: traefik (стенд) | edge (прод за зовнішнім nginx)")
        compose = srv.get("compose")
        if compose is not None and (runtime != "docker" or not isinstance(compose, str) or not compose.strip()):
            err(f"{where}: server.compose — лише для runtime docker: ім'я compose-файлу в релізі або абсолютний шлях на сервері")
        if runtime == "docker" and proxy == "edge" and not srv.get("user"):
            warn(f"{where}: docker/edge без server.user — shared/.env.local (600) лишиться root-овим, а php у контейнері — www-data")
        path_ = str(srv.get("path", ""))
        if path_ and not path_.endswith(f"/site-{key}"):
            warn(f"{where}: server.path не за схемою …/site-{key} — bin/site такий сайт не обслуговує (стара схема)")
        if runtime == "fastpanel" and path_.endswith(f"/site-{key}") and not srv.get("docroot"):
            warn(f"{where}: fastpanel без server.docroot — doctor не перевірить, куди дивиться панель")
        dom = s.get("domains") or {}
        for f in ("site", "admin"):
            v = dom.get(f)
            if not v or not HOST_RE.match(str(v)):
                err(f"{where}: domains.{f} — ім'я хоста малими літерами")
        if dom.get("site") and dom.get("site") == dom.get("admin"):
            err(f"{where}: сайт і адмінка мають бути різними хостами")
        # інші домени міст (місто на окремому домені, ServiceCity.host): smoke, http-перевірка і TLS у doctor
        extra = dom.get("extra")
        if extra is not None:
            if not isinstance(extra, list) or not all(isinstance(x, str) and HOST_RE.match(x) for x in extra):
                err(f"{where}: domains.extra — список імен хостів малими літерами")
            elif len(set(extra)) != len(extra) or set(extra) & {dom.get("site"), dom.get("admin")}:
                err(f"{where}: domains.extra — без повторів і без domains.site/domains.admin")
        locs = s.get("locales")
        if not isinstance(locs, list) or not locs or not all(re.match(r"^[a-z]{2}$", str(x)) for x in locs):
            err(f"{where}: locales — список кодів мов (uk, ru)")
        if not s.get("engine"):
            err(f"{where}: нема engine (тег або sha рушія)")
        if s.get("status", "active") not in ("active", "archived", "handed-over"):
            err(f"{where}: status має бути active|archived|handed-over")
        if "support" in s and not isinstance(s.get("support"), bool):
            err(f"{where}: support — true|false")
        if "auto_update" in s and not isinstance(s.get("auto_update"), bool):
            err(f"{where}: auto_update — true|false")
        if s.get("repo") and not re.match(r"^[\w.-]+/[\w.-]+$", str(s["repo"])):
            err(f"{where}: repo — owner/name")
        txt = yaml.safe_dump(s, allow_unicode=True)
        if SECRET_TEXT_RE.search(txt):
            err(f"{where}: схоже на секрет у реєстрі (DSN/токен) — секрети лише на сервері")
    return items


def engine_params(engine_dir):
    """Відомі рушію параметри app.* і env(...) з config/services.yaml; ключі теми — з SiteTheme::DEFAULTS."""
    params = {}
    try:
        data = load(os.path.join(engine_dir, "config/services.yaml")) or {}
        params = {k: v for k, v in (data.get("parameters") or {}).items() if k.startswith("app.") or k.startswith("env(")}
    except Exception as e:  # noqa: BLE001
        warn(f"рушій: config/services.yaml не прочитано ({e}) — перевірку параметрів пропущено")
    theme_keys, color_keys = set(), set()
    try:
        src = open(os.path.join(engine_dir, "src/ServiceSite/SiteTheme.php"), encoding="utf-8").read()
        m = re.search(r"DEFAULTS\s*=\s*\[(.*?)\n\s*\];", src, re.S)
        if m:
            body = m.group(1)
            cm = re.search(r"'colors'\s*=>\s*\[(.*?)\n\s*\],", body, re.S)
            if cm:
                color_keys = set(re.findall(r"'([a-z0-9_]+)'\s*=>", cm.group(1)))
                body = body.replace(cm.group(0), "'colors' => [],")
            theme_keys = set(re.findall(r"'([a-z0-9_]+)'\s*=>", body))
    except OSError:
        warn("рушій: src/ServiceSite/SiteTheme.php не прочитано — перевірку теми пропущено")
    return params, theme_keys, color_keys


# Перші сегменти фіксованих маршрутів сайту — як CatalogUrls::RESERVED_SEGMENTS (src/ServiceSite/CatalogUrls.php)
RESERVED_SEGMENTS = {"__lead", "__visit", 
    "services", "districts", "blog", "news", "about", "contacts", "faq", "reviews", "privacy-policy",
    "terms-of-service", "thank-you", "calculator-cleaning", "calculator", "lead", "application", "sitemap.xml", "sitemap-", "robots.txt", "favicon.ico",
    "ru", "uk", "api", "admin", "account", "connect", "login", "logout", "media", "theme-live", "bundles", "_",
}


def entity_pages_errors(pp, pack_dir):
    pages = pp.get("app.entity_pages")
    if pages in (None, {}, []):
        return []
    if not isinstance(pages, dict):
        return ["app.entity_pages — мапа {work: <префікс>, member: <префікс>}"]
    taken = {s: "маршрут сайту" for s in RESERVED_SEGMENTS}
    locs = pp.get("app.locales")
    for loc in (locs if isinstance(locs, list) else []):
        taken[str(loc)] = "мова"
    if isinstance(pp.get("app.blog_prefix"), str):
        taken[pp["app.blog_prefix"]] = "app.blog_prefix"
    sections = pp.get("app.post_sections")
    for k, sec in (sections.items() if isinstance(sections, dict) else []):
        prefix = sec.get("prefix", k) if isinstance(sec, dict) else sec
        taken[str(prefix)] = "розділ статей"
    calc = pp.get("app.calculator.path")
    if isinstance(calc, dict) and isinstance(calc.get("uk"), str) and calc["uk"].strip("/"):
        taken[calc["uk"].strip("/").split("/")[0]] = "калькулятор"
    # сторінка зі слагом-префіксом (/case/) — це список, з /case/<слаг>/ вона не конфліктує. А от у схемі root розділ
    # послуг живе на /<слаг>/<послуга>/ — ті самі два сегменти
    seed_path = os.path.join(pack_dir, "content/seed.yaml")
    if pp.get("app.catalog.url_scheme") == "root" and os.path.isfile(seed_path):
        try:
            seed = load(seed_path) or {}
        except Exception:  # noqa: BLE001
            seed = {}
        for row in (seed.get("categories") if isinstance(seed, dict) else None) or []:
            if isinstance(row, dict):
                for f in ("slug", "slug_uk", "slug_ru", "slug_en", "slug_es"):
                    if row.get(f):
                        taken.setdefault(str(row[f]), "слаг розділу послуг")
    errs, seen = [], {}
    for kind, prefix in pages.items():
        if kind not in ("work", "member"):
            errs.append(f"app.entity_pages: невідомий тип «{kind}» (є work, member)")
        elif not isinstance(prefix, str) or not re.fullmatch(r"[a-z0-9]+(?:-[a-z0-9]+)*", prefix):
            errs.append(f"app.entity_pages.{kind} — сегмент [a-z0-9-] (case, master…), отримано {prefix!r}")
        elif prefix in taken:
            errs.append(f"app.entity_pages.{kind} '{prefix}' — адреса вже зайнята ({taken[prefix]})")
        elif prefix in seen:
            errs.append(f"app.entity_pages: префікс '{prefix}' у {seen[prefix]} і {kind} — мають бути різні")
        else:
            seen[prefix] = kind
    return errs


def check_pack(engine_dir, pack_dir, reg_path, key=None):
    where = f"пак {pack_dir}"
    if not os.path.isdir(pack_dir):
        err(f"{where}: теки нема")
        return
    for f in ("site.yaml", "config/parameters.yaml", "README.md"):
        if not os.path.isfile(os.path.join(pack_dir, f)):
            err(f"{where}: нема {f}")
    meta = {}
    try:
        meta = load(os.path.join(pack_dir, "site.yaml")) or {}
    except Exception as e:  # noqa: BLE001
        err(f"{where}: site.yaml не читається ({e})")
    pkey = str(meta.get("key", ""))
    if not KEY_RE.match(pkey):
        err(f"{where}: site.yaml key некоректний")
    if key and pkey != key:
        err(f"{where}: site.yaml key='{pkey}', а в реєстрі '{key}'")
    if meta.get("format") != 1:
        err(f"{where}: site.yaml format має бути 1")
    dom = meta.get("domains") or {}
    for f in ("site", "admin"):
        if not dom.get(f) or not HOST_RE.match(str(dom[f])):
            err(f"{where}: site.yaml domains.{f} — ім'я хоста")
    if key:
        try:
            reg = next((s for s in registry_items(load(reg_path)) if str(s.get("key")) == key), None)
        except Exception:  # noqa: BLE001
            reg = None
        if reg:
            rdom = reg.get("domains") or {}
            for f in ("site", "admin"):
                if dom.get(f) and rdom.get(f) and dom[f] != rdom[f]:
                    warn(f"{where}: domains.{f} у паку '{dom[f]}' ≠ реєстр '{rdom[f]}' (стенд? хости живуть у БД, це лише довідка)")
    # параметри
    params, theme_keys, color_keys = engine_params(engine_dir)
    try:
        pdata = load(os.path.join(pack_dir, "config/parameters.yaml")) or {}
    except Exception as e:  # noqa: BLE001
        err(f"{where}: config/parameters.yaml не читається ({e})")
        pdata = {}
    pp = pdata.get("parameters") if isinstance(pdata, dict) else None
    if not isinstance(pp, dict):
        err(f"{where}: config/parameters.yaml — очікується ключ parameters:")
        pp = {}
    for k in set(pdata or {}) - {"parameters"}:
        err(f"{where}: config/parameters.yaml — зайвий верхній ключ '{k}' (лише parameters:)")
    for k, v in pp.items():
        if params and k not in params:
            err(f"{where}: невідомий рушію параметр '{k}' (дефолти — config/services.yaml)")
        if k.startswith("env(") and re.search(r"TOKEN|SECRET|PASSWORD|DSN|DATABASE|WEBHOOK", k):
            err(f"{where}: '{k}' — секрет у паку заборонено")
    scheme = pp.get("app.catalog.url_scheme")
    if scheme is not None and scheme not in ("flat", "nested", "root", "slug"):
        err(f"{where}: app.catalog.url_scheme має бути flat|nested|root|slug")
    if "app.pages" in pp and not isinstance(pp.get("app.pages"), bool):
        err(f"{where}: app.pages — true|false")
    if "app.schema_country" in pp and not re.fullmatch(r"[A-Z]{2}", str(pp.get("app.schema_country"))):
        err(f"{where}: app.schema_country — код країни ISO 3166-1, дві великі літери (UA, US)")
    if "app.currency" in pp and not re.fullmatch(r"[A-Z]{3}", str(pp.get("app.currency"))):
        err(f"{where}: app.currency — код валюти ISO 4217, три великі літери (UAH, USD)")
    if "app.ru_mode" in pp and pp.get("app.ru_mode") not in ("full", "noindex", "off"):
        err(f"{where}: app.ru_mode має бути full|noindex|off")
    blog = pp.get("app.blog_prefix")
    if blog is not None:
        # дзеркало перевірки в src/Kernel.php::configureRoutes і CatalogUrls::RESERVED_SEGMENTS
        if not isinstance(blog, str) or not re.fullmatch(r"[a-z0-9-]+", blog):
            err(f"{where}: app.blog_prefix — сегмент [a-z0-9-] (blog, news…), отримано {blog!r}")
        elif blog in RESERVED_SEGMENTS - {"blog", "news"}:
            err(f"{where}: app.blog_prefix '{blog}' — зарезервований сегмент іншого розділу сайту")
    # розділи статей (дзеркало App\ServiceSite\PostSections::validate): ключ => {prefix}, префікси різні й не зайняті
    sections = pp.get("app.post_sections")
    sdefault = pp.get("app.post_section_default")
    if sections not in (None, {}, []):
        if not isinstance(sections, dict):
            err(f"{where}: app.post_sections — мапа {{<ключ>: {{prefix: <сегмент>}}}}")
        else:
            locs = pp.get("app.locales") or ["uk", "ru"]
            calc = pp.get("app.calculator.path")
            calc_seg = [str(calc["uk"]).strip("/").split("/")[0]] if isinstance(calc, dict) and isinstance(calc.get("uk"), str) and calc["uk"].strip("/") else []
            taken = (RESERVED_SEGMENTS - {"blog", "news"}) | set(map(str, locs if isinstance(locs, list) else [])) | set(calc_seg)
            seen = {}
            for key, sec in sections.items():
                key = str(key)
                if not re.fullmatch(r"[a-z][a-z0-9-]{0,31}", key):
                    err(f"{where}: app.post_sections: ключ «{key}» — латинська мала літера, далі [a-z0-9-], до 32 символів")
                    continue
                prefix = sec.get("prefix", key) if isinstance(sec, dict) else sec
                if not isinstance(prefix, str) or not re.fullmatch(r"[a-z0-9-]+", prefix):
                    err(f"{where}: app.post_sections.{key}.prefix — сегмент [a-z0-9-] (news, blog…), отримано {prefix!r}")
                elif prefix in taken:
                    err(f"{where}: app.post_sections.{key}.prefix '{prefix}' — зарезервований сегмент іншого розділу сайту чи мови")
                elif prefix in seen:
                    err(f"{where}: app.post_sections: префікс '{prefix}' у розділів {seen[prefix]} і {key} — префікси мають бути різні")
                else:
                    seen[prefix] = key
            if sdefault not in (None, "") and str(sdefault) not in map(str, sections.keys()):
                err(f"{where}: app.post_section_default '{sdefault}' — нема такого ключа в app.post_sections")
            dkey = str(sdefault) if sdefault not in (None, "") and str(sdefault) in map(str, sections.keys()) else str(next(iter(sections)))
            dsec = sections.get(dkey) if dkey in sections else None
            dprefix = dsec.get("prefix", dkey) if isinstance(dsec, dict) else (dsec if isinstance(dsec, str) else dkey)
            if blog is not None and blog != dprefix:
                warn(f"{where}: app.blog_prefix '{blog}' ігнорується: задано app.post_sections (типовий розділ {dkey} — /{dprefix}/); прибери app.blog_prefix")
    elif sdefault not in (None, ""):
        err(f"{where}: app.post_section_default '{sdefault}' без app.post_sections — нема такого розділу")
    # сторінки записів (дзеркало App\ServiceSite\EntityPages): тип => префікс; хибне рушій мовчки ігнорує, тому ловимо тут
    for e in entity_pages_errors(pp, pack_dir):
        err(f"{where}: {e}")
    # калькулятор (дзеркало App\ServiceSite\CalculatorRoutes::normalizePath і CalculatorAvailability::MODES)
    mode = pp.get("app.calculator.mode")
    if mode is not None and mode not in ("auto", "area", "pricelist", "off"):
        err(f"{where}: app.calculator.mode має бути auto|area|pricelist|off")
    cpath = pp.get("app.calculator.path")
    if cpath not in (None, {}, "", []):
        if not isinstance(cpath, dict) or not isinstance(cpath.get("uk"), str) or not isinstance(cpath.get("ru"), str):
            err(f"{where}: app.calculator.path — мапа {{uk: '/…/', ru: '/ru/…/'}} або порожньо")
        else:
            if not re.fullmatch(r"(/[a-z0-9-]+)+/", cpath["uk"]):
                err(f"{where}: app.calculator.path.uk — шлях із сегментів [a-z0-9-] зі слешем на кінці, отримано {cpath['uk']!r}")
            if not re.fullmatch(r"/ru(/[a-z0-9-]+)+/", cpath["ru"]):
                err(f"{where}: app.calculator.path.ru — шлях /ru/…/ із сегментів [a-z0-9-], отримано {cpath['ru']!r}")
    # поля заявки: app.lead_fields (#3) і app.lead.extra_fields (#80) разом можна, той самий ключ в обох — ні
    # (дзеркало перевірки в App\ServiceSite\LeadFields::__construct)
    lf, xf = pp.get("app.lead_fields"), pp.get("app.lead.extra_fields")
    if isinstance(lf, list) and isinstance(xf, list):
        lkeys = {str(f.get("key", "")) for f in lf if isinstance(f, dict)}
        xkeys = {str(f.get("key", "")) if isinstance(f, dict) else str(f) for f in xf}
        for k in sorted((lkeys & xkeys) - {""}):
            err(f"{where}: ключ «{k}» є і в app.lead_fields, і в app.lead.extra_fields — одне поле має бути в одному з двох списків")
        if lkeys and "details" in xkeys:
            err(f"{where}: app.lead.extra_fields: ключ «details» зайнятий полями заявки app.lead_fields (details[<key>])")
    crm = pp.get("app.crm")
    if crm is not None:
        if not isinstance(crm, dict):
            err(f"{where}: app.crm — мапа {{system: …}}")
        else:
            if str(crm.get("system", "auto")) not in ("auto", "none", "pipedrive", "bitrix24", "telegram"):
                err(f"{where}: app.crm.system має бути auto|none|pipedrive|bitrix24|telegram")
            if re.search(r"/rest/\d+/[A-Za-z0-9]{6,}", json.dumps(crm, ensure_ascii=False)):
                err(f"{where}: app.crm — схоже на адресу вебхука Bitrix24 з токеном; це секрет, лише BITRIX24_WEBHOOK_URL у .env.local")
    theme = pp.get("app.theme") or {}
    if not isinstance(theme, dict):
        err(f"{where}: app.theme — мапа")
        theme = {}
    if theme_keys:
        for k in theme:
            if k not in theme_keys:
                err(f"{where}: app.theme.{k} — невідомий ключ теми (SiteTheme::DEFAULTS)")
        for k in (theme.get("colors") or {}):
            if color_keys and k not in color_keys:
                err(f"{where}: app.theme.colors.{k} — невідомий колір")
    if theme.get("key") and theme["key"] != pkey:
        err(f"{where}: app.theme.key='{theme['key']}' ≠ key паку '{pkey}'")
    for k, v in (theme.get("colors") or {}).items():
        if not re.match(r"^#[0-9a-fA-F]{6}$", str(v)):
            err(f"{where}: app.theme.colors.{k}='{v}' — очікується #rrggbb")
    if not theme.get("logo"):
        warn(f"{where}: app.theme.logo порожній — у шапці кожного сайту має бути логотип (правило власника 09.10.2026); додайте themes/<key>/logo.svg")
    for k in ("logo", "favicon_ico", "favicon_png", "apple_touch_icon", "hero_image", "og_image", "stylesheet"):
        v = theme.get(k)
        if v:
            if str(v).startswith("/"):
                err(f"{where}: app.theme.{k} — шлях від public/ без початкового слеша")
            elif not os.path.isfile(os.path.join(pack_dir, str(v))):
                err(f"{where}: app.theme.{k}='{v}' — файлу нема в паку")
    if theme.get("hero_srcset"):
        for part in str(theme["hero_srcset"]).split(","):
            p = part.strip().split(" ")[0]
            if p.startswith("/themes/") and not os.path.isfile(os.path.join(pack_dir, p.lstrip("/"))):
                err(f"{where}: hero_srcset '{p}' — файлу нема в паку")
    # переклади
    tdir = os.path.join(pack_dir, "translations")
    if os.path.isdir(tdir):
        for f in sorted(os.listdir(tdir)):
            if not f.endswith(".yaml"):
                continue
            if not re.match(r"^servicesite\.[a-z]{2}\.yaml$", f):
                err(f"{where}: translations/{f} — очікується servicesite.<мова>.yaml")
            try:
                load(os.path.join(tdir, f))
            except Exception as e:  # noqa: BLE001
                err(f"{where}: translations/{f} не читається ({e})")
    # свій дизайн: templates/ паку → templates/site/ рушія. Лише публічні шаблони (services/, partials/) і лише *.twig:
    # адмінку (admin/, bundles/, security/) пак не перекриває. Файл без відповідника в рушії — попередження (новий partial
    # паку — норма, але одрук у назві тихо нічого б не перекривав).
    tpl = os.path.join(pack_dir, "templates")
    if os.path.isdir(tpl):
        for dp, _dirs, files in os.walk(tpl):
            for f in files:
                rel = os.path.relpath(os.path.join(dp, f), tpl).replace(os.sep, "/")
                if rel in ("README.md", ".gitkeep"):
                    continue
                if not f.endswith(".twig"):
                    err(f"{where}: templates/{rel} — у шаблонах паку лише *.twig")
                elif not (rel.startswith("services/") or rel.startswith("partials/")):
                    err(f"{where}: templates/{rel} — пак перекриває лише services/ і partials/ (не адмінку)")
                elif engine_dir and not os.path.isfile(os.path.join(engine_dir, "templates", rel)):
                    warn(f"{where}: templates/{rel} — у рушії такого шаблону нема (новий partial паку або одрук у назві)")
    # корінь сайту: public/ паку → public/ релізу поруч з index.php (/assets/*, llms.txt, іконки; 02.12.2026).
    # nginx віддає файл раніше за PHP, тож файл рушія (index.php, assets/admin-*.js) чи тека рушія/deploy під ним — відмова;
    # лише статика з білого списку розширень (не .php, не .html — сторінки рендерить рушій), без прихованих файлів.
    pub = os.path.join(pack_dir, "public")
    if os.path.isdir(pub):
        for dp, _dirs, files in os.walk(pub):
            for f in files:
                rel = os.path.relpath(os.path.join(dp, f), pub).replace(os.sep, "/")
                parts = rel.split("/")
                if any(x.startswith(".") for x in parts):
                    err(f"{where}: public/{rel} — прихований файл чи тека в корені сайту заборонені")
                elif rel == "robots.txt" or re.fullmatch(r"sitemap[^/]*\.xml", rel):
                    err(f"{where}: public/{rel} — robots.txt і карту сайту віддає рушій (noindex міста → Disallow, адреси з БД)")
                elif parts[0] in PUBLIC_RESERVED and len(parts) > 1:
                    err(f"{where}: public/{rel} — тека /{parts[0]}/ належить рушію чи deploy (тема — themes/<key>/ паку)")
                elif os.path.splitext(f)[1].lower() not in PUBLIC_EXT:
                    err(f"{where}: public/{rel} — у корені сайту лише статика ({', '.join(sorted(PUBLIC_EXT))})")
                elif engine_dir and os.path.exists(os.path.join(engine_dir, "public", rel)):
                    err(f"{where}: public/{rel} — перекрив би файл рушія")
    # static_immutable (site.yaml): префікси адрес, де статика з public/ паку кешується на рік і без ?v= (nginx рушія, deploy)
    si = meta.get("static_immutable")
    if si is not None:
        if not isinstance(si, list) or not si:
            err(f"{where}: site.yaml static_immutable — непорожній список префіксів, напр. ['/assets/']")
        else:
            for p in si:
                p = str(p)
                if not re.fullmatch(r"/(?:[A-Za-z0-9_-][A-Za-z0-9._-]*/)+", p):
                    err(f"{where}: site.yaml static_immutable: '{p}' — префікс теки від кореня, зі слешем у кінці (/assets/)")
                elif p.split("/")[1] in PUBLIC_RESERVED:
                    err(f"{where}: site.yaml static_immutable: '{p}' — тека /{p.split('/')[1]}/ належить рушію чи deploy")
    check_extensions(where, pack_dir, meta)
    # файли: секрети, розміри
    total = 0
    for dp, dirs, files in os.walk(pack_dir):
        # local/ у корені паку — git-ignored робочі файли (дамп Joomla для app:joomla:import), у реліз не йдуть
        dirs[:] = [d for d in dirs if d != ".git" and not (dp == pack_dir and d == "local")]
        # symlink будь-де в паку (файл, тека, битий) — відмова: deploy робить `cat $pack/config/parameters.yaml` і cp -a теми/шаблонів
        # у реліз від root на сервері; config/parameters.yaml -> /root/.ssh/id_ed25519 чи /etc/shadow віддав би вміст файла будь-кому
        # з push у репо паку (рев'ю 27.11.2026). os.walk лінки не розкриває, але лістить — перевіряємо lstat'ом, не читаючи ціль.
        for d in dirs:
            if os.path.islink(os.path.join(dp, d)):
                err(f"{where}: {os.path.relpath(os.path.join(dp, d), pack_dir).replace(os.sep, '/')} — символьне посилання (тека) в паку заборонено")
        for f in files:
            p = os.path.join(dp, f)
            rel = os.path.relpath(p, pack_dir).replace(os.sep, "/")
            if os.path.islink(p):
                err(f"{where}: {rel} — символьне посилання в паку заборонено (читало б файли сервера при деплої)")
                continue
            if SECRET_FILE_RE.match(rel) or SECRET_FILE_RE.match("/" + rel):
                err(f"{where}: {rel} — файл секретів/дампів у паку заборонено")
            size = os.path.getsize(p)
            total += size
            if size > MAX_FILE_MB * 1024 * 1024:
                err(f"{where}: {rel} — більше {MAX_FILE_MB} МБ")
            if os.path.splitext(f)[1] in TEXT_EXT and size < 2 * 1024 * 1024:
                try:
                    txt = open(p, encoding="utf-8", errors="ignore").read()
                except OSError:
                    continue
                if SECRET_TEXT_RE.search(txt):
                    err(f"{where}: {rel} — схоже на секрет (DSN/токен)")
    if total > MAX_PACK_MB * 1024 * 1024:
        err(f"{where}: пак більше {MAX_PACK_MB} МБ ({total // 1024 // 1024} МБ)")
    if pkey and not os.path.isdir(os.path.join(pack_dir, "themes", pkey)):
        warn(f"{where}: нема themes/{pkey}/ — тема лише з параметрів")


def check_extensions(where, pack_dir, meta):
    """site.yaml extensions і config/extensions/<ім'я>.yaml паку (docs/site-pack.md, «Розширення»)."""
    ext = meta.get("extensions")
    names = set()
    if ext is not None:
        if not isinstance(ext, list):
            err(f"{where}: site.yaml extensions — список записів {{name, repo, ref, bundle}}")
            ext = []
        for i, e in enumerate(ext):
            w = f"{where}: site.yaml extensions[{i}]"
            if not isinstance(e, dict):
                err(f"{w} — запис {{name, repo, ref, bundle}}")
                continue
            for k in sorted(set(e) - EXT_KEYS):
                err(f"{w}: невідомий ключ '{k}' (лише name, repo, ref, bundle)")
            for k in sorted(EXT_KEYS - set(e)):
                err(f"{w}: нема {k}")
            name = str(e.get("name", ""))
            if "name" in e and not EXT_NAME_RE.match(name):
                err(f"{w}: name '{name}' — з латинської літери, далі a-z, 0-9, '-', до 40 символів")
            elif name in names:
                err(f"{w}: розширення '{name}' уже є — імена не повторюються")
            names.add(name)
            repo = str(e.get("repo", ""))
            if "repo" in e and not EXT_REPO_RE.match(repo):
                err(f"{w}: repo '{repo}' — owner/name на GitHub або шлях до теки репо (/…, ./…, ../…)")
            ref = str(e.get("ref", ""))
            if "ref" in e and not EXT_REF_RE.match(ref):
                err(f"{w}: ref '{ref}' — тег версії (v1.2.0) або повний sha коміту (40 hex); гілки (main…) заборонені: реліз має бути відтворюваним")
            bundle = str(e.get("bundle", ""))
            if "bundle" in e and not PHP_CLASS_RE.match(bundle):
                err(f"{where}: site.yaml extensions[{i}]: bundle '{bundle}' — повне ім'я класу з простором імен (Acme\\Reports\\ReportsBundle)")
            elif bundle.startswith(ENGINE_NS):
                err(f"{w}: bundle '{bundle}' — простір імен рушія; розширення живе у своєму")
    cdir = os.path.join(pack_dir, "config", "extensions")
    if os.path.isdir(cdir):
        for f in sorted(os.listdir(cdir)):
            rel = f"config/extensions/{f}"
            if not f.endswith(".yaml") or os.path.isdir(os.path.join(cdir, f)):
                err(f"{where}: {rel} — тут лише <ім'я розширення>.yaml")
                continue
            if f[:-5] not in names:
                err(f"{where}: {rel} — розширення '{f[:-5]}' нема в site.yaml extensions (конфіг без розширення)")
            try:
                load(os.path.join(cdir, f))
            except Exception as e:  # noqa: BLE001
                err(f"{where}: {rel} не читається ({e})")


# ---------- обмеження версій Composer (підмножина: ^ ~ * x.y.* >= <= > < != = діапазон «a - b», ||, AND пробілом чи комою) ----------
def _ver(v):
    """'v8.1.11' → ((8, 1, 11, 0, стабільна 1 | передреліз 0), кількість частин) або None (dev-гілка)."""
    v = str(v).strip()
    if v[:1] in "vV":
        v = v[1:]
    if v.startswith("dev-") or v.endswith("-dev"):
        return None
    m = re.match(r"^(\d+)(?:\.(\d+))?(?:\.(\d+))?(?:\.(\d+))?(?:[-+._]?([A-Za-z][0-9A-Za-z.-]*))?$", v)
    if not m:
        return None
    parts = [x for x in m.group(1, 2, 3, 4) if x is not None]
    nums = tuple(int(x) for x in parts) + (0,) * (4 - len(parts))
    pre = (m.group(5) or "").lower()
    stable = 1 if pre == "" or pre.startswith(("p", "pl", "patch")) else 0
    return nums + (stable,), len(parts)


def _bump(nums, n):
    """Межа зверху: n-та частина +1, решта нулі (передреліз 0 — найменша версія цього рівня)."""
    out = list(nums[:4])
    out[n - 1] += 1
    for i in range(n, 4):
        out[i] = 0
    return tuple(out) + (0,)


def _one(c, v):
    c = c.split("@")[0].strip()
    if c in ("", "*"):
        return True
    m = re.fullmatch(r"(>=|<=|!=|==|>|<|=|\^|~)?(.+)", c)
    op, rest = m.group(1) or "", m.group(2)
    if re.fullmatch(r"v?\d+(\.\d+)*\.[*xX]", rest) and op in ("", "="):
        parsed = _ver(re.sub(r"\.[*xX]$", "", rest))
        if not parsed:
            return False
        lo, n = parsed
        return lo[:4] + (0,) <= v < _bump(lo, n)
    parsed = _ver(rest)
    if not parsed:
        return False
    t, n = parsed
    if op == "^":
        k = next((i for i in range(n) if t[i] != 0), n - 1)
        return t <= v < _bump(t, k + 1)
    if op == "~":
        return t <= v < _bump(t, max(1, n - 1))
    return {">=": v >= t, "<=": v <= t, ">": v > t, "<": v < t, "!=": v != t}.get(op, v == t)


def satisfies(constraint, version):
    """Чи задовольняє версія з composer.lock обмеження з require (dev-версії — лише точний збіг рядка)."""
    parsed = _ver(version)
    if parsed is None:
        return str(constraint).strip() == str(version).strip()
    v = parsed[0]
    for alt in re.split(r"\s*\|\|?\s*", str(constraint).strip()):
        hy = re.fullmatch(r"(\S+)\s+-\s+(\S+)", alt)
        if hy:
            lo, hi = _ver(hy.group(1)), _ver(hy.group(2))
            if lo and hi and lo[0] <= v and (v <= hi[0] if hi[1] >= 3 else v < _bump(hi[0], hi[1])):
                return True
            continue
        alt = re.sub(r"(>=|<=|!=|==|>|<|=|\^|~)\s+", r"\1", alt)
        if all(_one(p, v) for p in re.split(r"\s*,\s*|\s+", alt) if p):
            return True
    return False


def _clause_iv(c):
    """Одне обмеження → інтервал (низ, включно, верх, включно); None — без межі; False — не розібрано."""
    c = c.split("@")[0].strip()
    if c in ("", "*"):
        return (None, True, None, True)
    m = re.fullmatch(r"(>=|<=|!=|==|>|<|=|\^|~)?(.+)", c)
    op, rest = m.group(1) or "", m.group(2)
    if re.fullmatch(r"v?\d+(\.\d+)*\.[*xX]", rest) and op in ("", "="):
        parsed = _ver(re.sub(r"\.[*xX]$", "", rest))
        return (parsed[0][:4] + (0,), True, _bump(parsed[0], parsed[1]), False) if parsed else False
    parsed = _ver(rest)
    if not parsed:
        return False
    t, n = parsed
    if op == "^":
        k = next((i for i in range(n) if t[i] != 0), n - 1)
        return (t, True, _bump(t, k + 1), False)
    if op == "~":
        return (t, True, _bump(t, max(1, n - 1)), False)
    return {">=": (t, True, None, True), ">": (t, False, None, True), "<=": (None, True, t, True), "<": (None, True, t, False),
            "!=": (None, True, None, True)}.get(op, (t, True, t, True))


def _isect(a, b):
    """Перетин двох інтервалів або None."""
    alo, alin, ahi, ahin = a
    blo, blin, bhi, bhin = b
    if alo is None or (blo is not None and (blo > alo or (blo == alo and not blin))):
        lo, lin = blo, blin
    else:
        lo, lin = alo, alin
    if ahi is None or (bhi is not None and (bhi < ahi or (bhi == ahi and not bhin))):
        hi, hin = bhi, bhin
    else:
        hi, hin = ahi, ahin
    if lo is not None and hi is not None and (lo > hi or (lo == hi and not (lin and hin))):
        return None
    return (lo, lin, hi, hin)


def _alternatives(constraint):
    """Обмеження Composer → список інтервалів (альтернативи ||); нерозібрані частини відкидаються."""
    out = []
    for alt in re.split(r"\s*\|\|?\s*", str(constraint).strip()):
        hy = re.fullmatch(r"(\S+)\s+-\s+(\S+)", alt)
        if hy:
            lo, hi = _ver(hy.group(1)), _ver(hy.group(2))
            if lo and hi:
                out.append((lo[0], True, hi[0], True) if hi[1] >= 3 else (lo[0], True, _bump(hi[0], hi[1]), False))
            continue
        alt = re.sub(r"(>=|<=|!=|==|>|<|=|\^|~)\s+", r"\1", alt)
        iv = (None, True, None, True)
        for part in [p for p in re.split(r"\s*,\s*|\s+", alt) if p]:
            c = _clause_iv(part)
            iv = _isect(iv, c) if c is not False and iv is not None else None
        if iv is not None:
            out.append(iv)
    return out


def overlaps(a, b):
    """Чи є версія, що задовольняє обидва обмеження (require розширення і provide/replace пакета з composer.lock)."""
    return any(_isect(x, y) is not None for x in _alternatives(a) for y in _alternatives(b))


def check_extension(lock_path, ext_dir, name, bundle):
    """Код розширення вже взято (bin/site deploy): require — у composer.lock рушія, бандл — за PSR-4 розширення."""
    where = f"розширення {name}"
    try:
        comp = json.load(open(os.path.join(ext_dir, "composer.json"), encoding="utf-8"))
    except Exception as e:  # noqa: BLE001
        err(f"{where}: composer.json не читається ({e})")
        return None
    try:
        lock = json.load(open(lock_path, encoding="utf-8"))
    except Exception as e:  # noqa: BLE001
        err(f"{where}: composer.lock рушія не читається ({e})")
        return None
    # пакет у lock: встановлена версія; provide/replace — обмеження, яке пакет-постачальник оголошує (self.version — його версія)
    have = {}
    for p in lock.get("packages") or []:
        have.setdefault(p["name"], []).append(("version", p.get("version", ""), p["name"]))
        for kind in ("replace", "provide"):
            for n, c in (p.get(kind) or {}).items():
                if c == "self.version":
                    have.setdefault(n, []).append(("version", p.get("version", ""), p["name"]))
                else:
                    have.setdefault(n, []).append((kind, str(c), p["name"]))
    for pkg, c in (comp.get("require") or {}).items():
        if pkg == "php" or pkg.startswith(("ext-", "lib-", "composer-")):
            continue
        if pkg not in have:
            err(f"{where}: пакета {pkg} ({c}) нема в composer.lock рушія — розширення не ставить своїх залежностей; додайте пакет у рушій або приберіть із require")
        elif not any(satisfies(c, v) if kind == "version" else overlaps(c, v) for kind, v, _ in have[pkg]):
            got = ", ".join(v if kind == "version" else f"{v} ({kind} від {src})" for kind, v, src in have[pkg])
            err(f"{where}: {pkg} {c} — у composer.lock рушія {got}")
    psr4 = (comp.get("autoload") or {}).get("psr-4") or {}
    if not isinstance(psr4, dict) or not psr4:
        err(f"{where}: composer.json — нема autoload.psr-4")
        return None
    norm = {}
    for prefix, dirs in psr4.items():
        dirs = [dirs] if isinstance(dirs, str) else list(dirs or [])
        if not prefix or not prefix.endswith("\\") or prefix.startswith(ENGINE_NS):
            err(f"{where}: autoload.psr-4 '{prefix}' — власний простір імен із «\\» у кінці, не рушія (App\\)")
        for d in dirs:
            if d.startswith("/") or ".." in d.split("/"):
                err(f"{where}: autoload.psr-4 '{prefix}' → '{d}' — тека всередині розширення")
        norm[prefix] = [d if d.endswith("/") or d == "" else d + "/" for d in dirs]
    found = False
    for prefix, dirs in sorted(norm.items(), key=lambda kv: -len(kv[0])):
        if not bundle.startswith(prefix):
            continue
        rel = bundle[len(prefix):].replace("\\", "/") + ".php"
        ns, short = bundle.rsplit("\\", 1)
        for d in dirs:
            f = os.path.join(ext_dir, d, rel)
            if not os.path.isfile(f):
                continue
            src = open(f, encoding="utf-8", errors="ignore").read()
            declared = re.search(r"^\s*namespace\s+([A-Za-z0-9_\\]+)\s*[;{]", src, re.M)
            if declared and declared.group(1).strip("\\") == ns and re.search(r"^\s*(?:(?:final|abstract|readonly)\s+)*class\s+" + re.escape(short) + r"\b", src, re.M):
                found = True
    if not found:
        err(f"{where}: клас бандла {bundle} не знайдено за PSR-4 розширення ({', '.join(f'{p} → {d}' for p, ds in norm.items() for d in ds)})")
    return {"psr4": norm}


def main():
    if len(sys.argv) < 3:
        print(__doc__)
        return 2
    mode = sys.argv[1]
    if mode == "registry":
        check_registry(sys.argv[2])
    elif mode == "extension":
        res = check_extension(*sys.argv[2:6])
        for e in errors:
            print(f"ПОМИЛКА: {e}", file=sys.stderr)
        if errors:
            return 1
        print(json.dumps(res, ensure_ascii=False))
        return 0
    elif mode == "pack":
        engine_dir, pack_dir, reg_path = sys.argv[2:5]
        key = sys.argv[5] if len(sys.argv) > 5 else None
        check_registry(reg_path)
        check_pack(engine_dir, pack_dir, reg_path, key)
    else:
        print(__doc__)
        return 2
    for w in warnings:
        print(f"!! {w}", file=sys.stderr)
    for e in errors:
        print(f"ПОМИЛКА: {e}", file=sys.stderr)
    if errors:
        return 1
    print(f"validate: OK ({mode})")
    return 0


if __name__ == "__main__":
    sys.exit(main())
