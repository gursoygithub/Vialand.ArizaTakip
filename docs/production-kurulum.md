# Production kurulumu (TM-01)

Yeni sunucuda (172.23.43.115), boş veritabanıyla. **Keycloak (`auth.gursoygrup.com.tr`), mobil anahtar, Kafka, S3 ve e-posta production'a özeldir** (24.12.2026). Adres: `talep.gursoygrup.com.tr`.

## 0. Başlamadan hazır olması gerekenler

| Ne | Kim | Nasıl anlaşılır |
|---|---|---|
| talep.gursoygrup.com.tr'nin DNS kaydı yeni sunucuya (85.111.31.55) | IT | `getent hosts talep.gursoygrup.com.tr` |
| SSL sertifikası | IT | `*.gursoygrup.com.tr` sertifikası yeni sunucuda var |
| Yeni sunucudan PROD Kafka'ya erişim (10.20.47.4:9094) | IT | ✔ 21.12'de açıldı |
| Yeni sunucudan S3'e erişim (s3.gursoygrup.com.tr) | IT | ✔ 21.12'de açıldı; bucket `gg-talep-prod` hazır |
| Bucket'ın anonim (girişsiz) okumaya kapatılması | IT | Her deploy denetler: "Dosya deposu (S3)" satırı "dışarıya kapalı" demeli |
| Beş parola: PROD Keycloak client secret, mobil payload secret, PROD Kafka, S3, `talep@gursoygrup.com.tr` | Siz | 2. adımda sorulur |
| `talep@` hesabında SMTP AUTH'un aralık sonundan sonra da açık kalması | IT | Microsoft varsayılan olarak kapatıyor |
| Keycloak `ticket-web` client'ına `https://talep.gursoygrup.com.tr/auth/callback` | GYS | ✔ PROD Keycloak'ta tanımlı (24.12) |

## 1. Test sitesinin ayarlarını yeni sunucuya taşı

Bilgisayarınızda (cmd):

```bash
scp root@10.50.22.115:/root/ticket/gg-ticket-dev/.env test.env
scp test.env root@172.23.43.115:/root/
```

## 2. Kodu indir ve .env'i üret (yeni sunucu)

```bash
eval "$(ssh-agent -s)" && ssh-add ~/.ssh/id_ed25519_github
mkdir -p ~/ticket && cd ~/ticket && git clone -b gg-ticket-prod git@github.com:gursoygithub/Vialand.ArizaTakip.git gg-ticket-prod
ss -ltn | grep :5009; docker network ls -q | xargs docker network inspect -f '{{.Name}} {{range .IPAM.Config}}{{.Subnet}}{{end}}'
```

Son komutta 5009 portu boş olmalı, 172.43 ile başlayan ağ olmamalı. Doluysa sonraki komutun başına `TICKET_PORT=5010 TICKET_SUBNET=172.44.0.0/16` ekleyin.

```bash
cd ~/ticket/gg-ticket-prod && ./production-env.sh /root/test.env talep.gursoygrup.com.tr
```

Beş parola sorar (Keycloak, mobil, PROD Kafka, S3, e-posta); yazarken görünmez. Biri boş bırakılırsa `.env` yazılmaz.

### 2b. Üretilen ayarları kontrol et

Gizli değer yazdırmaz; yalnızca davranışı belirleyen satırları gösterir.

```bash
cd ~/ticket/gg-ticket-prod && grep -E '^(APP_ENV|APP_DEBUG|APP_URL|LOG_LEVEL|MAIL_MAILER|MAIL_ALWAYS_TO|PUSH_ONLY_TO|PUSH_VIA_GYS|FIREBASE_PROJECT_ID|KEYCLOAK_REDIRECT_URI|LEGACY_TICKETS_ENABLED|LDAP_LOGIN_ENABLED|MAIL_FROM_NAME|AWS_ENDPOINT|AWS_BUCKET|HR_KAFKA_BROKERS|HR_KAFKA_TOPIC|HR_KAFKA_EVENTS_TOPIC|HR_KAFKA_WORK_CALENDAR_TOPIC|HR_KAFKA_GROUP_ID|HR_KAFKA_WORK_CALENDAR_GROUP_ID|HR_KAFKA_PAUSED|MEDIA_PREFIX|BACKUP_ENABLED|BACKUP_PATH)=' .env
```

| Satır | Olması gereken |
|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `false` |
| `APP_URL`, `KEYCLOAK_REDIRECT_URI` | `https://talep.gursoygrup.com.tr`, `…/auth/callback` |
| `MAIL_ALWAYS_TO`, `PUSH_ONLY_TO` | **İlk çıkışta test sitesindeki gibi dolu.** Denemeler bitince 8. adımda kaldırılır. |
| `PUSH_VIA_GYS` | `false`; GYS PROD'da push gönderimini açıp `ticket.push` şablonunu yükleyince `true` |
| `FIREBASE_PROJECT_ID` | `gys-notification-e1e3a` |
| `LEGACY_TICKETS_ENABLED`, `LDAP_LOGIN_ENABLED` | `false` |
| `HR_KAFKA_BROKERS` | `10.20.47.4:9094` |
| `HR_KAFKA_EVENTS_TOPIC` | `gys.hr.dev.organization.v1` (test'te `events.v1`) |
| `HR_KAFKA_GROUP_ID`, `…WORK_CALENDAR_GROUP_ID` | `gys.ticket.personnel`, `gys-ticket-dev.prod-work-calendar` |
| `AWS_ENDPOINT`, `AWS_BUCKET` | `https://s3.gursoygrup.com.tr`, `gg-talep-prod` |
| `MAIL_FROM_NAME` | `"Talep Yönetim Sistemi"` (TEST yazmaz) |
| `HR_KAFKA_PAUSED` | `false` |
| `MEDIA_PREFIX`, `BACKUP_PATH` | `production`, `backups/production` |

Kısıt açıkken deploy ekranındaki "Ortam ayarları" satırında **TEST KISITI** yazar. 8. adımdan sonra bu yazı görünmemelidir.

## 3. Veritabanı (yeni sunucu)

`TICKET_SUBNET` değiştirildiyse `172.43.%` de değişir. MySQL root parolasını sorar.

```bash
cd ~/ticket/gg-ticket-prod && P=$(grep ^DB_PASSWORD= .env | cut -d= -f2-) && mysql -uroot -p <<SQL
CREATE DATABASE gg_ticket_prod CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'gg_ticket'@'172.43.%' IDENTIFIED BY '$P';
GRANT ALL PRIVILEGES ON gg_ticket_prod.* TO 'gg_ticket'@'172.43.%';
SQL
```

## 4. Test sitesi

Durdurmaya gerek yok: test sitesi ayrı bir Kafka'yı (10.50.24.20) okur. Test sitesi de production Kafka'sına bağlanırsa grupları production'ınkinden farklı olmalıdır (`gys-ticket-dev.personnel`, `gys-ticket-dev.work-calendar`); aynı grupta Kafka her mesajı yalnızca birine verir.

## 5. Kur (yeni sunucu)

```bash
cd ~/ticket/gg-ticket-prod && ./deploy.sh --fresh
```

Bir adım başarısız olursa sistem bakım modunda kalır. Sorunu giderip aynı komutu yeniden çalıştırın.

Ardından talep tiplerini, ekipleri (amirleri ve İK birimleriyle) ve Tema Park lokasyonlarını kurun. Tekrar çalıştırmak güvenlidir; panelde değiştirilenlere dokunmaz, yalnızca eksikleri ekler. Çıktıda "kurulmadı" satırı varsa o ekibin amiri İK'da bulunamamıştır; ekibi panelden açın.

```bash
docker exec gg-ticket-prod-app-1 php artisan definitions:install
# Takvimi olmayan ekip kalırsa (deploy uyarır): php artisan teams:fallback-calendar
```

## 6. Alan adını bağla (yeni sunucu)

Çalışan arizatakip ayarından kopyalanır; `nginx -t` hata verirse yenileme yapılmaz.

```bash
C=$(grep -rl 'server_name.*arizatakip.gursoygrup.com.tr' /etc/nginx/conf.d /etc/nginx/sites-enabled 2>/dev/null | head -1); echo "Kaynak: $C"; sed 's/arizatakip\.gursoygrup\.com\.tr/talep.gursoygrup.com.tr/g; s/:5004/:5009/g' "$C" > /etc/nginx/conf.d/talep.gursoygrup.com.tr.conf && nginx -t && systemctl reload nginx
```

## 7. Kontrol

1. `https://talep.gursoygrup.com.tr` açılıyor, kurumsal giriş çalışıyor.
2. SA ile giriş: parola `grep ^APP_ADMIN_PASSWORD= .env`.
3. Roller › "Sistem Uyarıları" rolünü aç (`system.alerts.receive`), kendi hesabına ver.
4. İlk yedek: `docker exec gg-ticket-prod-app-1 php artisan db:backup --label=ilk`
5. Mobil ekibe yeni adres: `https://talep.gursoygrup.com.tr/api/v1`
6. `rm /root/test.env` ve bilgisayardaki `test.env`'i silin.

## 8. Test kısıtını kaldır (denemeler bittikten sonra, duyurudan önce)

İlk denemelerde e-posta ve telefon bildirimi yalnızca test sitesindeki kişilere gider. Denemeler bitince ve kullanıcılara duyuru gönderilmeden **önce**:

```bash
cd ~/ticket/gg-ticket-prod && sed -i -E '/^(MAIL_ALWAYS_TO|PUSH_ONLY_TO)=/d' .env && ./deploy.sh
```

Deploy ekranında "Ortam ayarları" satırında artık **TEST KISITI** yazmamalı. Bu andan itibaren e-posta ve telefon bildirimleri gerçek kişilere gider.

Kısıt açıkken açılan deneme talepleri kaldırmadan önce kapatılmalı ya da iptal edilmeli; yoksa kaldırdıktan sonra SLA uyarıları gerçek kişilere gitmeye başlar.

## Not: dışarıdan erişim

`auth.gursoygrup.com.tr` şu an iç IP'ye (10.20.47.4) çözülüyor. Dışarıdan girişin açık olup olmayacağı netleşmedi (24.12.2026).

## Not: PROD Kafka

- Topic adlarında `dev` geçer; GYS'nin bilinçli seçimi.
- 23.12.2026'da test Kafka'sıyla karşılaştırıldı: tenant aynı, 1.572 kişi aynı personel numarasıyla var, 529 organizasyon biriminin hepsi aynı.
- Doğrulamak için (hiçbir şeyi değiştirmez): `docker exec gg-ticket-prod-app-1 php artisan hr:kafka-check`

## Not: bildirim kaydı

GYS'ye bırakılan her bildirim `storage/logs/push-*.log` dosyasına `message_id` ile yazılır (30 gün). Telefona düşmeyen bir bildirim GYS'ye bu kimlikle sorulur:

```bash
docker exec gg-ticket-prod-app-1 sh -c 'tail -5 storage/logs/push-*.log'
```

## Disk alanı

17.12.2026'da test sunucusunun diski doldu (Docker'ın eski imajları ve derleme önbelleği); MySQL durdu ve sunucudaki bütün siteler etkilendi. Önlemler:

- `deploy.sh` derlemeden önce diske bakar: %95 ve üstünde **başlamaz**, %85 ve üstünde uyarır. Deploy bitince kullanılmayan imajları ve bir haftadan eski derleme önbelleğini siler.
- `system:deploy` ön kontrollerinde **Disk alanı** satırı: %85 uyarı, %95 durdurur.
- **Sistem › Sistem Durumu** sayfası doluluğu gösterir. %90'ı geçerse "Sistem uyarılarını alma" yetkisi olanlara bildirim ve e-posta gider, sürerse günde bir hatırlatılır (`system:check`, dakikada bir).
- Elle yer açmak: `docker image prune -f && docker builder prune -f` (çalışan ya da duran konteynerlere dokunmaz). MySQL veri klasöründe dosya silinmez.

## İK değişiklikleri gelmezse

Bağlantı ve dinleyici çalışırken yayın tarafı susabilir (21-30.12.2026'da canlıya hiç değişiklik gelmedi). **Sistem Durumu › İK değişiklikleri** son personel ve son vardiya/izin mesajının zamanına bakar: 3 iş günü (hafta sonu ve resmi tatiller sayılmaz) boyunca biri hiç gelmezse kırmızıya döner, uyarı alanlara bildirim ve e-posta gider. Önce "Personel bilgisi" satırına bakılır; yeşilse konu GYS'ye iletilir.

## Site tamamen kapanırsa

Kapanan site kendi haberini veremez. İki site ayrı sunuculardaysa birbirini izleyebilir (`.env`: `PEER_SITE_URL`, diğer sitenin adresi): biri 10 dakika boyunca çalışmazsa diğeri "Sistem uyarılarını alma" yetkisi olanlara haber verir. **30.12.2026'dan beri ikisi aynı sunucudadır (172.23.43.115)**; sunucu kendi dış adresine ulaşamadığı için `PEER_SITE_URL` iki sitede de boş bırakılır. Bu görevi dış izleme (aşağıdaki `/health`) üstlenir.

`/health` adresi giriş istemez: her şey yolundaysa 200 `ok`; site çalışmıyorsa ya da kendi sorunlarını haber veremiyorsa (zamanlayıcı ya da e-posta durduysa) 503 döner. Sebebi yazmaz. BT'nin izleme aracı da `https://talep.gursoygrup.com.tr/health` adresini izlemelidir: iki sunucu ya da ortak e-posta hizmeti birlikte durursa haber yalnızca oradan gelir.

## Güncelleme: hangi dal?

- `gg-ticket-dev`: geliştirme; test sitesi bundan güncellenir.
- `gg-ticket-prod`: production yalnızca bundan güncellenir. Test sitesinde denenip onaylanan sürüm buraya alınır, sonra sunucuda `./deploy.sh`.
- `gg-ticket`: eski sistem, dokunulmaz.
