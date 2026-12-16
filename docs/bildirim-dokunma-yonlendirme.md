# Bildirime dokununca talebin açılması

GYS mobil uygulaması (Gürsoy Ailem) sorumluları için.

## Durum (16.12.2026)

- Telefon bildirimi **çalışıyor**. Bildirim GYS Notification üzerinden kişiye (`UserId`) ulaşıyor.
- Bildirime dokununca uygulama **yalnızca açılıyor**, ilgili talep açılmıyor.

## Talep sistemi ne gönderiyor

Her telefon bildirimi, talebi açmak için gereken bilgiyi `data` alanında taşıyor. Kafka topic'i `erp.notification.requested.v1`, şablon `ticket.push`. Tüm değerler metindir:

```json
{
  "title": "Yeni not: TKT-2026-00002",
  "body": "Talebe yeni bir not eklendi.",
  "source": "ticket",
  "type": "comment",
  "ticket_id": "28",
  "ticket_no": "TKT-2026-00002"
}
```

Bu bilgi bizim taraftan her bildirimle eksiksiz gönderiliyor. Bildirime dokunulduğunda bu bilgiyi okuyup doğru ekranı açmak, bildirimi gösteren uygulamanın görevi.

## Sizden beklenen

1. **Şablon:** `ticket.push` şablonunun `data` alanlarını (`source`, `type`, `ticket_id`, `ticket_no`) cihaza olduğu gibi ilettiğini teyit edin.
2. **Dokunma:** `data.source == "ticket"` ise talep detay ekranı `data.ticket_id` ile açılsın (`GET /api/v1/tickets/{ticket_id}`).
3. **Uygulama kapalıyken:** Bildirime dokunarak açılışta da aynı yönlendirme yapılsın. Uygulama arka planda ya da kapalıyken bildirimin kendisi açılış bilgisini taşır: iOS'ta `getInitialNotification`/`onNotificationOpenedApp`, Android'de açılış intent'i.
4. **Yetki yoksa:** Talep `403` ya da `404` dönerse talep listesine yönlendirin.
5. `type` alanına göre ayrım yapmanız gerekmez. Listede olmayan bir `type` gelse de talep açılsın.

## Nasıl denenir

Test sitesinde (dev-ticket) herhangi bir talebe not eklenince bildirim yalnızca Kemal Murat Dervent'e düşer (test kısıtlaması). Bildirime dokununca `ticket_no` ile aynı talebin detayı açılmalı.

Ayrıntılı alan listesi: `docs/mobile-api.md` → "Bildirimler".
