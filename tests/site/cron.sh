#!/usr/bin/env bash
# shellcheck disable=SC2016  # $1 у лапках — аргументи внутрішнього bash -c, не підстановка
# Тести нічного бекапу в cron: на fastpanel команду з теки сайту виконує користувач сайту, не root.
# Без сервера: crontab і sudo — заглушки в PATH, crontab лежить у файлі. Запуск: bash tests/site/cron.sh (кличе й run.sh).
set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1
pass=0 fail=0
ok() { # ok <опис> <умова: команда…>
    local name="$1"; shift
    if "$@"; then pass=$((pass + 1)); echo "ok   $name"
    else fail=$((fail + 1)); echo "FAIL $name"; sed 's/^/     | /' "$CRONTAB_FILE" 2>/dev/null; fi
}
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
export CRONTAB_FILE="$T/crontab" SUDO_LOG="$T/sudo.log" DRY_RUN=0
mkdir -p "$T/bin"
cat > "$T/bin/crontab" <<'STUB'
#!/bin/sh
if [ "$1" = -l ]; then [ -f "$CRONTAB_FILE" ] && cat "$CRONTAB_FILE"; else cat > "$CRONTAB_FILE.new" && mv "$CRONTAB_FILE.new" "$CRONTAB_FILE"; fi
STUB
cat > "$T/bin/sudo" <<'STUB'
#!/bin/sh
[ "$1" = -u ] || exit 9
echo "$2" >> "$SUDO_LOG"; shift 2
[ "$1" = -H ] && shift
exec "$@"
STUB
chmod +x "$T/bin/crontab" "$T/bin/sudo"
export PATH="$T/bin:$PATH"

R="$T/srv/site-client"; mkdir -p "$R/backups"
MARK="# bin/site backup site-client"
OLD_CMD="SITE_RUNTIME=fastpanel SITE_PROXY= SITE_USER=client_usr SITE_PHP=php $R/site-remote.sh backup client $R >> $R/backups/backup.log 2>&1"
# заглушка бекапу: пише, звідки й з яким оточенням її покликано
cat > "$R/site-remote.sh" <<'STUB'
#!/bin/sh
echo "run cwd=$(pwd) user=$SITE_USER runtime=$SITE_RUNTIME keep=${SITE_BACKUP_KEEP_DAYS:-} args=$*"
STUB
chmod +x "$R/site-remote.sh"
remote() { # remote <runtime> <SITE_USER> <функція> — функція _remote.sh без виконання дії
    env SITE_LIB_ONLY=1 SITE_RUNTIME="$1" SITE_USER="$2" SITE_PHP=php bash -c '. bin/site.d/_remote.sh doctor client "$1"; "$2"' _ "$R" "$3" >/dev/null 2>"$T/err"
}
lines() { grep -cE "$MARK( |\$)" "$CRONTAB_FILE"; }
line() { grep -E "$MARK( |\$)" "$CRONTAB_FILE"; }
is() { [ "$1" = "$2" ] || { echo "     | отримано «$1», очікувалось «$2»"; false; }; }
runs_as_cron() { : > "$SUDO_LOG"; rm -f "$R/backups/backup.log"; (cd "$T" && sh -c "$(line | cut -d' ' -f6-)"); }

# 1. порожній crontab → рядок від користувача сайту; команда справді йде через sudo -u, з /, лог пише теж користувач
rm -f "$CRONTAB_FILE"; remote fastpanel client_usr cron_on
ok "новий сайт: один рядок бекапу" is "$(lines)" 1
runs_as_cron
ok "новий сайт: бекап запускає користувач сайту" is "$(cat "$SUDO_LOG")" client_usr
ok "новий сайт: робоча тека / (cron root стартує з /root, туди користувачу не можна)" is "$(cat "$R/backups/backup.log")" "run cwd=/ user=client_usr runtime=fastpanel keep= args=backup client $R"
ok "новий сайт: поза sudo root нічого не робить (запис у лог — усередині)" is "$(line | grep -cE "^[^']* sudo -u client_usr -H sh -c '[^']*' $MARK\$")" 1

# 2. повторний deploy нічого не змінює
before="$(cat "$CRONTAB_FILE")"; remote fastpanel client_usr cron_on
ok "повторний deploy: crontab той самий" is "$(cat "$CRONTAB_FILE")" "$before"

# 3. старий рядок від root → переведено на користувача, час і свої змінні збережено, чужі рядки цілі
printf '%s\n' "17 5 * * * SITE_BACKUP_KEEP_DAYS=30 $OLD_CMD $MARK" "# чужий коментар" "1 1 * * * /usr/bin/true # bin/site backup site-client2" > "$CRONTAB_FILE"
remote fastpanel client_usr cron_on
ok "старий рядок root: лишився один рядок сайту" is "$(lines)" 1
ok "старий рядок root: час збережено" is "$(line | cut -d' ' -f1-5)" "17 5 * * *"
runs_as_cron
ok "старий рядок root: тепер від користувача сайту" is "$(cat "$SUDO_LOG")" client_usr
ok "старий рядок root: SITE_BACKUP_KEEP_DAYS збережено" grep -q "keep=30 " "$R/backups/backup.log"
ok "старий рядок root: сайт зі схожим ключем (client2) не зачеплено" grep -qxF "1 1 * * * /usr/bin/true # bin/site backup site-client2" "$CRONTAB_FILE"
ok "старий рядок root: чужий коментар цілий" grep -qxF "# чужий коментар" "$CRONTAB_FILE"

# лапки в старому рядку (рев'ю Codex): значення не губиться і не ламає sh -c '…'
printf '%s\n' "17 5 * * * SITE_BACKUP_KEEP_DAYS='30 днів' $OLD_CMD $MARK" > "$CRONTAB_FILE"; remote fastpanel client_usr cron_on
runs_as_cron
ok "старий рядок з лапками: від користувача сайту, значення ціле" is "$(cat "$SUDO_LOG")/$(grep -c "keep=30 днів " "$R/backups/backup.log")/$(line | cut -d' ' -f1-5)" "client_usr/1/17 5 * * *"

# табуляції між полями — теж правильний crontab (рев'ю Codex)
printf '17\t5\t*\t*\t*\tSITE_BACKUP_KEEP_DAYS=30\t%s\t%s\n' "$OLD_CMD" "$MARK" > "$CRONTAB_FILE"; remote fastpanel client_usr cron_on
runs_as_cron
ok "старий рядок з табуляціями: час і змінні збережено" is "$(cat "$SUDO_LOG")/$(grep -c "keep=30 " "$R/backups/backup.log")/$(line | cut -d' ' -f1-5)" "client_usr/1/17 5 * * *"

# лог, який створив root, користувач не допише: відкладається вбік, новий бекап пише свій
printf '%s\n' "17 5 * * * $OLD_CMD $MARK" > "$CRONTAB_FILE"; echo "старе" > "$R/backups/backup.log"; chmod 444 "$R/backups/backup.log"
remote fastpanel client_usr cron_on
ok "лог від root: відкладено в backup.log.root, на його місці нічого" is "$(cat "$R/backups/backup.log.root" 2>/dev/null)/$(ls "$R/backups")" "старе/backup.log.root"
rm -f "$R/backups/backup.log.root"

# 4. вимкнений (закоментований) рядок не вмикаємо
printf '%s\n' "#17 5 * * * $OLD_CMD $MARK" > "$CRONTAB_FILE"; before="$(cat "$CRONTAB_FILE")"; remote fastpanel client_usr cron_on
ok "закоментований рядок лишається вимкненим" is "$(cat "$CRONTAB_FILE")" "$before"

# 5. docker: контейнери піднімає той, хто деплоїть. Не root (стенд) — рядок без sudo з теки сайту, як був
rm -f "$CRONTAB_FILE"; remote docker www-data cron_on
ok "docker: рядок є, без sudo -u" is "$(line | grep -c 'sudo -u')/$(lines)" 0/1

# docker під root: sudo не підходить (бекапу потрібен docker), тож скрипт і лог — поза текою сайту
cat > "$T/id" <<'STUB'
#!/bin/sh
case "$1" in -u) echo 0 ;; -un) echo root ;; *) echo "uid=0(root)" ;; esac
STUB
chmod +x "$T/id"
as_root() { mkdir -p "$T/root"; cp "$T/id" "$T/root/id"; PATH="$T/root:$PATH" SITE_CRON_DIR="$T/lib" SITE_CRON_LOG_DIR="$T/log" "$@"; }
D_OLD="SITE_RUNTIME=docker SITE_PROXY=edge SITE_USER=www-data $R/site-remote.sh backup client $R >> $R/backups/backup.log 2>&1"
printf '%s\n' "11 4 * * * SITE_BACKUP_KEEP_DAYS=7 $D_OLD $MARK" > "$CRONTAB_FILE"
as_root remote docker www-data cron_on
ok "docker під root: скрипт і лог поза текою сайту, час і змінні збережено" is "$(line)" "11 4 * * * SITE_BACKUP_KEEP_DAYS=7 SITE_RUNTIME=docker SITE_PROXY=edge SITE_USER=www-data $T/lib/site-client.sh backup client $R >> $T/log/site-backup-client.log 2>&1 $MARK"
ok "docker під root: скрипт — копія файла оператора, не з теки сайту" cmp bin/site.d/_remote.sh "$T/lib/site-client.sh"
echo old > "$T/lib/site-client.sh"; as_root remote docker www-data cron_on
ok "docker під root: повторний deploy оновлює копію" cmp bin/site.d/_remote.sh "$T/lib/site-client.sh"
ok "docker під root: і не дублює рядок" is "$(lines)" 1
as_root remote docker www-data cron_off
ok "docker під root: cron_off прибирає рядок і копію" is "$(lines)$(ls "$T/lib")" 0
rm -f "$CRONTAB_FILE"; as_root remote docker www-data cron_on
ok "docker під root, новий сайт: рядок зі скриптом поза текою сайту" is "$(line | grep -c " $T/lib/site-client.sh backup client $R >> $T/log/site-backup-client.log 2>&1 $MARK\$")" 1

# 6. doctor відрізняє бекап від root
printf '%s\n' "17 5 * * * $OLD_CMD $MARK" > "$CRONTAB_FILE"
state() { env SITE_LIB_ONLY=1 SITE_RUNTIME="$1" SITE_USER="$2" bash -c '. bin/site.d/_remote.sh doctor client "$1"; cron_state' _ "$R" 2>/dev/null; }
ok "doctor: рядок від root → root" is "$(state fastpanel client_usr)" root
remote fastpanel client_usr cron_on
ok "doctor: після переведення → yes" is "$(state fastpanel client_usr)" yes
ok "doctor: docker без sudo → yes" is "$(printf '%s\n' "1 3 * * * x $MARK" > "$CRONTAB_FILE"; state docker www-data)" yes

printf '%s\n' "11 4 * * * $D_OLD $MARK" > "$CRONTAB_FILE"
ok "doctor: docker під root зі скриптом у теці сайту → root" is "$(as_root state docker www-data)" root
as_root remote docker www-data cron_on
ok "doctor: docker після переведення → yes" is "$(as_root state docker www-data)" yes

# 7. архівування прибирає свій рядок і лише його
printf '%s\n' "17 5 * * * $OLD_CMD $MARK" "1 1 * * * /usr/bin/true # bin/site backup site-client2" > "$CRONTAB_FILE"
remote fastpanel client_usr cron_off
ok "cron_off: свій рядок прибрано, client2 цілий" is "$(cat "$CRONTAB_FILE")" "1 1 * * * /usr/bin/true # bin/site backup site-client2"

echo "cron: ok $pass, fail $fail"
[ "$fail" = 0 ]
