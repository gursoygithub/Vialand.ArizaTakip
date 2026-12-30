#!/usr/bin/env bash
#
# Production .env dosyasını test sitesinin .env'inden üretir.
#
#   ./production-env.sh <test .env yolu> <alan adı>
#   ./production-env.sh /root/test.env talep.gursoygrup.com.tr
#
# Yalnızca Firebase web ve genel ayarlar test sitesinden alınır. Keycloak,
# mobil anahtar, Kafka, S3 ve e-posta production'ın kendisidir: adresleri
# burada yazılı, parolaları sorulur (yazarken görünmez).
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

# Tek tırnak içinde yazılır: $ # boşluk gibi karakterler bozulmaz.
secret() { # secret ANAHTAR "açıklama" (ortamda PROD_ANAHTAR varsa sormaz)
    local from="PROD_$1" text
    text="${!from:-}"
    if [[ -z "$text" ]]; then
        read -r -s -p "  $2 (yazarken görünmez): " text || true
        echo
    fi
    text="${text#"${text%%[![:space:]]*}"}"; text="${text%"${text##*[![:space:]]}"}"
    [[ -n "$text" ]] || die "$2 boş bırakıldı; .env yazılmadı."
    [[ "$text" != *"'"* ]] || die "$2 içinde tek tırnak var; .env'e elle yazılmalı."
    put "$1" "'$text'"
}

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
# MySQL parola kuralı özel karakter de ister.
put DB_PASSWORD "$(random 32)-Aa1"

put SESSION_DRIVER database
put SESSION_SECURE_COOKIE true
drop SESSION_DOMAIN
put SESSION_COOKIE talep_session
put QUEUE_CONNECTION database
put CACHE_STORE database
put MAIL_MAILER smtp
drop MAIL_SUBJECT_MARK
put MAIL_FROM_NAME '"Talep Yönetim Sistemi"'

put APP_ADMIN_USERNAME sa
put APP_ADMIN_PASSWORD "$(random 24)Aa1"

# PROD Keycloak: İK'nın userId değerleri buraya ait, dev-auth ile eşleşmez.
put KEYCLOAK_ENABLED true
put KEYCLOAK_BASE_URL https://auth.gursoygrup.com.tr
put KEYCLOAK_REALM GYS
put KEYCLOAK_CLIENT_ID ticket-web
secret KEYCLOAK_CLIENT_SECRET "PROD Keycloak client secret (ticket-web)"
put KEYCLOAK_REDIRECT_URI "https://$DOMAIN/auth/callback"
drop KEYCLOAK_SHOW_CLAIMS
put LDAP_LOGIN_ENABLED false
put LEGACY_TICKETS_ENABLED false
put MOBILE_API_ENABLED true
secret MOBILE_PAYLOAD_SECRET "PROD mobil payload secret"
drop MOBILE_JWT_SECRET
# GYS PROD'da push gönderimini açınca true yapılır (24.12.2026: kapalı).
put PUSH_VIA_GYS false

# GYS'nin production Kafka'sı. Organizasyon birimleri burada organization.v1'de
# (test'te events.v1). Test sitesi de bu Kafka'yı okursa grupları farklı olmalı.
put HR_KAFKA_BROKERS 10.20.47.4:9094
put HR_KAFKA_SECURITY_PROTOCOL SASL_SSL
put HR_KAFKA_SASL_MECHANISM PLAIN
put HR_KAFKA_USERNAME gys_ticket_hr
secret HR_KAFKA_PASSWORD "PROD Kafka parolası (gys_ticket_hr)"
put HR_KAFKA_CA_LOCATION /var/www/.docker/gys-prod-kafka-ca.pem
put HR_KAFKA_VERIFY_HOSTNAME true
put HR_KAFKA_TOPIC gys.hr.dev.personnel.v1
put HR_KAFKA_EVENTS_TOPIC gys.hr.dev.organization.v1
put HR_KAFKA_WORK_CALENDAR_TOPIC gys.hr.dev.work-calendar.v1
put HR_KAFKA_GROUP_ID gys.ticket.personnel
put HR_KAFKA_WORK_CALENDAR_GROUP_ID gys-ticket-dev.prod-work-calendar
put HR_KAFKA_PAUSED false

put AWS_ENDPOINT https://s3.gursoygrup.com.tr
put AWS_URL https://s3.gursoygrup.com.tr/gg-talep-prod
put AWS_DEFAULT_REGION us-east-1
put AWS_BUCKET gg-talep-prod
put AWS_USE_PATH_STYLE_ENDPOINT true
put AWS_ACCESS_KEY_ID gursoy-web
secret AWS_SECRET_ACCESS_KEY "S3 Secret Access Key (gursoy-web)"

put MAIL_HOST smtp.office365.com
put MAIL_PORT 587
drop MAIL_URL
drop MAIL_SCHEME
put MAIL_USERNAME talep@gursoygrup.com.tr
secret MAIL_PASSWORD "E-posta parolası (talep@gursoygrup.com.tr)"
put MAIL_FROM_ADDRESS talep@gursoygrup.com.tr
drop APP_LOGO_URL

# Bucket yalnızca production'ın; ayrı klasör yedeklerle eklerin karışmasını önler.
put MEDIA_PREFIX production
put BACKUP_ENABLED true
# İki site aynı sunucuda (30.12.2026): birbirini izlemenin anlamı yok ve
# sunucu kendi dış adresine ulaşamıyor. Ayrı sunuculara geçilirse doldurulur.
put PEER_SITE_URL ""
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

[[ -f .docker/gys-prod-kafka-ca.pem ]] || printf '\e[33m! Kafka sertifikası yok: .docker/gys-prod-kafka-ca.pem (git pull yapın)\e[0m\n'

FCM="$(value FIREBASE_MOBILE_CREDENTIALS)"
if [[ "$(value PUSH_VIA_GYS)" != true && -n "$FCM" && ! -f "$FCM" ]]; then
    printf '\e[33m! Mobil Firebase dosyası yok (telefona bildirim gitmez, kurulumu engellemez): %s\e[0m\n' "$FCM"
fi

echo "  Güvenli bir yere kaydedin: APP_KEY, APP_ADMIN_PASSWORD, BACKUP_PASSWORD, DB_PASSWORD"
