# Talep Yönetim Sistemi – Mobil Entegrasyon Rehberi

Paneldeki talep işlemlerinin tamamı bu API ile mobilde yapılabilir. Yetkiler panelle aynıdır: kullanıcı panelde neyi yapabiliyorsa mobilde de yalnızca onu yapar. Hangi butonun gösterileceğine API karar verir (bkz. `actions`).

- **Biçim:** JSON (UTF-8). Dosya yüklemede `multipart/form-data`.
- **Dil:** Tüm mesajlar Türkçedir ve doğrudan kullanıcıya gösterilebilir.
- **Güncelleme:** 28.12.2026 (TestFlight tamamen canlıya geçiyor; ACİL bölümü, 401 kuralı)

## ACİL (28.12.2026): Girişten hemen sonra çıkış ekranına düşme

**Belirti:** Kullanıcı giriş yapıyor, uygulama hemen çıkış/giriş ekranına dönüyor. Bir istek `401` alıyor ve uygulama bunu "oturum bitti" sayıp kullanıcıyı tamamen çıkarıyor.

> **Kaynak bulundu (sunucu kaydı, 28.12.2026).** Uygulama girişten sonra **canlı** adrese (`https://talep.gursoygrup.com.tr/api/v1`) `/devices` ve `/me` isteği gönderiyor ve `401` `token_signature` alıyor: 10:15, 10:16, 10:17, 11:03, 11:04. Aynı saatlerde test adresinde mobil uygulamadan reddedilen istek yok. Yani token, canlı ortamın anahtarıyla imzalanmamış.
>
> Canlı sunucumuzdaki anahtar kontrol edildi: bize verilen GYS PROD anahtarıyla **aynı**. En olası neden, TestFlight derlemesinde talep adresinin canlıya, girişin ise hâlâ GYS DEV'e gitmesi.
>
> **Karar (28.12.2026): TestFlight derlemesi tamamen canlıya geçiyor.** Üç adres de aynı anda GYS PROD olmalı; biri DEV kalırsa ya giriş `401` alır ya da bildirim gelmez:
> 1. Kullanıcı girişi (`gys-mobile-auth`): GYS **PROD**
> 2. Talep API'si (`/devices` dahil): `https://talep.gursoygrup.com.tr/api/v1`
> 3. Telefonun bildirim kaydı (`/api/devices/mobile/register`): GYS **PROD**
>
> Eski DEV token'ı ve önbellek (`/me`, `/lookups`) silinmeli; kullanıcı bir kez çıkış yapıp yeniden girmeli. Bunlardan sonra hâlâ `token_signature` gelirse bize yazın; imza anahtarını GYS'ye soracağız.
>
> Ayrıca madde 1, 2 ve 6 uygulanmalı: `/devices` hatası kullanıcıyı uygulamadan çıkarmamalı.

**Kural değişti.** Bu belgede önce "401 gelirse yeniden girişe yönlendirin" yazıyordu; bu artık geçerli değil. **Talep API'sinden gelen hiçbir yanıt kullanıcıyı uygulamadan çıkarmaz.** GYS oturumunun bitip bitmediğine yalnızca GYS'nin kendi servisleri karar verir.

> **Kapsam:** 0.2'deki "Giriş, token ve diğer modüllere dokunma" kuralının tek istisnası bu bölümdür: ortak 401 yakalayıcısına (interceptor) aşağıdaki ayrım eklenir. Giriş akışının geri kalanı değişmez.

**Yapılacaklar**

1. **Ortak 401 yakalayıcısı talep API'sini ayırsın.** İstek adresi talep API'sinin adresiyle başlıyorsa çıkış yapma, token'ı silme, giriş ekranına yönlendirme; hatayı talep modülüne bırak.
2. **Talep modülü 401'i kendi içinde göstersin:** yanıttaki `message` ve bir "Tekrar dene" düğmesi. Uygulamanın geri kalanı çalışmaya devam eder.
3. **Yalnızca `token_expired` gelirse** ve uygulamanın token yenileme akışı varsa token'ı **bir kez** yenileyip isteği **bir kez** tekrarla. Yine 401 gelirse 2. maddedeki gibi göster; döngüye girme.
4. **Token hazır olmadan istek atma.** Girişten sonra talep API'sine giden ilk istek (`/me`, `/lookups`, `/devices`, liste) token kaydedildikten **sonra** başlamalı. Token yoksa istek hiç gönderilmemeli.
5. **Doğru token'ı gönder:** GYS mobil girişinin (`gys-mobile-auth`) verdiği token. Keycloak `access_token`'ı ya da başka bir servisin token'ı kabul edilmez. Başlık tam olarak `Authorization: Bearer <token>`; token tırnaksız, tek `Bearer` ile ve kesilmeden gider.
6. **`POST /devices` ve `DELETE /devices` arka plan istekleridir.** Hata alırlarsa (401 dahil) kullanıcıya hiçbir şey gösterme, akışı durdurma. Telefon bildirimi bu kayda bağlı değildir. Çıkışta `DELETE /devices` token silinmeden **önce** gönderilir, sonucu beklenmez.
7. **Giriş ve talep adresi aynı ortamda olsun:** GYS **DEV** girişi yalnızca `https://dev-ticket.gursoygrup.com.tr/api/v1`, GYS **PROD** girişi yalnızca `https://talep.gursoygrup.com.tr/api/v1` ile çalışır. TestFlight derlemesi artık PROD'dur.

```ts
// Ortak yakalayıcı (örnek; projenin yapısına uyarlayın)
async function onUnauthorized(error) {
  const url = absoluteUrl(error.config);          // baseURL + url
  if (url.startsWith(TICKET_API_BASE_URL)) {
    return Promise.reject(error);                 // çıkış YOK, talep modülü gösterir
  }
  return logout();                                // GYS servisleri: mevcut davranış
}
```

**401 nereden geliyor, nasıl anlaşılır?** 401 alan isteğin **adresini** ve yanıtın **`code`** alanını yazdırın (token'ı yazdırmayın). `code` alanı `token_` ile başlamıyorsa yanıt bizden değil, başka bir servistendir.

| `code` | Anlamı | Bakılacak yer |
|---|---|---|
| `token_missing` | İstekte token yok | İstek token kaydedilmeden atılmış (madde 4) ya da başlık eklenmemiş |
| `token_malformed` | Gelen değer bir token değil | Tırnak, çift `Bearer`, `undefined`/`null`, kesilmiş metin (madde 5) |
| `token_algorithm` | Başka tür bir token (HS256 değil) | Büyük olasılıkla Keycloak token'ı gönderiliyor (madde 5) |
| `token_signature` | Token bu ortamın anahtarıyla imzalanmamış | DEV/PROD karışmış (madde 7); değilse GYS'deki anahtar değişmiş olabilir, bize yazın |
| `token_issuer`, `token_audience` | Token başka bir servis için üretilmiş | Madde 5; doğruysa bize yazın |
| `token_expired` | Süresi dolmuş | Eski token kullanılıyor: yeni girişin token'ı kaydedilmiyor ya da bellekteki eski değer gidiyor (madde 3) |
| `token_not_yet_valid` | Token'ın başlangıcı ileri tarihli | GYS ile bizim sunucu saati farklı: bize yazın |
| `token_tc` | Token'daki kimlik (`reqId`) çözülemedi | GYS tarafı: bize yazın |

**Bitti sayılması için:**
- Giriş yapan kullanıcı uygulamada kalıyor ve `GET /me` `200` dönüyor.
- Talep API'sine bilerek bozuk token gönderilince uygulama **çıkış yapmıyor**, yalnızca talep ekranı hata ve "Tekrar dene" gösteriyor.
- Çıkış yapıp başka kullanıcıyla girince yeni kullanıcının bilgileri geliyor.

Çözülmezse bize şunları gönderin: 401 alan isteğin adresi, `code` değeri ve saati. Token'ı ve TC'yi göndermeyin.

## Değişiklikler

En yeni üstte. **Mobilde iş var** yazmayan satırlar için uygulamada bir şey yapmanız gerekmez.

| Tarih | Değişiklik | Mobilde yapılacak |
|---|---|---|
| 28.12.2026 | TestFlight derlemesi tamamen canlıya (GYS PROD) geçiyor | **İş var:** ACİL bölümündeki karar kutusu (giriş, talep API'si ve bildirim kaydı PROD) |
| 28.12.2026 | `history[].by` içindeki "(… adına)" eki artık yalnızca vekalet yetkisiyle yapılan adımda gelir; notlarda ve kişinin kendi işlerinde gelmez | Yok. Metni olduğu gibi gösterin |
| 28.12.2026 | Talep API'sinden gelen 401 artık uygulamadan çıkış nedeni değildir. API'de değişiklik yok, kural değişti | **İş var (ACİL):** ACİL bölümü, 1–7 |
| 28.12.2026 | Kişi adları (`requester`, `history[].by` vb.) her yerde İK'daki adla gelir; bazı kişilerin adı farklı görünebilir | Yok. Kişiyi adıyla değil `id` ile eşleştirin |
| 26.12.2026 | İşten ayrılan ya da hesabı kapatılan kişinin istekleri, kullanım sırasında bile hemen `403` alır (`person_inactive`, `account_inactive`) | **Kontrol edin:** mesaj talep ekranında gösteriliyor, uygulama çökmüyor |
| 25.12.2026 | `custom_fields[].label`: talep tipinden sonradan kaldırılan alanlar da kendi adıyla gelir (önceden `device_kind` gibi anahtar geliyordu) | Yok. `label`'ı olduğu gibi gösterin |
| 24.12.2026 | Canlı ortam açıldı | **İş var:** Ortamlar bölümü |

## Ortamlar (24.12.2026)

| | Test | Canlı |
|---|---|---|
| Adres | `https://dev-ticket.gursoygrup.com.tr/api/v1` | `https://talep.gursoygrup.com.tr/api/v1` |
| Kullanıcı girişi | GYS **DEV** | GYS **PROD** |
| Token anahtarı (payload secret) | DEV | PROD'a özel, DEV'den **farklı** |
| Token `iss` / `aud` | `gys-mobile-auth` / `gys-hr-api` | aynı |
| Telefon bildirimi | Çalışır (yalnızca izinli test kişilerine) | **Henüz kapalı**, açılması için GYS ile çalışılıyor. Uygulama telefonu GYS PROD'a kaydetmeli |

- **API sözleşmesi iki ortamda aynıdır.** Yalnızca adres ve girişi yapan GYS ortamı değişir. Adresi derleme ayarından okuyun, koda sabit yazmayın.
- **Ortamlar karıştırılamaz:** DEV girişinden alınan token canlıda `401` (`token_signature`) alır, tersi de öyle. Test derlemesi yalnızca test adresini, canlı derlemesi yalnızca canlı adresi kullanmalı. TestFlight 28.12.2026'dan itibaren canlı derlemedir.
- **Kimlik numaraları farklıdır:** `ticket_types`, `teams`, `areas` gibi `id` değerleri iki ortamda aynı değil. Hiçbirini sabit yazmayın, her zaman `GET /lookups`'tan alın.
- **Önbellek:** ortam ya da kullanıcı değişince `/me` ve `/lookups` önbelleğini silin.
- **Bildirim kapalıyken** canlıda kişi yenilikleri uygulamayı açınca görür; bu yüzden listeyi açılışta ve ön plana dönünce yenilemek (0.3 madde 4) önemlidir.
- Token anahtarı uygulamada **bulunmaz**; token'ı GYS üretir, biz doğrularız.

**Canlıya hazır sayılması için:** canlı derlemesi canlı adrese gidiyor; GYS PROD ile giren kullanıcı `GET /me`'den `200` alıyor; talep açma, not yazma ve bir adım (ör. Üzerime Al) canlıda denendi; test derlemesi hâlâ test adresinde.

## 0. Yapay zekâ ajanı için uygulama talimatı (11.12.2026)

> Bu bölüm, dosyayı okuyan kodlama ajanının işi **ek soru sormadan** tamamlaması için yazıldı. Önce bu bölümü uygula, ayrıntı için 1–5. bölümlere bak. API tarafı hazır, test sitesinde ve canlıda yayında; **yalnızca mobil uygulama kodu değişecek.**

### 0.1 Sorun

İptal edilmiş taleplerde SLA sayacı çalışmaya devam ediyordu. Nedeni: uygulama kalan süreyi `sla.due_at`, `sla_cycle.response_due_at` ve `sla_cycle.resolution_due_at` ile cihaz saatinden kendisi hesaplıyor. Bu hesap yanlıştır, çünkü süre yalnızca ekibin mesai saatlerinde işler; bekletmede durur; talep bitince sona erer. API artık gösterilecek metni, rengi ve yüzdeyi hazır veriyor.

### 0.2 Kurallar

- Yalnızca destek talepleri modülünü (liste, detay, ilgili model/tip ve servisler) değiştir. Giriş, token ve diğer modüllere dokunma (tek istisna: ACİL bölümündeki 401 ayrımı).
- Yeni paket ekleme. Projenin mevcut dilini, mimarisini, bileşenlerini ve tema renklerini kullan.
- Aşağıdaki kodlar TypeScript benzeri örnektir; projenin diline çevir.
- API'den gelen Türkçe metinleri olduğu gibi göster; durum adına ya da metne bakarak karar verme, yalnızca belirtilen alanlara bak.
- Aşağıda "null olabilir" denen her alan için null kontrolü yap; null değer ekranı çökertmemeli, "Invalid date" ya da "NaN" göstermemeli.

### 0.3 Yapılacaklar

**1. Modelleri güncelle.** Yeni alanlar:

```ts
type Tone = 'success' | 'warning' | 'danger' | 'gray';

interface Sla {                       // liste ve detayda: ticket.sla
  state: 'none' | 'running' | 'paused' | 'on_time' | 'breached' | 'exempted';
  label: string | null;
  tone: Tone;
  due_at: string | null;              // yalnızca bilgi; süre hesaplamada KULLANMA
  breached: boolean;
  remaining_minutes: number | null;
  percent: number | null;             // 0–100
}

interface SlaResponse {               // yalnızca detayda: ticket.sla_response
  state: 'waiting' | 'overdue' | 'met' | 'late';
  label: string;
  tone: Tone;
}

// ticket (liste + detay)
assignee_label: string | null;
// ticket (yalnızca detay)
sla_response: SlaResponse | null;
assignee_sla: { label: string; tone: Tone; remaining_minutes: number; late: boolean } | null;
sla_cycle: object | null;             // süre işlemiyorsa null
satisfaction_score: number | null;    // eskiden sla_cycle içindeydi, artık buradan oku
// history[] öğesi
is_comment: boolean;
```

**2. Uygulamadaki süre hesabını tamamen kaldır.** Destek talepleri modülünde `due_at`, `response_due_at`, `resolution_due_at` ile "kaldı / aşıldı" metni, yüzde ya da renk üreten tüm fonksiyonları, zamanlayıcıları (timer/interval) ve bunların kullanımını sil. "Hedef: …" tarih satırını da kaldır.

**3. SLA gösterimi (liste ve detay):**

```ts
const showSla = sla != null && sla.state !== 'none' && sla.label != null;
const showBar = showSla && sla.percent != null;

// Liste satırı: showSla ise   "SLA: {sla.label}"  renk = sla.tone
//               showBar ise   ilerleme çubuğu, genişlik = sla.percent %, renk = sla.tone
// Detay SLA kartı: showSla değilse kartı HİÇ çizme (başlığı dahil).
//   "Çözüm" satırı       -> sla.label, renk sla.tone; showBar ise çubuk
//   "İlk müdahale" satırı -> yalnızca sla_response != null ise: sla_response.label, renk sla_response.tone (çubuk yok)
```

Renkler: `success` yeşil, `warning` turuncu, `danger` kırmızı, `gray` gri.

**3b. Sorumlunun kendi süresi.** Detayda `assignee_sla` null değilse SLA kartına "Kişisel süre" satırı ekle: `assignee_sla.label`, renk `assignee_sla.tone`. Null ise satırı gösterme. Kişinin performansına ekibin süresi değil bu süre yazılır.

**4. Değerin güncel kalması.** Metin sunucudan geldiği için liste ve detay şu durumlarda yeniden istenmeli: ekran açılınca, uygulama ön plana dönünce, aşağı çekince. Detay ekranı açıkken ve `sla.state` = `running` ya da `paused` ise ayrıca 60 saniyede bir sessizce yenile; ekran kapanınca durdur. Yenilerken kullanıcının yazmakta olduğu notu silme.

**5. Sorumlu satırı.** `assignee_label` varsa onu göster; null ise satırı gizle. Uygulamadaki sabit "Atama bekliyor" metnini kaldır.

**6. Not kutusu ve butonlar.** Alttaki "Not ekle" kutusunu yalnızca `actions.includes('comment')` ise göster. Tüm işlem butonlarını da yalnızca `actions` listesine göre göster.

**7. Geçmiş.** `is_comment` true ise yorum balonu göster. False ise ortalanmış durum satırı göster: `{saat} · {by} · {from_status.label} → {to_status.label}` (`from_status` null ise yalnızca `to_status.label`; `by` null ise "Sistem"). Bu satırda `note` doluysa hemen altında küçük gri metin olarak göster, **balon yapma**; bu bir yorum değil, adımın gerekçesidir (ör. iptal nedeni).

### 0.4 Test için örnek yanıtlar

Liste ve detaydaki `sla` nesnesi:

```json
{
  "isleyen":   { "state": "running",  "label": "3 sa 20 dk kaldı",        "tone": "success", "due_at": "2026-12-11T14:05:00+03:00", "breached": false, "remaining_minutes": 200, "percent": 58 },
  "az_kalan":  { "state": "running",  "label": "45 dk kaldı",             "tone": "warning", "due_at": "2026-12-11T14:05:00+03:00", "breached": false, "remaining_minutes": 45,  "percent": 91 },
  "geciken":   { "state": "running",  "label": "2 sa 10 dk gecikti",      "tone": "danger",  "due_at": "2026-12-11T08:00:00+03:00", "breached": true,  "remaining_minutes": -130, "percent": 100 },
  "bekleyen":  { "state": "paused",   "label": "Durdu · 3 sa 20 dk kaldı", "tone": "gray",   "due_at": "2026-12-11T15:05:00+03:00", "breached": false, "remaining_minutes": 200, "percent": 58 },
  "zamaninda": { "state": "on_time",  "label": "Zamanında",               "tone": "success", "due_at": null, "breached": false, "remaining_minutes": null, "percent": null },
  "ihlalli":   { "state": "breached", "label": "İhlalli",                 "tone": "danger",  "due_at": null, "breached": true,  "remaining_minutes": null, "percent": null },
  "muaf":      { "state": "exempted", "label": "Muaf tutuldu",            "tone": "gray",    "due_at": null, "breached": false, "remaining_minutes": null, "percent": null },
  "iptal_ret": { "state": "none",     "label": null,                      "tone": "gray",    "due_at": null, "breached": false, "remaining_minutes": null, "percent": null }
}
```

İptal edilmiş talebin detayından ilgili alanlar:

```json
{
  "status": { "value": 16, "label": "İptal Edildi" },
  "assignee": null,
  "assignee_label": null,
  "sla": { "state": "none", "label": null, "tone": "gray", "due_at": null, "breached": false, "remaining_minutes": null, "percent": null },
  "sla_response": null,
  "assignee_sla": null,
  "sla_cycle": null,
  "satisfaction_score": null,
  "actions": [],
  "history": [
    { "from_status": null, "to_status": { "value": 10, "label": "Açık" }, "by": "Ali Veli", "note": null, "is_comment": false, "at": "2026-12-11T10:44:00+03:00" },
    { "from_status": { "value": 10, "label": "Açık" }, "to_status": { "value": 16, "label": "İptal Edildi" }, "by": "Ali Veli", "note": "Vazgeçtim", "is_comment": false, "at": "2026-12-11T10:44:00+03:00" }
  ]
}
```

Durum değerleri: 10 Açık, 11 Atandı, 12 Devam Ediyor, 13 Çözüldü, 14 Kapatıldı, 15 Beklemede, 16 İptal Edildi, 17 Reddedildi, 18 Onay Bekliyor.

**18 Onay Bekliyor:** Talep ekibe gitmeden önce yönetici onayı bekliyor; ekip görmez, `sla` `none` gelir (süre işlemez). Detayda `approval` alanı kademeleri gösterir:

```json
"approval": { "levels": 2, "steps": [
  { "level": 1, "status": "approved", "approvers": ["AYŞE ŞEF"], "decided_by": "AYŞE ŞEF", "on_behalf_of": null, "overridden": false, "decided_at": "2026-12-17T10:05:00+03:00", "note": "Uygundur" },
  { "level": 2, "status": "pending", "approvers": ["MEHMET DİREKTÖR"], "decided_by": null, "on_behalf_of": null, "decided_at": null, "note": null }
] }
```

`status`: `pending`, `approved`, `declined`, `cancelled`. Henüz açılmamış kademe listede yoktur (`levels` toplamı verir).

### 0.5 Bitti sayılması için

- [ ] İptal ya da reddedilmiş talepte (örn. TKT-2026-00013) listede ve detayda hiç SLA, süre ya da çubuk görünmüyor.
- [ ] Aynı talepte sorumlu satırı, not kutusu ve işlem butonu yok; iptal nedeni balon olarak görünmüyor.
- [ ] Çözülen ve kapanan talepte yalnızca sonuç metni var (ör. "Zamanında"), geri sayım ve çubuk yok.
- [ ] Beklemedeki talepte "Durdu · … kaldı" yazıyor ve değer dakikalar geçse de değişmiyor.
- [ ] Süren talepte mobil ve panel aynı kalan süreyi gösteriyor (en fazla 1 dakika fark).
- [ ] 0.4'teki sekiz `sla` örneğinin hepsi hatasız çiziliyor; `sla_cycle`, `sla_response`, `assignee_sla`, `assignee_label` null iken uygulama çökmüyor.
- [ ] Kodda destek talepleri için `due_at` / `response_due_at` / `resolution_due_at` ile süre hesaplayan satır kalmadı (projede arayarak doğrula).
- [ ] Derleme, lint ve mevcut testler geçiyor. Projede test altyapısı varsa 0.4 örnekleri için test ekle.

İş bitince değiştirdiğin dosyaları ve yukarıdaki listeyi maddeler halinde raporla; doğrulayamadığın maddeyi açıkça belirt.

### 0.6 Güncelleme talimatı (17–21.12.2026)

> 0.1–0.5 yapıldıysa bu bölüm yeni özellikleri ekler. Uygulama bu maddeleri tamamladığında **her istekte** `X-Client-Features: steps-v2` başlığını göndermeye başlar; başlık gönderilmeden önceki davranış değişmez (3. bölümdeki "Güncellenmemiş uygulama" notu). Ayrıntılar 3. bölümde, aşağıda yalnızca ne yapılacağı var.

1. **Konu (`title`).** Talep formunda açıklamanın üstüne "Konu" alanı (zorunlu yapın, en fazla 150 karakter) ve `POST /tickets` ile `title` gönderin. Listede talep numarasının altında, detayda başlık olarak `title` gösterin (null olabilir: eski talepler). Arama konu üzerinde de çalışır.
2. **Yönetici onayı.** Durum 18 (Onay Bekliyor) ve detaydaki `approval` kademelerini gösterin; `actions` içinde `approve` / `decline_approval` / `override_approval` gelirse butonlarını koyun. Talep formunda `/me` → `approvers` ile "Bu talep onaya gider: …" satırı ve isteğe bağlı `request_approval` kutusu.
3. **Yöneticimi bilgilendir.** `/me` → `managers` doluysa formda kutu; işaretliyse `notify_manager: true`.
4. **Havuza Bırak** (`release`, gerekçe zorunlu) ve **Bilgilendirilecek Kişi Ekle / Çıkar** (`add_watchers`, `remove_watcher`). Çıkar listesinde yalnızca `watchers[].can_remove` true olanları gösterin.
5. **Beklet.** Nedenler `lookups.hold_reasons`'tan (sabit liste yazmayın); not zorunlu; `note_hint` doluysa alanın altında gösterin.
6. **Cevap Ver.** Detayda `hold.waits_for_requester` true ise soruyu (`hold.note`) ekranın üstünde belirgin bir bantta gösterin. `hold.can_answer` true ise (yalnızca talep sahibi) bantta ve ekranın altında sabit duran bir **Cevap Ver** butonu olsun: `comment` + `parent_id` = `hold.history_id`. Talep o zaman devam eder; düz not devam ettirmez (not kutusunun altına bunu yazın).
7. **Notlar konuşma.** `history[]` içinde `parent_id` dolu olanları o notun altında içeriden gösterin (tek seviye). `can_reply` true olan notta **Yanıtla** (`comment` + `parent_id` = o notun `id`); `can_edit` true olan notta **Düzenle** (`edit_note`, `history_id` + `note`); `edited_at` doluysa "(düzenlendi)".
8. **Geçmiş satır türleri.** `kind`: `transfer` → "Başka ekibe aktarıldı" (notun ilk satırı "Eski ekip → Yeni ekip"), `pool` → "Havuza bırakıldı", `watchers` → kişi eklendi/çıkarıldı, `approval` → onay kademesi. Bunlar balon değil durum satırıdır.
9. **Ekip gördü.** Detaydaki `seen_by_team_at` doluysa talep sahibine "Ekip gördü · {saat}", null ise "Ekip henüz görmedi" (durum 18 iken göstermeyin).
10. **Çözüm notu.** `resolution_notes` yalnızca Çözüldü / Kapatıldı iken dolu gelir; null ise göstermeyin. `topic` artık "Kategori" diye etiketlenmeli ("Konu" `title`'dır).
11. **Listede notlar (21.12.2026).** `GET /tickets` satırlarında `notes_count` (yazılmış not sayısı) ve `new_notes_count` (kişinin henüz görmediği) gelir. `new_notes_count` 0'dan büyükse satırda mavi, noktalı bir rozetle "{n} yeni", değilse ve `notes_count` 0'dan büyükse gri not simgesi ve sayı gösterin; ikisi de 0 ise bir şey göstermeyin. Talep detayı açılınca notlar görülmüş sayılır: listeye dönünce satırı yenileyin. Bu alanlar başlıktan bağımsız gelir, detayda yoktur.

**Bitti sayılması için:** başlık gönderilince 1–11 çalışıyor; başlık kaldırılınca uygulama eskisi gibi çalışıyor; bilgi beklenen talepte düz not talebi devam ettirmiyor, Cevap Ver ettiriyor; başkasının eklediği CC kişisi, `can_remove` false iken çıkarma listesinde yok.

## 1. Kimlik

Her istekte GYS mobil girişinin verdiği token gönderilir:

```
Authorization: Bearer <token>
Accept: application/json
```

Ayrı bir giriş ya da kayıt yoktur. Kişi token'daki TC ile bulunur. `401` gelirse istek bu token ile yapılamamıştır: kullanıcıyı uygulamadan **çıkarmayın**, belgenin başındaki ACİL bölümündeki kuralı uygulayın.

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
    "default_tab": "assigned",
    "managers": [
      { "id": 88, "name": "Ayşe Yılmaz" }
    ]
  }
}
```

`managers`: kişinin İK'daki yöneticileri ("Yöneticimi bilgilendir" için). Boşsa talep formunda bu kutuyu göstermeyin; doluysa kutunun altında isimleri yazın.

`approvers`: talebi onaya giderse kimin onaylayacağı, kademe kademe: `[{ level: 1, source: "hr", names: ["AYŞE ŞEF"] }, { level: 2, ... }]`. `source` = `hr` (İK'daki yönetici), `fallback` (yönetici bulunamadı, yedek onaycı), `admin` (sistem yöneticisi). Hangi kademenin gerektiği tipin `approval_levels` değeri ve ek alanda seçilen seçeneğin `form_fields[].approval_options_0/1/2` listelerinden çıkar: seçenek bir listede varsa o kademe, yoksa tipin değeri. Formda bunu gösterin: "Bu talep ekibe gitmeden önce onaya gider: AYŞE ŞEF → MEHMET DİREKTÖR".

- `create_requests` false ise "Talep Aç" butonunu gizleyin.
- `tabs` kişiye göre değişir: olası anahtarlar `assigned`, `team`, `supervised`, `approvals` (onayımı bekleyenler), `pending_approvals` (yöneticiler için bütün onay bekleyenler), `created`, `watching`, `all`. Sabit yazmayın, listede ne geldiyse etiketi ve sayısıyla onu gösterin.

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
    "hold_reasons": [ { "value": "awaiting_parts", "label": "Parça / tedarik bekleniyor", "note_hint": null } ],
    "rejection_reasons": [ { "value": "duplicate", "label": "Mükerrer talep" } ],
    "exemption_reasons": [ { "value": "supplier", "label": "Tedarikçi gecikmesi" } ]
  }
}
```

- Tüm seçimli alanlar `{ value, label }` biçimindedir: `label` gösterilir, `value` geri gönderilir.
- `form_fields[].type`: `text`, `textarea`, `number`, `select`, `date` (YYYY-MM-DD), `checkbox`.
- `resolve_location_requirement`: aynı kural, Çözüldü formu için.
- `location_requirement`: `hidden` ise bölge/lokasyon sorulmaz, `optional` ise sorulur, `required` ise zorunludur.
- Her şirketin bölgeleri ayrıdır ve isimler tekrarlayabilir ("Depo", "Ofis"). Bölge seçimini `company` başlıkları altında gruplayarak gösterin. Liste, kişinin kendi şirketi (`own_company_id`) önde gelecek şekilde sıralı gelir. Çözümde ise `/options` içindeki `resolve.requester_company_id` şirketini öne alın.

### `GET /tickets`

| Parametre | Açıklama |
|---|---|
| `tab` | `/me` içindeki sekme anahtarı (boşsa `default_tab`) |
| `status[]` | Durum değerleri (birden fazla olabilir) |
| `priority`, `ticket_type_id`, `team_id` | Filtreler |
| `sla_breached` | `1`: yalnızca süresi geçenler, `0`: geçmeyenler |
| `created_from`, `created_to` | Açılış tarihi aralığı (YYYY-MM-DD) |
| `search` | Talep no, konu ya da açıklamada arama |
| `page`, `per_page` | Sayfalama (`per_page` en fazla 50, varsayılan 20) |

```json
{
  "data": [
    {
      "id": 42,
      "ticket_no": "TKT-2026-00042",
      "title": "Muhasebe yazıcısı çıktı vermiyor",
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
      "notes_count": 4,
      "new_notes_count": 1,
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
| `paused` | Süre durdu: beklemede ya da ekipte şu an çalışan yok (`label` sebebi söyler: "Durdu · …" / "Çalışma saati dışı · süre durdu · …") | `label` + çubuk (geri sayım yok) |
| `on_time` / `breached` / `exempted` | Çözüldü ya da kapandı, sonuç belli | yalnızca `label` |
| `none` | İptal ya da ret | **SLA alanını hiç göstermeyin** |

Süre işlemiyorsa (`running` ve `paused` dışında) `due_at`, `remaining_minutes`, `percent` ve detaydaki `sla_cycle` **null** gelir. Sorumlu için `assignee_label` gösterin; null ise satırı gizleyin.

### `GET /tickets/{id}`

Liste alanlarına ek olarak:

| Alan | Açıklama |
|---|---|
| `description_text` | Açıklama (düz metin). Zengin gösterim için `description_html` |
| `seen_by_team_at` | Ekipten (amir, üye ya da sorumlu) birinin talebi ilk açtığı an (ISO 8601) ya da null. Talep sahibine "Ekip gördü" diye gösterilebilir. Talebi uygulamada açmak da görüntüleme sayılır (18.12) |
| `custom_fields` | `[{ key, label, value }]`. Ekranda `label` gösterilir; `key` teknik addır, gösterilmez |
| `area`, `sub_area`, `topic` | `{ id, name }` ya da null. `topic` ekibin çözüm **kategorisi**dir (talebin konusu `title`) |
| `resolution_notes` | Çözüm notu; yalnızca talep Çözüldü ya da Kapatıldı iken dolu. "Çözülmedi" ya da yeniden açılmadan sonra null (eski not `history`'de) |
| `hold` | Beklemedeyse `{ reason, since, note, waits_for_requester, history_id, can_answer }`. `waits_for_requester` true ise talep sahibine soru sayfanın üstünde gösterilmeli; `can_answer` true olan kişi (yalnızca talep sahibi) **Cevap Ver** ile `comment` + `parent_id` = `history_id` gönderir. Diğerleri soruyu görür, cevaplayamaz |
| `sla_response` | İlk müdahale: `{ state, label, tone }` ya da null (gösterilmez). `state`: `waiting`, `overdue`, `met`, `late` |
| `sla_cycle` | Süre işlerken tarihler: `response_due_at`, `resolution_due_at`, `paused`, ihlal bilgileri. İşlemiyorsa null |
| `assignee_sla` | Sorumlunun **kendi** kalan süresi: `{ label, tone, remaining_minutes, late }` ya da null (yalnızca sorumluya ve amire gelir). Performansa yalnızca bu yazılır |
| `satisfaction_score` | Memnuniyet puanı (1–5) ya da null |
| `closed_at`, `reopen_until` | Kapanış anı ve "Yeniden Aç"ın son günü ya da null (düğmeyi yine `actions` belirler) |
| `assignments` | Talebi kimin ne zaman tuttuğu: `[{ employee, self_assigned, started_at, ended_at, end_reason }]`. Gösterilmesi isteğe bağlı |
| `watchers` | Bilgi verilen kişiler (CC): `{ id, name, can_remove }`. "Bilgilendirilecek Kişiyi Çıkar"da yalnızca `can_remove` true olanları sunun |
| `history` | Durum geçmişi ve yorumlar: `{ id, parent_id, edited_at, can_reply, can_edit, from_status, to_status, by, note, is_comment, at }` (eskiden yeniye). `parent_id` dolu olanlar o notun altına cevaptır (tek seviye); `edited_at` doluysa notun yanında "düzenlendi" gösterin. Adımı vekalet yetkisiyle yaptıysa `by` "Ad Soyad (Amir Adı adına)" biçimindedir. `is_comment` true ise yorum balonu; değilse durum değişikliğidir ve `note` o adımın gerekçesidir (ör. iptal nedeni) |
| `attachments` | `{ id, name, mime_type, size, url }`. `url` 15 dakika geçerlidir, ekran açılınca yeniden alın |
| `exemptions` | SLA muafiyet talepleri (eskiden yeniye): `{ status, reason, note, requested_by, requested_at, decided_by, decided_at, decision_note }`. Yalnızca ekip, amir/vekil, atanan kişi ve onaylayıcılar için dolu; talep sahibi ve bilgi verilecek kişiler için boş liste. Geçmişte "SLA muafiyeti istendi / onaylandı / reddedildi" satırı olarak gösterin |
| `actions` | **Kişinin şu an yapabileceği adımlar.** Sadece bunlar için buton gösterin. Not kutusunu da yalnızca `comment` varsa gösterin: iptal ve ret sonrası not eklenemez |

Kişinin göremediği bir talep `404` döner.

### `POST /tickets` – Talep aç

`multipart/form-data` (ek yoksa JSON da olur):

| Alan | Zorunlu | Açıklama |
|---|---|---|
| `team_id` | ✔ | Seçilen tipin `teams` listesinden |
| `priority` | ✔ | `priorities[].value` |
| `title` | önerilir | Konu: talebin kısa özeti, en fazla 150 karakter. Panelde zorunlu; listede, talep sayfasında ve bildirimlerde başlık olarak görünür. API'de isteğe bağlı, eski uygulama göndermezse talep konusuz açılır (18.12) |
| `description` | ✔ | Düz metin, 10–10.000 karakter |
| `area_id`, `sub_area_id` | tipe göre | `location_requirement` = `required` ise zorunlu |
| `custom_fields[<key>]` | alana göre | `form_fields[].required` olanlar zorunlu |
| `watchers[]` | tipe göre | CC kişileri (`/watcher-candidates`); `cc_required` ise en az bir kişi (`notify_manager` ile eklenen yönetici de sayılır) |
| `notify_manager` | – | `true`: `/me` içindeki `managers` talebe CC olarak eklenir |
| `request_approval` | – | `true`: seçimler onay istemese de talep önce yöneticinin onayına gider (kural onay istiyorsa zaten gider; azaltılamaz) |
| `attachments[]` | – | En fazla 5 dosya: jpeg, png, webp, pdf; her biri en fazla 10 MB |

Uygulama göndermeden önce kısa bir onay göstersin (ekip, öncelik, bilgilendirilecekler); panel de böyle yapıyor, çünkü talep açılınca ekibin süresi başlar.

Başarılıysa `201` ile talebin detayı döner (`data`) ve `message` alanında "Talebiniz oluşturuldu: TKT-…" yazar.

### `GET /watcher-candidates?search=ali`

CC olarak eklenebilecek kişiler (en fazla 30): `[{ id, name, label }]`.

### `GET /tickets/{id}/options`

Sadece kişinin yapabildiği adımların seçeneklerini döner:

```json
{
  "data": {
    "assignees": [ { "id": 120, "name": "Ayşe Kaya", "label": "Ayşe Kaya (VİALAND)", "signed_in": true } ],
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

> **Güncellenmemiş uygulama (başlık yok):** sunucu 17.12.2026 öncesi davranışı korur: `actions` yalnızca eski adımlar; `hold` için `note` boş gelebilir (geçmişe "Mobil uygulamadan; not girilmedi." yazılır); "Onay Bekliyor" (18) durumu listelerde ve `lookups.statuses`'ta yoktur, `/me` sekmelerinde onay sekmeleri yoktur; bir talep yine de 18 ise `status` `{ value: 10, label: "Onay Bekliyor" }` gelir; `sla.state` hiç `idle` olmaz (`paused` + açıklayıcı `label`). Talep sahibinden bilgi beklenirken talep sahibinin yazdığı her not bekleyen soruya cevap sayılır (yeni uygulamada yalnızca Cevap Ver).
>
> **Yeni adımlar için başlık:** `add_watchers`, `remove_watcher`, `release`, `approve`, `decline_approval`, `override_approval` adımları ancak istekte `X-Client-Features: steps-v2` başlığı varsa `actions` listesinde gelir. Başlık yoksa uygulama yalnızca eski adımları görür; güncellenmemiş uygulama tanımadığı bir adımla karşılaşmaz. Bu adımları ekleyince başlığı gönderin.

| action | Buton | Gövde |
|---|---|---|
| `self_assign` | Üzerime Al (talep doğrudan Devam Ediyor olur; ayrıca `start_work` gerekmez) | – |
| `assign` | Ata | `employee_id` ✔ (`options.assignees`; `signed_in: false` olan kişi sisteme hiç girmemiştir, `label` bunu "⚠ henüz giriş yapmadı" diye gösterir; `label` İK çalışma planına göre "· vardiya dışı · sonraki vardiya yarın 08:30" ya da "· izinde" ekini de taşır, olduğu gibi gösterin; o gün tam gün izinde olan kişi listede hiç gelmez), `note` |
| `start_work` | İşleme Al | – |
| `hold` | Beklet | `reason` ✔ (`lookups.hold_reasons[].value`), `note` ✔ (neyin beklendiği; `note_hint` doluysa alanın altında gösterin) |
| `resume` | Devam Et | – |
| `resolve` | Çözüldü | `note` ✔, `topic_id` = çözüm **kategorisi** (`topic_required` ise ✔; liste talep tipine göre gelir), `area_id`, `sub_area_id` |
| `confirm` | Onayla | `satisfaction` (1–5, isteğe bağlı), `comment` (puan 1 ya da 2 ise ✔) |
| `reject_resolution` | Çözümü Reddet | `reason` ✔ |
| `reopen` | Yeniden Aç | `reason` ✔ |
| `comment` | Not Ekle; `parent_id` ile bir notun altına cevap (Yanıtla). **Cevap Ver:** talep sahibinden bilgi beklenirken `parent_id` = `hold.history_id` gönderilirse talep kendiliğinden Devam Ediyor olur. `steps-v2` başlığı olmayan (eski) uygulamada talep sahibinin her notu bu cevap sayılır (18.12) | `note` ✔, `parent_id` |
| `edit_note` | Kendi notunu düzelt (yazdıktan sonra 15 dakika, cevap yazılmadıysa; hangi notun düzeltilebileceğini `history[].can_edit` söyler; `actions` listesinde çıkmaz) | `history_id` ✔, `note` ✔ |
| `transfer` | Aktar (ekip amiri, "Başka ekibe aktarma" vekili ya da sistem yöneticisi; Açık, Atandı, Devam Ediyor ya da Beklemede iken; beklemede aktarılınca bekleme biter) | `team_id` ✔ (`options.transfer_teams`), `reason` ✔ |
| `reject` | Reddet | `reason` ✔ (`rejection_reasons`), `note` |
| `request_exemption` | SLA Muafiyeti İste | `reason` ✔ (`exemption_reasons`), `note` ✔ |
| `cancel` | İptal Et | `reason` ✔ |
| `approve` | Onayla (onaycı ya da vekili) | `note` – , `escalate` – (true: 1. kademe onaycı talebi üst onaya da gönderir) |
| `decline_approval` | Reddet (onaycı ya da vekili) | `reason` ✔ |
| `override_approval` | Onaycı adına karar ver ("Yönetici müdahalesi" yetkisi) | `decision` ✔ (`approve` / `decline`), `reason` ✔, `escalate` – |
| `release` | Havuza Bırak (talebi tutan kişi, ekip amiri, "Atama ve devretme" vekili ya da sistem yöneticisi; Atandı veya Devam Ediyor iken) | `reason` ✔ |
| `add_watchers` | Bilgilendirilecek Kişi Ekle (talep sonuçlanmadan: talep sahibi, ekip amiri, sistem yöneticisi ve talebi üzerinde tutan kişi; vekalet bu hakkı vermez) | `watchers[]` (`/watcher-candidates`), `notify_manager` (yalnızca talep sahibi: `/me` içindeki `managers` eklenir); en az biri ✔ |
| `remove_watcher` | Bilgilendirilecek Kişiyi Çıkar (talep sahibi, amir, sistem yöneticisi herkesi; talebi tutan kişi yalnızca kendi eklediklerini) | `employee_id` ✔ (`watchers` içinde `can_remove` olan); CC zorunlu tipte son kişi çıkarılamaz |

Yanıt:

```json
{ "message": "İşlem tamamlandı.", "data": { "...": "talebin güncel detayı" } }
```

`data: null` gelirse kişi talebi artık göremiyordur (ör. başka ekibe aktarıldı). Bu durumda listeye dönün.

### `POST /devices` / `DELETE /devices`

```json
{ "token": "<FCM registration token>", "platform": "ios" }
```

> **Telefon bildirimleri bu kayda bağlı değildir.** Talep ekranları GYS uygulamasının içinde çalıştığı için bildirim, GYS bildirim servisine kişinin Keycloak kimliğiyle (`UserId`) gönderilir. Telefonu GYS'ye GYS uygulaması kaydeder (`/api/devices/mobile/register`). Kişi GYS uygulamasına giriş yapmış olduğu sürece bildirim telefonuna düşer; bu uç yalnızca geriye dönük uyumluluk için durur.

- `token`: GYS Firebase projesinin (`gys-notification-e1e3a`) **FCM** token'ı. Expo token'ı (`ExponentPushToken[…]`) kaydedilmez.
- `platform` (isteğe bağlı): `ios` ya da `android`.
- Girişte ve her açılışta `POST`, çıkışta `DELETE`. 60 gün yenilenmeyen cihaz pasife alınır.

Gelen bildirimin `data` alanı (tüm değerler metindir):

```json
{ "source": "ticket", "type": "assigned", "ticket_id": "42", "ticket_no": "TKT-2026-00042" }
```

| `type` | Kime | Ne zaman |
|---|---|---|
| `sla_response_risk` / `sla_response_breached` | Sorumlu (aşımda amir de); sorumlu yoksa amir ve talebi alabilen üyeler | İlk yanıt süresinin uyarı eşiği / tamamı |
| `sla_resolution_risk` / `sla_resolution_breached` | Aynı | Çözüm süresinin uyarı eşiği / tamamı |
| `sla_escalated` | Yetkili yöneticiler | Aşımın üzerinden 4 saat geçti, hâlâ açık |
| `opened`, `transferred`, `returned_to_pool` | Amir | Yeni / aktarılan / havuza dönen talep |
| `assigned`, `resolution_rejected`, `reopened` | Sorumlu (yeniden açılanda sorumlu yoksa amir) | Atandı / çözüm kabul edilmedi / yeniden açıldı |
| `held`, `resolved`, `rejected`, `cancelled` | Talep sahibi | Bilgi bekleniyor / çözüldü / reddedildi / iptal |
| `requester_replied` | Sorumlu | "Talep sahibinden bilgi bekleniyor" ile beklettiği talebe talep sahibi Cevap Ver ile cevap verdi (eski uygulamada: herhangi bir not yazdı); talep kendiliğinden devam ediyor |
| `comment` | Talebin ilgilileri | Yeni not |
| `watcher_added` | Talebe eklenen kişi | Bilgi verilecek kişi olarak eklendi |
| `approval_requested`, `approval_reminder` | Onaycı (ve vekili) | Onayını bekleyen talep / bir iş günü sonra günlük hatırlatma |
| `approval_overridden` | Asıl onaycı | Talep onun yerine yönetici müdahalesiyle karara bağlandı |
| `approval_approved`, `approval_declined` | Talep sahibi | Talep onaylandı ve ekibe ulaştı / onaylanmadı (gerekçe) |

Onay beklerken geri çekilen talep onaycıya yalnızca e-posta ve panel zili ile bildirilir (18.12); telefon bildirimi gitmez, uygulamada değişiklik gerekmez.

Uyarı eşiği panelden ayarlanır (varsayılan %80); uygulamada sabit yazmayın, `sla.tone` = `warning` aynı eşiği izler.

Geçmişte (`history[]`) `kind`: `watchers` kişi ekleme/çıkarma, `approval` onay kademesi, `transfer` başka ekibe aktarma (notun ilk satırı "Eski ekip → Yeni ekip", sonrası neden), `pool` havuza bırakma (18.12). Bunlar not değildir (`is_comment` = `false`).

Bekleme nedenleri panelden yönetilir; listeyi uygulamada sabit yazmayın, her açılışta `lookups.hold_reasons`'tan alın. Mevcut kodlar (`awaiting_parts` vb.) değişmedi.

Listede olmayan bir `type` gelirse de bildirimi gösterin ve `ticket_id` ile talebi açın.

**Bildirime dokununca:** `data.source` `"ticket"` ise uygulama doğrudan talep detayını `data.ticket_id` ile açmalı (`GET /api/v1/tickets/{ticket_id}`); yalnızca uygulamayı açmak yetmez. Uygulama kapalıyken gelen bildirimde de aynı yönlendirme yapılmalı (iOS: açılış bildirimi, Android: açılış intent'i). Talebi görme yetkisi yoksa (403/404) talep listesine dönülür.

## 4. Hatalar

Gövde her zaman şu biçimdedir: `{ "message": "...", "code": "..." }`. `message` kullanıcıya gösterilebilir.

| HTTP | code | Ne yapılmalı |
|---|---|---|
| 401 | `token_*` | Uygulamadan çıkış yapmayın. Mesajı talep ekranında "Tekrar dene" ile gösterin; yalnızca `token_expired` için token'ı bir kez yenileyip tekrarlayın (bkz. ACİL) |
| 403 | `person_not_found`, `person_inactive`, `account_inactive` | Mesajı talep ekranında gösterin, kullanıcı talep modülünde işlem yapamaz; uygulamadan çıkış yapmayın. Kullanım sırasında da gelebilir |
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
