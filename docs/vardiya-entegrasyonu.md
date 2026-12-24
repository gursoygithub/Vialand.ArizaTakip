# Talep Yönetim Sistemi: SLA hesabı ve vardiya verisi

> **Güncel durum (24.12.2026): tamamlandı, test ve canlı sistemde çalışıyor.** GYS.HR çalışma takvimi (`hr.work-calendar.changed.v1`, `gys.hr.dev.work-calendar.v1`) 5 dakikada bir okunur; canlıda 1.572 kişinin planı var. **Kişinin süresi** yalnızca kendi çalışma saatlerinde, **ekibin süresi** ekipten en az bir kişi çalışırken işler. Atama listesi ve havuz bildirimleri kimin çalıştığını bilir; tam gün izinde elinde iş olan için amire hatırlatma gider. Bitmiş işler geriye dönük yeniden hesaplanmaz, gerekirse muafiyet kullanılır. 7. bölümdeki soruların cevapları bu yayınla verildi. Aşağısı ilk tasarımdır, tarihçe olarak durur.

GYS ekibi için. Talep sisteminin süreyi nasıl saydığını, vardiyanın bu hesaba nereden gireceğini ve sizden hangi veriyi beklediğimizi anlatır.

## 1. Kısaca

- Her talepte **iki ayrı süre** tutulur: **ekibin süresi** ve **işi yapan kişinin süresi**.
- İkisi de yalnızca **çalışma zamanında** ilerler. Çalışma zamanını bugün ekibin takvimi belirliyor. Şu an tüm ekipler 7/24.
- Vardiya geldiğinde:
  - **Kişinin süresi** yalnızca **o kişinin vardiyasında** işleyecek.
  - **Ekibin süresi** yalnızca **ekipten en az bir kişi vardiyadayken** işleyecek.
- Bunun için bize gereken: **kişi bazında, tarih ve saat aralığı olarak vardiya ve izin bilgisi.**

## 2. Talep durumları ve sürenin işleyip işlemediği

| Durum | Ne demek | Ekibin süresi | Kişinin süresi |
|---|---|---|---|
| Açık | Talep ekibe geldi, henüz kimseye verilmedi | İşler | Yok (iş kimsede değil) |
| Atandı | İş bir kişiye verildi, henüz başlanmadı | İşler | İşler |
| Devam ediyor | Kişi işe başladı | İşler | İşler |
| Beklemede | Parça, bilgi, onay ya da dış firma bekleniyor | **Durur** | **Durur** |
| Çözüldü | Talep sahibinin onayı bekleniyor | **Durur** | **Durur** |
| "Çözülmedi" | Talep sahibi çözümü reddetti, iş geri döndü | Kaldığı yerden devam eder | Kaldığı yerden devam eder (az kaldıysa hedefin %25'i kadar ek süre) |
| Kapandı / İptal / Reddedildi | Talep bitti | Durur | Durur |

## 3. Süreler neyi ölçer?

| Süre | Ne zaman başlar | Ne zaman biter |
|---|---|---|
| Ekip, **ilk yanıt** | Talep ekibe ulaşınca | Ekipten biri işe başlayınca |
| Ekip, **çözüm** | Talep ekibe ulaşınca | Talep "Çözüldü" denince |
| Kişi | İş kişiye verilince (süre tam olarak başlar) | Kişi çözünce ya da iş başkasına verilince |

- **Hedef süreler** ekip ve önceliğe göre tanımlıdır. Örneğin acil için 15 dk yanıt, 2 saat çözüm. Hepsi **çalışma dakikası** olarak sayılır.
- **Başka ekibe aktarılan talep:** Yeni ekipte süre baştan başlar.
- **İş el değiştirirse:** Her kişi yalnızca iş kendisindeyken geçen süreden sorumludur.

## 4. Çalışma zamanı bugün nasıl belirleniyor?

- **Ekip takvimi:** Her ekibin bir çalışma takvimi olabilir; haftanın her günü için başlangıç ve bitiş saati, resmi tatillerde durup durmayacağı.
- **Takvimi olmayan ekip:** 7/24 sayılır. Şu an bütün ekipler böyle.
- **Takvim ekibin tamamı için:** Kim o gün çalışıyor, kim izinli, sistem bilmiyor.

Bu yüzden bugün izindeki ya da vardiyası bitmiş birine verilen iş, onun süresinden yiyor. Bunu şimdilik amirin elle açtığı **"SLA muafiyeti"** ile (nedeni: *izinli / vardiya dışı*) düzeltiyoruz.

## 5. Vardiya gelince ne değişecek?

| Konu | Bugün | Vardiya ile |
|---|---|---|
| Kişinin süresi | Ekip takviminde işler | Yalnızca **kişinin vardiyasında** işler; izinli ve vardiya dışı saatler sayılmaz |
| Ekibin süresi | Ekip takviminde işler | Ekipten **en az bir kişi vardiyadayken** işler |
| İş verme | Herkese verilebilir | Vardiyada olmayan ya da izinli kişiye verirken uyarı çıkar |
| "Havuzda iş var" ve süre uyarıları | Ekibin tüm üyelerine | Yalnızca **o an vardiyada olanlara** |
| "İzinli / vardiya dışı" muafiyeti | Elle istenir | Gerek kalmaz, süre zaten işlemez |

**Vardiya bilgisi olmayan kişi ya da gün:** Bugünkü gibi ekip takvimi kullanılır. Veri eksik olsa da sistem durmaz.

**Geriye dönük değişiklik:** Geçmiş bir günün vardiyası ya da izni sonradan değişirse, o güne denk gelen süreleri yeniden hesaplarız. Bu yüzden değişikliklerin geçmiş tarihli de gelebilmesi gerekiyor.

## 6. Sizden beklediğimiz veri

**Her kişi için, her gün:**

| Alan | Açıklama | Zorunlu |
|---|---|---|
| `personnelId` | Personel akışındakiyle aynı kimlik | Evet |
| `date` | Vardiyanın ait olduğu gün (`yyyy-MM-dd`) | Evet |
| `start`, `end` | Vardiyanın başlangıç ve bitişi, saat dilimiyle (ISO 8601). Gece yarısını geçebilir (ör. 22:00 → ertesi gün 06:00) | Evet |
| `type` | Çalışma, hafta tatili, yıllık izin, rapor, mazeret izni… | Evet |
| `breaks` | Mola aralıkları | Hayır (gelmezse sayılmaz) |

**Ayrıca:**
- **Aynı güne birden fazla vardiya** gelebilir (bölünmüş vardiya).
- **İzinler** tarih ve saat aralığı olarak gelmeli: tam gün ya da yarım gün.
- **Değişiklik ve iptal:** Her değişiklik ayrı bir olay olarak gelmeli. Personel akışındaki gibi `eventId`, `occurredAt` ve `tenantId` alanları olsun.
- **İlk yükleme:** Bugünden geriye en az **60 gün**, ileriye planlandığı kadar.
- **Yayın yolu:** Kafka, personel akışı gibi. `gys.hr.dev.events.v1` içinde ayrı bir `eventType` olabilir ya da ayrı bir topic. Okuma izni `gys_ticket_hr` hesabına.

**Gerekmeyenler:** Ücret, puantaj tutarı, fazla mesai hesabı ve kişisel bilgiler. Kimlik dışında ad, TC gibi alanlar gerekmez.

## 7. Sizden cevap beklediğimiz sorular

1. Vardiya **kişi bazında mı** tutuluyor, yoksa birim ya da ekip için bir vardiya şablonu atanıp kişiler ona mı bağlanıyor? İkincisiyse şablon ve atama ayrı ayrı gelebilir mi?
2. İzinler (yıllık, rapor, mazeret) vardiyayla **aynı akışta** mı, ayrı mı?
3. Planlanan vardiya ile **gerçekleşen** (kart okutma) ayrı mı tutuluyor? Bizim için **planlanan** yeterli.
4. Vardiya **ileriye ne kadar** planlanıyor, **geriye dönük** değişiklik yapılabiliyor mu?
5. Test ortamına ne zaman örnek veri düşebilir?

## 8. Şu an çalışan ekipler

Tema Park (İnşaat, Elektrik, Mekanik, Peyzaj, Ünite Bakımı, Görsel), Venezia ve Vialand AVM (Elektrik, Mekanik, İnşaat), BT (Sistem Destek, Yazılım, ERP). Üyeler İK organizasyon birimlerinden kendiliğinden geliyor. Vardiya verisinin öncelikle **Tema Park** ve **AVM teknik** birimlerindeki personel için gelmesi yeterli.

---
*Talep Yönetim Sistemi · 14 Aralık 2026. Hedef süreler, ek süre oranı (%25) ve uyarı eşiği (%80) panelden değiştirilebilir; burada başlangıç değerleri yazılıdır.*
