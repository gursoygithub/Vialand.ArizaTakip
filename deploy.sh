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
git fetch --quiet origin "$BRANCH"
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
docker compose -p "$PROJECT" -f "$COMPOSE_FILE" up -d --build --quiet-pull 2>&1 | sed "s/^/  ${GRAY}│${RESET} /" | tail -n 8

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
docker exec "$CONTAINER" composer install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet
ok "composer install (--no-dev, optimize)"

# ── 4. Kurulum ve doğrulama ──────────────────────────────────────────────
step "Kurulum ve doğrulama"
TTY=""; [[ -t 1 ]] && TTY="-t"

set +e
docker exec $TTY "$CONTAINER" php artisan system:deploy $FRESH
RESULT=$?
set -e

# Dosyalar root olarak oluştu; php-fpm (www-data) yazabilmeli.
docker exec "$CONTAINER" chown -R www-data:www-data storage bootstrap/cache

if [[ $RESULT -ne 0 ]]; then
    printf '  %sÖnceki sürüm: %s. Kodu geri almak gerekirse: git reset --hard %s && ./deploy.sh%s\n\n' "$YELLOW" "$BEFORE" "$BEFORE" "$RESET"
    exit $RESULT
fi
