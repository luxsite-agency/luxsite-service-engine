#!/usr/bin/env bash
# shellcheck disable=SC2317,SC2329  # функції викликаються через trap і check "$@"
# Кеш статики в nginx рушія (docker/nginx/traefik.conf стенда, edge.conf проду): файл з public/ з ?v=<хеш> — Cache-Control
# «public, max-age=31536000, immutable» (адреса змінюється разом з файлом); без ?v= — без immutable (assets/admin-*.js рушія
# підключаються без версії). /media/ — як було. Справжній nginx:1.27-alpine. Запуск: bash tests/site/nginx-static.sh [conf].
set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1
conf="${1:-docker/nginx/traefik.conf}"
name="engine-static-test-$$"
root="$(mktemp -d)"
cleanup() { docker rm -f "$name" >/dev/null 2>&1; rm -rf "$root"; }
trap cleanup EXIT
mkdir -p "$root/public/assets" "$root/public/media" "$root/public/themes/t"
echo 'body{color:#123}' > "$root/public/assets/style.css"
echo 'console.log(1)' > "$root/public/themes/t/app.js"
head -c 2000 /dev/urandom > "$root/public/assets/og.png"
head -c 2000 /dev/urandom > "$root/public/media/photo.jpg"
echo 'User-agent: *' > "$root/public/robots.txt"
chmod -R a+rX "$root"

docker run -d --name "$name" --network none --add-host php:127.0.0.1 \
    -v "$PWD/$conf:/etc/nginx/conf.d/default.conf:ro" -v "$root/public:/app/public:ro" nginx:1.27-alpine >/dev/null || { echo "FAIL nginx не стартував"; exit 1; }
for _ in $(seq 1 20); do docker exec "$name" wget -q -O /dev/null http://127.0.0.1/robots.txt 2>/dev/null && break; sleep 0.3; done

fail=0
req() { HEAD="$(docker exec "$name" wget -q -S -O /dev/null "http://127.0.0.1$1" 2>&1)"; }
check() {
    local what="$1"; shift
    if "$@"; then echo "ok   $what"; else fail=$((fail + 1)); echo "FAIL $what"; printf '     | %s\n' "${HEAD//$'\n'/$'\n'     | }"; fi
}
immutable() { grep -qi '^ *Cache-Control: public, max-age=31536000, immutable' <<<"$HEAD"; }
not_immutable() { ! grep -qi '^ *Cache-Control:.*immutable' <<<"$HEAD"; }

for path in /assets/style.css /assets/og.png /themes/t/app.js; do
    req "$path?v=55ef5a73"
    check "$conf: $path?v= → immutable на рік" immutable
    req "$path"
    check "$conf: $path без ?v= → без immutable" not_immutable
done
req /robots.txt
check "$conf: /robots.txt з public/ віддається" grep -q ' 200 ' <<<"$HEAD"
req /media/photo.jpg
check "$conf: /media/ лишає Cache-Control public, immutable" grep -qi '^ *Cache-Control: public, immutable' <<<"$HEAD"

[ "$fail" = 0 ] && echo "nginx-static: OK" || echo "nginx-static: FAIL $fail"
exit "$fail"
