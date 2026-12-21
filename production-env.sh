#!/usr/bin/env bash
#
# Production .env dosyasını test sitesinin .env'inden üretir.
#
#   ./production-env.sh <test .env yolu> <alan adı>
#   ./production-env.sh /root/test.env talep.gursoygrup.com.tr
#
# Keycloak, Kafka, mobil, S3 ve e-posta ayarları test sitesinden aynen alınır.
# Test kısıtları (MAIL_ALWAYS_TO, PUSH_ONLY_TO) da korunur: ilk denemelerde
# e-posta ve telefon bildirimi yine yalnızca o kişilere gider. Kullanıcılar
# davet edilmeden önce kaldırılır (docs/production-kurulum.md, 8. adım).
# Anahtar ve parolalar (APP_KEY, veritabanı, SA, yedek) yeniden üretilir.
# Gizli hiçbir değer ekrana yazılmaz; var olan .env'in üzerine yazılmaz.

set -Eeuo pipefail
cd "$(dirname "$0")"

die() { printf '\e[31m✖ %s\e[0m\n' "$1" >&2; exit 1; }

SOURCE="${1:-}"; DOMAIN="${2:-}"
[[ -n "$SOURCE" && -n "$DOMAIN" ]] || die "Kullanım: ./production-env.sh <test .env yolu> <alan adı>"
[[ -f "$SOURCE" ]] || die "$SOURCE bulunamadı."
[[ "$DOMAIN" =~ ^[a-z0-9-]+(\.[a-z0-9-]+)+$ ]] || die "Alan adı yalnızca ad olmalı (https:// ve / olmadan): $DOMAIN"
[[ ! -e .env ]] || die "Bu klasörde .env zaten var; üzerine yazılmadı."
[[ ! -e docker-compose.test.yml ]] || die "Burası test sitesinin klasörü; production için ayrı klasör kullanın."

umask 077
NEW="$(mktemp)"; trap 'rm -f "$NEW"' EXIT
tr -d '\r' < "$SOURCE" > "$NEW"

value()  { grep -E "^$1=" "$NEW" | tail -n 1 | cut -d= -f2- | sed -E 's/^"(.*)"$/\1/' || true; }
put()    { sed -i -E "/^$1=/d" "$NEW"; [[ -z "$(tail -c1 "$NEW")" ]] || echo >> "$NEW"; printf '%s=%s\n' "$1" "$2" >> "$NEW"; }
drop()   { sed -i -E "/^$1=/d" "$NEW"; }
random() { local text; text="$(openssl rand -base64 96 | tr -dc 'A-Za-z0-9')"; printf '%s' "${text:0:$1}"; }

[[ "$(value HR_SOURCE)" == kafka ]] || die "Verilen dosyada HR_SOURCE=kafka değil; bu test sitesinin .env'i mi?"

printf '\n# ── Production ──\n' >> "$NEW"
put APP_NAME '"Talep Yönetim Sistemi"'
put APP_ENV production
put APP_DEBUG false
put APP_URL "https://$DOMAIN"
put APP_KEY "base64:$(openssl rand -base64 32)"
drop APP_PREVIOUS_KEYS
put LOG_LEVEL warning
put TICKET_PORT "${TICKET_PORT:-5009}"
put TICKET_SUBNET "${TICKET_SUBNET:-172.43.0.0/16}"

put DB_CONNECTION mysql
put DB_HOST "${DB_HOST:-172.23.43.115}"
put DB_PORT 3306
put DB_DATABASE gg_ticket_prod
put DB_USERNAME gg_ticket
put DB_PASSWORD "$(random 32)"

put SESSION_DRIVER database
put SESSION_SECURE_COOKIE true
drop SESSION_DOMAIN
put QUEUE_CONNECTION database
put CACHE_STORE database
put MAIL_MAILER smtp
drop MAIL_SUBJECT_MARK
put MAIL_FROM_NAME '"Talep Yönetim Sistemi"'

put APP_ADMIN_USERNAME sa
put APP_ADMIN_PASSWORD "$(random 24)Aa1"

put KEYCLOAK_ENABLED true
put KEYCLOAK_REDIRECT_URI "https://$DOMAIN/auth/callback"
drop KEYCLOAK_SHOW_CLAIMS
put LDAP_LOGIN_ENABLED false
put LEGACY_TICKETS_ENABLED false
put MOBILE_API_ENABLED true

[[ -z "${HR_KAFKA_GROUP_ID:-}" ]] || put HR_KAFKA_GROUP_ID "$HR_KAFKA_GROUP_ID"
[[ -z "${HR_KAFKA_WORK_CALENDAR_GROUP_ID:-}" ]] || put HR_KAFKA_WORK_CALENDAR_GROUP_ID "$HR_KAFKA_WORK_CALENDAR_GROUP_ID"
put HR_KAFKA_PAUSED false

# Aynı S3 deposunu test sitesi de kullanıyor: dosyalar birbirine karışmasın.
put MEDIA_PREFIX production
put BACKUP_ENABLED true
put BACKUP_PATH backups/production
put BACKUP_PASSWORD "$(random 32)"

MISSING=()
for key in KEYCLOAK_BASE_URL KEYCLOAK_REALM KEYCLOAK_CLIENT_ID KEYCLOAK_CLIENT_SECRET \
           HR_KAFKA_BROKERS HR_KAFKA_TOPIC HR_KAFKA_EVENTS_TOPIC HR_KAFKA_WORK_CALENDAR_TOPIC HR_KAFKA_GROUP_ID HR_KAFKA_USERNAME HR_KAFKA_PASSWORD HR_KAFKA_TENANT_ID HR_KAFKA_TC_FIELD \
           MOBILE_PAYLOAD_SECRET AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY AWS_BUCKET AWS_ENDPOINT \
           PUSH_VIA_GYS FIREBASE_API_KEY FIREBASE_PROJECT_ID FIREBASE_MESSAGING_SENDER_ID FIREBASE_APP_ID FIREBASE_VAPID_KEY \
           MAIL_HOST MAIL_PORT MAIL_FROM_ADDRESS; do
    [[ -n "$(value "$key")" ]] || MISSING+=("$key")
done

cp "$NEW" .env
# php-fpm (www-data, gid 33) okuyabilmeli; başka kimse okuyamaz.
chgrp 33 .env 2>/dev/null && chmod 640 .env || chmod 600 .env

printf '\e[32m✔ .env hazır: https://%s · port %s\e[0m\n' "$DOMAIN" "$(value TICKET_PORT)"

if [[ -n "$(value MAIL_ALWAYS_TO)" || -n "$(value PUSH_ONLY_TO)" ]]; then
    printf '\e[33m! Test kısıtı açık: e-posta → %s · telefon → %s. Kullanıcılar davet edilmeden önce kaldırın (8. adım).\e[0m\n' "$(value MAIL_ALWAYS_TO)" "$(value PUSH_ONLY_TO)"
fi

if [[ ${#MISSING[@]} -gt 0 ]]; then
    printf '\e[33m! Test dosyasında boş olan, elle doldurulacak ayarlar: %s\e[0m\n' "${MISSING[*]}"
fi

CA="$(value HR_KAFKA_CA_LOCATION)"
if [[ -n "$CA" && ! -f "${CA/#\/var\/www\//}" ]]; then
    printf '\e[33m! Kafka sertifikası bu klasörde yok, test sunucusundan kopyalanacak: %s\e[0m\n' "${CA/#\/var\/www\//}"
fi

FCM="$(value FIREBASE_MOBILE_CREDENTIALS)"
if [[ "$(value PUSH_VIA_GYS)" != true && -n "$FCM" && ! -f "$FCM" ]]; then
    printf '\e[33m! Mobil Firebase dosyası yok (telefona bildirim gitmez, kurulumu engellemez): %s\e[0m\n' "$FCM"
fi

echo "  Güvenli bir yere kaydedin: APP_KEY, APP_ADMIN_PASSWORD, BACKUP_PASSWORD, DB_PASSWORD"
