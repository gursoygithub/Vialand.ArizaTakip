# Talep Yönetim Sistemi: bildirimler için Firebase proje uyumu

GYS Notification, Firebase ve mobil uygulama sorumluları için.

## Canlı (24.12.2026): henüz kapalı

Test ortamında çalışıyor. Canlıda GYS'nin üç işi bekleniyor: `ticket.push` şablonunun yüklenmesi, Firebase gönderiminin açılması, telefonların PROD'a kaydı. O zamana kadar `PUSH_VIA_GYS=false`.

## Test ortamı (16.12.2026): çözüldü

- Tek Firebase projesi kullanılıyor: `gys-notification-e1e3a` (Sender ID `382598387388`). `notification-f1ad2` ve `gys-notification-c34e3` artık kullanılmıyor.
- Web bildirimi tarayıcıya, telefon bildirimi GYS uygulamasına (alıcı `UserId` = Keycloak kimliği) düşüyor.
- **Açık iş (GYS mobil):** Bildirime dokununca uygulama yalnızca açılıyor. `data.source = "ticket"` olan bildirimde talep ekranı `data.ticket_id` ile açılmalı (bkz. `docs/mobile-api.md`).

Aşağısı sorunun ilk tespitidir; tarihçe olarak duruyor.

## Önceki durum

| Kanal | Sonuç |
|---|---|
| Web (tarayıcı) bildirimi | **Çalışıyor.** Panelde yapılan işlem masaüstüne düşüyor. |
| Telefon bildirimi | **Düşmüyor.** GYS Notification `SenderIdMismatch` hatası döndürdü. |

`SenderIdMismatch`: Firebase'in, gönderimin yapıldığı projeyle cihazın kayıtlı olduğu projenin farklı olduğunu söylemesi.

## Neden

Bize ulaşan değerler iki ayrı Firebase projesine işaret ediyor. Bir Firebase projesinin tek bir Project ID'si ve tek bir Sender ID'si olur; içindeki Web, Android ve iOS uygulamaları bu numarayı paylaşır.

| Kaynak | Project ID | Sender ID (Project number) |
|---|---|---|
| Gürsoy Ailem mobil uygulaması (iOS ve Android, `com.gursoygrup.gursoyailemapp`) | `notification-f1ad2` | `6192524851` |
| Talep sistemine web için verilen bilgiler | `gys-notification-c34e3` | `1027272518243` |

Web bildiriminin çalışması, GYS Notification servisinin şu an `gys-notification-c34e3` projesiyle gönderdiğini gösteriyor. Mobil uygulama ise cihazları `notification-f1ad2` projesine kaydediyor. Bu yüzden telefonlara düşmüyor.

## Talep sistemi nasıl gönderiyor (bilgi için)

- Bildirimi Firebase'e biz göndermiyoruz; Kafka'ya bırakıyoruz.
  - Topic `erp.notification.requested.v1`, şablon `ticket.push`, tenant `fdd50a99-b157-4222-933c-760f69ea3b1a`.
  - Gönderimi GYS Notification yapıyor.
- **Web:** Alıcı `DeviceToken`; tarayıcının bize kaydettiği token.
- **Telefon:** Alıcı `UserId` = kişinin Keycloak kimliği. Talep ekranları Gürsoy Ailem uygulamasının içinde çalıştığı için cihazı GYS Notification'a uygulama kaydediyor.
- Bizde Firebase hizmet hesabı anahtarı yok.

## Yapılması gereken

Bildirim servisi, mobil uygulama ve web **aynı Firebase projesinde** olmalı. İki seçenek var:

**A) Tek proje: `notification-f1ad2` (önerimiz)**
1. GYS Notification, `notification-f1ad2` projesinin hizmet hesabıyla gönderecek şekilde ayarlanır.
2. `notification-f1ad2` projesinde bir **Web uygulaması** tanımlanır. Talep sistemine şu bilgiler iletilir:
   - apiKey, authDomain, projectId, storageBucket, messagingSenderId, appId
   - **VAPID anahtarı** (Proje Ayarları › Cloud Messaging › Web Push sertifikaları)
3. Mobil uygulamada değişiklik gerekmez; uygulama zaten bu projede ve yayında.

**B) Tek proje: `gys-notification-c34e3`**
1. Gürsoy Ailem uygulaması bu projenin `GoogleService-Info.plist` ve `google-services.json` dosyalarıyla yeniden derlenip yayınlanır.
2. APNs anahtarı (.p8, Key ID, Team ID) bu projeye yüklenir.
3. Talep sisteminde değişiklik gerekmez.

## Kontrol

Firebase konsolunda **Proje Ayarları › Genel** sekmesinde Project ID, Project number ve kayıtlı uygulamalar (Web, Android, iOS) görünür. Üç uygulama aynı projenin altındaysa numaraları da aynıdır.

## Talep sisteminin tarafı

Seçenek A seçilirse yalnızca web ayarlarımız (sunucu ayar dosyası) yeni değerlerle güncellenir; kod değişmez. Seçenek B seçilirse bizim tarafta hiçbir şey değişmez.

Karar ve gerekirse web bilgileri geldiğinde aynı gün uygulanıp test edilir.
