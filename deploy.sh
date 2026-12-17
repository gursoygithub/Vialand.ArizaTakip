#!/usr/bin/env bash
#
# Talep Yönetim Sistemi – tek komutla deploy.
#
#   ./deploy.sh            güncelleme (kod çek, imajı derle, kur, doğrula)
#   ./deploy.sh --fresh    ilk kurulum (yalnızca boş veritabanında)
#
# Proje klasöründe çalıştırılır. Compose dosyası: docker-compose.test.yml
# varsa o, yoksa docker-compose.prod.yml (COMPOSE_FILE ile değiştirilebilir).
# Asıl kontroller `php artisan system:deploy` içindedir: bir adım bile
# başarısız olursa sistem açılmaz, komut hata koduyla biter.

set -Eeuo pipefail

cd "$(dirname "$0")"

FRESH=""
[[ "${1:-}" == "--fresh" ]] && FRESH="--fresh"

COMPOSE_FILE="${COMPOSE_FILE:-$( [[ -f docker-compose.test.yml ]] && echo docker-compose.test.yml || echo docker-compose.prod.yml )}"
PROJECT="${COMPOSE_PROJECT:-$(basename "$PWD")}"
SERVICE="${COMPOSE_SERVICE:-app}"

if [[ -t 1 ]]; then
    BLUE=$'\e[34m'; GREEN=$'\e[32m'; RED=$'\e[31m'; YELLOW=$'\e[33m'; GRAY=$'\e[90m'; BOLD=$'\e[1m'; RESET=$'\e[0m'
else
    BLUE=""; GREEN=""; RED=""; YELLOW=""; GRAY=""; BOLD=""; RESET=""
fi

step()  { printf '\n%s%s▸ %s%s\n' "$BLUE" "$BOLD" "$1" "$RESET"; }
ok()    { printf '  %s✔%s %s\n' "$GREEN" "$RESET" "$1"; }
fail()  { printf '\n  %s%s✖ %s%s\n\n' "$RED" "$BOLD" "$1" "$RESET"; exit 1; }

trap 'fail "Beklenmeyen hata (satır $LINENO). Yukarıdaki çıktıya bakın."' ERR
trap '[[ -t 1 ]] && printf "\e[?25h"' EXIT

elapsed() { local s=$(( SECONDS - $1 )); printf '%d:%02d' $(( s / 60 )) $(( s % 60 )); }

# Runs a long command and shows it is alive: a spinner, the elapsed time and
# the line the command printed last. On failure the last lines are shown.
run_live() {
    local label="$1"; shift
    local log status=0 start=$SECONDS i=0 last width
    log="$(mktemp)"

    if [[ ! -t 1 ]]; then
        "$@" >"$log" 2>&1 || status=$?
    else
        local frames=(⠋ ⠙ ⠹ ⠸ ⠼ ⠴ ⠦ ⠧ ⠇ ⠏)
        width=$(( ${COLUMNS:-$(tput cols 2>/dev/null || echo 100)} - ${#label} - 16 ))
        (( width < 20 )) && width=20
        "$@" >"$log" 2>&1 &
        local pid=$!
        printf '\e[?25l'
        while kill -0 "$pid" 2>/dev/null; do
            last="$(tail -n 1 "$log" 2>/dev/null | tr -d '\r' | sed 's/\x1b\[[0-9;]*[A-Za-z]//g' | cut -c1-"$width")"
            printf '\r\e[2K  %s%s%s %s %s%s%s  %s%s%s' "$BLUE" "${frames[i++ % 10]}" "$RESET" "$label" "$GRAY" "$(elapsed "$start")" "$RESET" "$GRAY" "$last" "$RESET"
            sleep 0.2
        done
        wait "$pid" || status=$?
        printf '\r\e[2K\e[?25h'
    fi

    if (( status != 0 )); then
        printf '  %s✖%s %s %s(%s)%s\n' "$RED" "$RESET" "$label" "$GRAY" "$(elapsed "$start")" "$RESET"
        tail -n 25 "$log" | sed "s/^/    ${GRAY}│${RESET} /"
        rm -f "$log"
        return "$status"
    fi

    rm -f "$log"
    ok "$label $GRAY($(elapsed "$start"))$RESET"
}

printf '\n%s%sTalep Yönetim Sistemi · Deploy%s  %s%s · %s · %s%s\n' \
    "$BLUE" "$BOLD" "$RESET" "$GRAY" "$PROJECT" "$COMPOSE_FILE" "$(date '+%d.%m.%Y %H:%M')" "$RESET"

# ── 1. Kod ───────────────────────────────────────────────────────────────
step "Kod"
[[ -f "$COMPOSE_FILE" ]] || fail "$COMPOSE_FILE bulunamadı."

if [[ -n "$(git status --porcelain --untracked-files=no)" ]]; then
    git status --short --untracked-files=no
    fail "Sunucuda commit edilmemiş değişiklik var; deploy durduruldu."
fi

BRANCH="$(git rev-parse --abbrev-ref HEAD)"
BEFORE="$(git rev-parse --short HEAD)"
run_live "Uzak depo kontrol ediliyor" git fetch --quiet origin "$BRANCH" || fail "git fetch başarısız."
INCOMING="$(git log --oneline HEAD..origin/"$BRANCH")"

if [[ -n "$INCOMING" ]]; then
    printf '%s\n' "$INCOMING" | sed "s/^/  ${GRAY}+${RESET} /"
    git merge --ff-only --quiet origin/"$BRANCH"
    ok "$BRANCH: $BEFORE → $(git rev-parse --short HEAD)"
else
    ok "$BRANCH zaten güncel ($BEFORE)"
fi

# ── 2. İmaj ve konteyner ─────────────────────────────────────────────────
step "İmaj ve konteyner"

# Disk dolu olursa MySQL ve sunucudaki bütün siteler durur (17.12.2026).
# Derleme yer ister: neredeyse doluysa hiç başlamayız.
DISK_USE="$(df --output=pcent "$PWD" | tail -1 | tr -dc '0-9')"
if [[ -n "$DISK_USE" && "$DISK_USE" -ge 95 ]]; then
    fail "Disk %$DISK_USE dolu. Önce yer açın: docker image prune -f && docker builder prune -f"
elif [[ -n "$DISK_USE" && "$DISK_USE" -ge 85 ]]; then
    printf '  %s! Disk %%%s dolu; deploy sonunda eski imajlar ve derleme önbelleği temizlenecek.%s\n' "$YELLOW" "$DISK_USE" "$RESET"
else
    ok "Disk %$DISK_USE dolu"
fi
export BUILDKIT_PROGRESS=plain
run_live "İmaj derleniyor" docker compose -p "$PROJECT" -f "$COMPOSE_FILE" build || fail "İmaj derlenemedi."
run_live "Konteyner başlatılıyor" docker compose -p "$PROJECT" -f "$COMPOSE_FILE" up -d || fail "Konteyner başlatılamadı."

CONTAINER="$(docker compose -p "$PROJECT" -f "$COMPOSE_FILE" ps -q "$SERVICE")"
[[ -n "$CONTAINER" ]] || fail "'$SERVICE' konteyneri bulunamadı."

for _ in $(seq 1 30); do
    [[ "$(docker inspect -f '{{.State.Running}}' "$CONTAINER")" == "true" ]] && break
    sleep 2
done
[[ "$(docker inspect -f '{{.State.Running}}' "$CONTAINER")" == "true" ]] || fail "Konteyner çalışmıyor."
ok "Konteyner çalışıyor ($(docker inspect -f '{{.Name}}' "$CONTAINER" | tr -d /))"

# ── 3. Bağımlılıklar ─────────────────────────────────────────────────────
step "PHP bağımlılıkları"
run_live "composer install" docker exec "$CONTAINER" composer install --no-dev --optimize-autoloader --no-interaction --no-progress || fail "Bağımlılıklar kurulamadı."

# ── 4. Kurulum ve doğrulama ──────────────────────────────────────────────
step "Kurulum ve doğrulama"
TTY=""; [[ -t 1 ]] && TTY="-t"

# "|| RESULT=" keeps a stopped install from also tripping the error trap:
# system:deploy has already said what went wrong.
RESULT=0
docker exec $TTY "$CONTAINER" php artisan system:deploy $FRESH || RESULT=$?

# Dosyalar root olarak oluştu; php-fpm (www-data) yazabilmeli.
docker exec "$CONTAINER" chown -R www-data:www-data storage bootstrap/cache

if [[ $RESULT -ne 0 ]]; then
    printf '  %sÖnceki sürüm: %s. Kodu geri almak gerekirse: git reset --hard %s && ./deploy.sh%s\n\n' "$YELLOW" "$BEFORE" "$BEFORE" "$RESET"
    exit $RESULT
fi

# ── 5. Temizlik ──────────────────────────────────────────────────────────
# Her derleme yeni bir imaj bırakır; eskileri ve bir haftadan eski derleme
# önbelleği silinir (çalışan ya da duran hiçbir konteynere dokunmaz).
step "Temizlik"
docker image prune -f >/dev/null 2>&1 && ok "Kullanılmayan imajlar silindi" || printf '  %s! İmaj temizliği yapılamadı%s\n' "$YELLOW" "$RESET"
docker builder prune -f --filter until=168h >/dev/null 2>&1 && ok "Bir haftadan eski derleme önbelleği silindi" || printf '  %s! Derleme önbelleği temizlenemedi%s\n' "$YELLOW" "$RESET"
ok "Disk %$(df --output=pcent "$PWD" | tail -1 | tr -dc '0-9') dolu"

