# Talep Yönetim Sistemi – Mobil Entegrasyon Rehberi

Paneldeki talep işlemlerinin tamamı bu API ile mobilde yapılabilir. Yetkiler panelle aynıdır: kullanıcı panelde neyi yapabiliyorsa mobilde de yalnızca onu yapar. Hangi butonun gösterileceğine API karar verir (bkz. `actions`).

- **Test adresi:** `https://dev-ticket.gursoygrup.com.tr/api/v1`
- **Biçim:** JSON (UTF-8). Dosya yüklemede `multipart/form-data`.
- **Dil:** Tüm mesajlar Türkçedir ve doğrudan kullanıcıya gösterilebilir.

## 1. Kimlik

Her istekte GYS mobil girişinin verdiği token gönderilir:

```
Authorization: Bearer <token>
Accept: application/json
```

Ayrı bir giriş ya da kayıt yoktur. Kişi token'daki TC ile bulunur. `401` gelirse token geçersiz ya da süresi dolmuş demektir: kullanıcıyı yeniden girişe yönlendirin.

## 2. Önerilen akış

1. Açılışta `GET /me`: kullanıcı, yetkiler, sekmeler. `GET /lookups`: form verileri (önbelleğe alınabilir).
2. Liste ekranı: `GET /tickets?tab=<sekme>`
3. Detay ekranı: `GET /tickets/{id}`. Butonlar `actions` listesine göre gösterilir.
4. Buton tıklanınca: gerekiyorsa önce `GET /tickets/{id}/options`, sonra `POST /tickets/{id}/actions/{action}`.
5. Girişten sonra `POST /devices` (push token), çıkışta `DELETE /devices`.

## 3. Uç noktalar

### `GET /me`

```json
{
  "data": {
    "id": 14,
    "name": "Ali Veli",
    "email": "ali.veli@gursoygrup.com.tr",
    "title": "UZMAN",
    "department": "Bilgi Teknolojileri",
    "company": "VİALAND",
    "permissions": {
      "view_requests": true,
      "create_requests": true,
      "view_all_requests": false,
      "view_company_requests": false
    },
    "tabs": [
      { "key": "assigned", "label": "Bana Atananlar", "count": 2 },
      { "key": "created", "label": "Açtıklarım", "count": 5 },
      { "key": "all", "label": "Tümü", "count": 7 }
    ],
    "default_tab": "assigned"
  }
}
```

- `create_requests` false ise "Talep Aç" butonunu gizleyin.
- `tabs` kişiye göre değişir: olası anahtarlar `assigned`, `team`, `supervised`, `created`, `watching`, `all`. Listede ne geldiyse onu gösterin.

### `GET /lookups`

Talep açma formu ve adım formları için seçenekler:

```json
{
  "data": {
    "ticket_types": [
      {
        "id": 1,
        "name": "BT Destek",
        "color": "#2563eb",
        "location_requirement": { "value": "optional", "label": "Opsiyonel" },
        "cc_required": false,
        "form_fields": [
          { "key": "device", "label": "Cihaz", "type": "select", "required": true, "options": ["Yazıcı", "Bilgisayar"] }
        ],
        "teams": [ { "id": 3, "name": "BT Destek Ekibi" } ]
      }
    ],
    "areas": [ { "id": 1, "name": "Ana Bina", "company": { "id": 2, "name": "VİALAND" }, "sub_areas": [ { "id": 4, "name": "Ofis" } ] } ],
    "own_company_id": 2,
    "priorities": [ { "value": 1, "label": "Düşük" }, { "value": 2, "label": "Orta" } ],
    "statuses": [ { "value": 10, "label": "Açık" } ],
    "hold_reasons": [ { "value": "awaiting_parts", "label": "Parça / tedarik bekleniyor" } ],
    "rejection_reasons": [ { "value": "duplicate", "label": "Mükerrer talep" } ],
    "exemption_reasons": [ { "value": "supplier", "label": "Tedarikçi gecikmesi" } ]
  }
}
```

- Tüm seçimli alanlar `{ value, label }` biçimindedir: `label` gösterilir, `value` geri gönderilir.
- `form_fields[].type`: `text`, `textarea`, `number`, `select`, `date` (YYYY-MM-DD), `checkbox`.
- `location_requirement`: `hidden` ise bölge/lokasyon sorulmaz, `optional` ise sorulur, `required` ise zorunludur.
- Her şirketin bölgeleri ayrıdır ve isimler tekrarlayabilir ("Depo", "Ofis"). Bölge seçimini `company` başlıkları altında gruplayarak gösterin. Liste, kişinin kendi şirketi (`own_company_id`) önde gelecek şekilde sıralı gelir. Çözümde ise `/options` içindeki `resolve.requester_company_id` şirketini öne alın.

### `GET /tickets`

| Parametre | Açıklama |
|---|---|
| `tab` | `/me` içindeki sekme anahtarı (boşsa `default_tab`) |
| `status[]` | Durum değerleri (birden fazla olabilir) |
| `priority`, `ticket_type_id`, `team_id` | Filtreler |
| `search` | Talep no ya da açıklamada arama |
| `page`, `per_page` | Sayfalama (`per_page` en fazla 50, varsayılan 20) |

```json
{
  "data": [
    {
      "id": 42,
      "ticket_no": "TKT-2026-00042",
      "status": { "value": 11, "label": "Atandı" },
      "priority": { "value": 3, "label": "Yüksek" },
      "ticket_type": { "id": 1, "name": "BT Destek", "color": "#2563eb" },
      "team": { "id": 3, "name": "BT Destek Ekibi" },
      "assignee": { "id": 120, "name": "Ayşe Kaya" },
      "requester": "Ali Veli",
      "summary": "Yazıcı kağıt sıkıştırıyor…",
      "assignee_label": "Ayşe Kaya",
      "sla": {
        "state": "running", "label": "3 sa 20 dk kaldı", "tone": "success",
        "due_at": "2026-12-08T10:00:00+03:00", "breached": false,
        "remaining_minutes": 200, "percent": 58
      },
      "created_at": "2026-12-07T09:12:00+03:00",
      "updated_at": "2026-12-07T09:40:00+03:00"
    }
  ],
  "meta": { "current_page": 1, "last_page": 3, "per_page": 20, "total": 47 },
  "links": { "next": "…?page=2" }
}
```

Sonsuz kaydırma için `links.next` null olana kadar sonraki sayfayı isteyin.

**SLA nasıl gösterilir:** Süreyi uygulamada `due_at` üzerinden hesaplamayın; süre ekibin mesai saatlerinde işler, gece ve hafta sonu sayılmaz. `sla.label` metnini `sla.tone` rengiyle (`success`, `warning`, `danger`, `gray`) gösterin, çubuk için `sla.percent` kullanın.

| `sla.state` | Anlamı | Ekranda |
|---|---|---|
| `running` | Süre işliyor | `label` + çubuk |
| `paused` | Beklemede, süre durdu | `label` + çubuk (geri sayım yok) |
| `on_time` / `breached` / `exempted` | Çözüldü ya da kapandı, sonuç belli | yalnızca `label` |
| `none` | İptal ya da ret | **SLA alanını hiç göstermeyin** |

Süre işlemiyorsa (`running` ve `paused` dışında) `due_at`, `remaining_minutes`, `percent` ve detaydaki `sla_cycle` **null** gelir. Sorumlu için `assignee_label` gösterin; null ise satırı gizleyin.

### `GET /tickets/{id}`

Liste alanlarına ek olarak:

| Alan | Açıklama |
|---|---|
| `description_text` | Açıklama (düz metin). Zengin gösterim için `description_html` |
| `custom_fields` | `[{ key, label, value }]` |
| `area`, `sub_area`, `topic` | `{ id, name }` ya da null |
| `hold` | Beklemedeyse `{ reason, since }` |
| `sla_response` | İlk müdahale: `{ state, label, tone }` ya da null (gösterilmez). `state`: `waiting`, `overdue`, `met`, `late` |
| `sla_cycle` | Süre işlerken tarihler: `response_due_at`, `resolution_due_at`, `paused`, ihlal bilgileri. İşlemiyorsa null |
| `satisfaction_score` | Memnuniyet puanı (1–5) ya da null |
| `watchers` | Bilgi verilen kişiler (CC) |
| `history` | Durum geçmişi ve yorumlar: `{ from_status, to_status, by, note, is_comment, at }` (eskiden yeniye). `is_comment` true ise yorum balonu; değilse durum değişikliğidir ve `note` o adımın gerekçesidir (ör. iptal nedeni) |
| `attachments` | `{ id, name, mime_type, size, url }`. `url` 15 dakika geçerlidir, ekran açılınca yeniden alın |
| `actions` | **Kişinin şu an yapabileceği adımlar.** Sadece bunlar için buton gösterin. Not kutusunu da yalnızca `comment` varsa gösterin: iptal ve ret sonrası not eklenemez |

Kişinin göremediği bir talep `404` döner.

### `POST /tickets` – Talep aç

`multipart/form-data` (ek yoksa JSON da olur):

| Alan | Zorunlu | Açıklama |
|---|---|---|
| `team_id` | ✔ | Seçilen tipin `teams` listesinden |
| `priority` | ✔ | `priorities[].value` |
| `description` | ✔ | Düz metin, 10–10.000 karakter |
| `area_id`, `sub_area_id` | tipe göre | `location_requirement` = `required` ise zorunlu |
| `custom_fields[<key>]` | alana göre | `form_fields[].required` olanlar zorunlu |
| `watchers[]` | tipe göre | CC kişileri (`/watcher-candidates`); `cc_required` ise en az bir kişi |
| `attachments[]` | – | En fazla 5 dosya: jpeg, png, webp, pdf; her biri en fazla 10 MB |

Başarılıysa `201` ile talebin detayı döner (`data`) ve `message` alanında "Talebiniz oluşturuldu: TKT-…" yazar.

### `GET /watcher-candidates?search=ali`

CC olarak eklenebilecek kişiler (en fazla 30): `[{ id, name, label }]`.

### `GET /tickets/{id}/options`

Sadece kişinin yapabildiği adımların seçeneklerini döner:

```json
{
  "data": {
    "assignees": [ { "id": 120, "name": "Ayşe Kaya", "label": "Ayşe Kaya (VİALAND)" } ],
    "transfer_teams": [ { "id": 5, "name": "Teknik Ekip", "ticket_type": "Arıza" } ],
    "resolve": {
      "topics": [ { "id": 2, "name": "Yazıcı" } ],
      "topic_required": true,
      "location_requirement": { "value": "optional", "label": "Opsiyonel" },
      "area_id": 1,
      "sub_area_id": 4
    }
  }
}
```

### `POST /tickets/{id}/actions/{action}`

`action`, detaydaki `actions` listesinden biridir:

| action | Buton | Gövde |
|---|---|---|
| `self_assign` | Üzerime Al | – |
| `assign` | Ata | `employee_id` ✔ (`options.assignees`), `note` |
| `start_work` | İşleme Al | – |
| `hold` | Beklet | `reason` ✔ (`hold_reasons`), `note` (`awaiting_approval` ise ✔) |
| `resume` | Devam Et | – |
| `resolve` | Çözüldü | `note` ✔, `topic_id` (`topic_required` ise ✔; liste talep tipine göre gelir), `area_id`, `sub_area_id` |
| `confirm` | Onayla | `satisfaction` (1–5, isteğe bağlı), `comment` (puan 1 ya da 2 ise ✔) |
| `reject_resolution` | Çözümü Reddet | `reason` ✔ |
| `reopen` | Yeniden Aç | `reason` ✔ |
| `comment` | Not Ekle | `note` ✔ |
| `transfer` | Aktar | `team_id` ✔ (`options.transfer_teams`), `reason` ✔ |
| `reject` | Reddet | `reason` ✔ (`rejection_reasons`), `note` |
| `request_exemption` | SLA Muafiyeti İste | `reason` ✔ (`exemption_reasons`), `note` ✔ |
| `cancel` | İptal Et | `reason` ✔ |

Yanıt:

```json
{ "message": "İşlem tamamlandı.", "data": { "...": "talebin güncel detayı" } }
```

`data: null` gelirse kişi talebi artık göremiyordur (ör. başka ekibe aktarıldı). Bu durumda listeye dönün.

### `POST /devices` / `DELETE /devices`

```json
{ "token": "<Firebase push token>" }
```

Girişte kaydedin, çıkışta silin. Talep bildirimleri bu token'a push olarak gelir.

## 4. Hatalar

Gövde her zaman şu biçimdedir: `{ "message": "...", "code": "..." }`. `message` kullanıcıya gösterilebilir.

| HTTP | code | Ne yapılmalı |
|---|---|---|
| 401 | `token_*` | Oturum geçersiz ya da süresi doldu: yeniden giriş |
| 403 | `person_not_found`, `person_inactive`, `account_inactive` | Mesajı gösterin, kullanıcı işlem yapamaz |
| 403 | `forbidden` | Yetki yok: mesajı gösterin |
| 404 | `not_found` | Talep yok ya da görülemiyor: listeye dönün |
| 422 | – | Form hatası: `errors.<alan>[0]` ilgili alanın altında gösterilir |
| 422 | `workflow` | İş kuralı (ör. talebin durumu değişmiş): mesajı gösterip detayı yenileyin |
| 429 | `too_many_requests` | Kısa süre bekleyip tekrar deneyin |
| 503 | `maintenance` | Kısa bakım (güncelleme). Mesajı gösterin; `Retry-After` başlığındaki saniye kadar sonra tekrar deneyin |
| 503 | `api_disabled` | Mobil erişim kapalı |

Form hatası örneği:

```json
{
  "message": "Açıklama en az 10 karakter olmalıdır.",
  "errors": { "description": ["Açıklama en az 10 karakter olmalıdır."] }
}
```

## 5. Notlar

- Tarihler ISO 8601 biçimindedir ve saat dilimini içerir.
- Bir adımdan sonra butonları her zaman yanıtla gelen yeni `actions` listesine göre yenileyin; durum başka biri tarafından değiştirilmiş olabilir.
- Dakikada en fazla 120 istek atılabilir (kişi başına).
