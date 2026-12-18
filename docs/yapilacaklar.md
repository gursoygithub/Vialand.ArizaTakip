# Yapılacaklar

Talep Yönetim Sistemi · 18 Aralık 2026 itibarıyla. Hedef: en geç 25.12.2026 canlı.

## Bizim yapacaklarımız

| # | İş | Neden | Durum |
|---|---|---|---|
| 2 | **Test sitesini temizle:** pasif demo ekiplerdeki 9 bitmemiş test talebini iptal et (TKT-2026-00001, 02, 03, 07, 12, 14, 15, 16, 18) | Raporlar ve bildirimler karışmasın | Bekliyor |
| 4 | **Yayındaki eski sayfalar:** claude.ai'deki Mutabakat (17.11) ve Yönetici Özeti (17.11) eski kuralları anlatıyor → paylaşımı kapat. Kılavuz ve Performans sayfası repodaki güncel hâlle yeniden yayınlanacak | Yanlış bilgi yayılmasın | Paylaşımı kapatmak sende; yeniden yayın onayını bekliyor |
| 5 | **Test sitesini yeni sunucuya taşı** (172.23.43.115); prova kopyası hazır, temiz veriyle yeniden doldurulacak | Eski sunucu kapanacak | Yeni sunucunun Kafka erişimi bekleniyor |
| 6 | **Vardiya (canlı):** canlıda takvim topic'i ve izni | Test sitesinde 1.564 kişinin planı geliyor; ekip süresi artık vardiyalara göre | Canlı izni bekleniyor |
| 7 | **TM-05 formlarını sisteme gir:** ek form alanları, yetkiler, varsa ek lokasyonlar | Ekipler kuruldu, kalan tanımlar formdan gelecek | Formlar 16.12'de, giriş 19.12 |
| 8 | **Vekalet:** "Vekalet verebilir" yetkisini kimlerin alacağını belirle (Roller ekranı); test sitesinde dene. İleride: amir izindeyken ve vekaleti yokken bildirimleri İK'daki üst yöneticiye çıkarmak (vardiya ile) | Vekalet altyapısı hazır, yetki dağıtılmadı | İş analistine soruldu (17.12) |
| 9 | **Yetkileri dağıt (Roller › Özel yetkiler):** Yedek onaycı, Yönetici müdahalesi, hangi tip/konuların onay isteyeceği, Organizasyon Şeması'nı görecekler, SLA muafiyeti onaylayacaklar, Görüntüleyenleri görecekler (`ticket.viewers.view`; ekip amiri ve vekili kendi ekibinde zaten görür), ihlal üst bildirimi alacaklar, sistem uyarıları alacaklar, panel yöneticileri (tip, ekip, takvim). Ayrıca: sistem yöneticisi (super_admin) bütün yetkilere sahip olduğu için ihlal üst bildirimini ve muafiyet taleplerini de alır; istenmiyorsa yedek onaycıdaki gibi hariç tutulur | Şu an bu yetkiler yalnızca SA'da ve bizde; kimse onaylamazsa muafiyet bekler, ihlal kimseye çıkmaz | İş analistine soruldu (17.12) |
| 11 | **Yedekten geri yükleme denemesi:** önce test sitesinde, sonra production'da yedeği boş bir veritabanına geri yükleyip açılıyor mu bak | Yedek alınıyor ama geri yüklenebildiği hiç denenmedi | Test sitesinde şimdi yapılabilir |
| 12 | **Canlıya geçiş günü:** ilk çıkış test kısıtıyla (e-posta ve telefon yalnızca bize); birkaç deneme, deneme taleplerini kapat, kısıtı kaldır (kurulum 8. adım), sonra eski sistemi yeni kayda kapat, `arizatakip` adresini yeni sisteme yönlendir, mobil ekibe production adresini ver, kullanıcılara kısa duyuru ve kılavuz | Kullanıcılar eski yere talep açmaya devam etmesin | Canlıya geçişte |
| 13 | **Canlıdan sonraki ilk hafta:** e-posta ve telefon bildirimlerinin gerçek kişilere gittiğini, SLA uyarılarının ve İK akışının çalıştığını her gün kontrol et | Testte bildirimler yalnızca bize gidiyordu | Canlıya geçişte |

## Başkalarından beklenenler

| İş | Kimde | Not |
|---|---|---|
| Uygulama her açılışta ve token yenilendiğinde cihazı GYS'ye yeniden kaydetsin, çıkışta silsin | GYS mobil ekibi | Hesap değiştirince bildirim eski hesaba gidiyordu; çıkış-giriş ile düzeldi |
| Yönetici onayı: durum 18, `approval` alanı, `approve` / `decline_approval`, `request_approval`, `/me` → `approvers`, bildirimler `approval_*` | GYS mobil ekibi (Murat) | `docs/mobile-api.md` |
| Talep detayında `release` (Havuza Bırak) adımı, `reason` zorunlu | GYS mobil ekibi (Murat) | `docs/mobile-api.md` |
| Bekleme nedenlerini `lookups.hold_reasons`'tan almak (sabit liste değil), `note_hint`'i göstermek | GYS mobil ekibi (Murat) | `docs/mobile-api.md` |
| `self_assign` artık talebi Devam Ediyor yapar; `hold` için `note` zorunlu; yeni bildirim tipi `requester_replied` | GYS mobil ekibi (Murat) | `docs/mobile-api.md` |
| Talep ekranında `add_watchers` / `remove_watcher` adımları ve geçmişte `kind` = `watchers` satırları | GYS mobil ekibi (Murat) | `docs/mobile-api.md` |
| Cevap Ver (`comment` + `parent_id` = `hold.history_id`), Yanıtla (`parent_id`), Düzenle (`edit_note`), geçmişte `parent_id` / `edited_at` / `can_reply` / `can_edit` | GYS mobil ekibi (Murat) | `docs/mobile-api.md`; eski uygulama çalışır (orada her not cevap sayılır) |
| Talep formuna "Konu" alanı (`title`, en fazla 150 karakter; listede `title` da geliyor) | GYS mobil ekibi (Murat) | `docs/mobile-api.md`; isteğe bağlı, eski uygulama çalışır |
| Talep formuna "Yöneticimi bilgilendir" kutusu (`/me` → `managers`, gönderirken `notify_manager`) ve göndermeden önce kısa onay | GYS mobil ekibi (Murat) | `docs/mobile-api.md`; eski uygulama çalışmaya devam eder, alan isteğe bağlı |
| Vardiya belgesindeki 5 sorunun cevabı | GYS | `docs/vardiya-entegrasyonu.md` |
| `talep.gursoygrup.com.tr` DNS kaydı | IT | Production için |
| Keycloak'a production dönüş adresi (`https://talep.gursoygrup.com.tr/auth/callback`) | GYS | Production için |
| Yeni sunucudan Kafka'ya (10.50.24.20:9094) erişim | IT | Taşıma için |
| TM-05 tanım formları | Birim yöneticileri | Son gün 16.12 |

## Senin yapacakların

- Eski arıza takip sistemindeki açık talepleri orada kapatmak.
- Canlıya geçişte S3'teki test yedeklerini temizlemek.

## Tamamlananlar (son günler)

- **Barzaj düzeltmeleri:** Beklemedeki talep artık başka ekibe aktarılabiliyor (bekleme biter, süresi sayılmaz). Bilgilendirilecek Kişi Ekle/Çıkar: talep sahibi, amir ve sistem yöneticisi herkesi; talebi tutan kişi ekler ve yalnızca kendi eklediklerini çıkarır; hiçbir vekalet açmaz (mobilde `watchers[].can_remove`). Ekibin çözüm konusu artık "Kategori" (talebin "Konu"su ile karışıyordu). Çözüm notu yalnızca Çözüldü/Kapatıldı iken görünüyor; birden fazla çözümde "N kez çözüldü, notlar Hareketler'de" bağlantısı; mobilde `resolution_notes` aynı kural (18.12).
- **Notlar konuşma oldu:** Yanıtla (cevap notun altında, tek seviye, not sahibine bildirim); kendi notunu 15 dk içinde ve cevap yazılmadıysa Düzenle ("düzenlendi" işareti, eski hali amir ve sistem yöneticisi görür); gerekçeler ve onay notları düzenlenmez, not silinmez. **Bekletmeden çıkış:** talep sahibinden bilgi beklenirken soru özet kartında bantta ve ekranın altında sabit "Cevap Ver" ile durur; yalnızca talep sahibinin Cevap Ver'i talebi devam ettirir, düz not ettirmez; nedeni talebi gören herkes görür. Eski mobil uygulamada talep sahibinin her notu cevap sayılmaya devam eder (18.12).
- **Hata düzeltmesi:** "Çözüldü Yap" MySQL'de 500 veriyordu (16.12'den beri; `ticket_sla_pauses.kind` 20 karakter, `awaiting_confirmation` 21) → sütun 32. Disk uyarısı görevi her saat log'a "failed" yazıyordu → düzeltildi. Testler artık sabit değerlerin sütunlara sığdığını, zamanlanmış görevlerin başarılı döndüğünü ve her bildirimin e-posta/zil olarak oluştuğunu denetliyor (18.12).
- **Görüntüleyenler:** talebi kim, ilk/son ne zaman, kaç kez açtı (panel ve mobil); kartı amir ve vekil kendi ekibinde, sistem yöneticisi ve "Görüntüleyenleri görme" yetkisi olanlar görür, talep sahibi "Ekip gördü · saat" görür; 90 gün saklanır (`system:prune`). Mobil detayda `seen_by_team_at`. **Bildirimden ilgili bölüme:** zil, e-posta ve masaüstü bildirimi sayfayı Hareketler / Yönetici Onayı / SLA bölümünde açar ve bölümü vurgular (18.12).
- **Konu her talebin standart alanı:** Yeni Talep'te zorunlu (en fazla 150 karakter); listede talep numarasının altında ve aramada, talep sayfasının başında, e-posta konusunda ve bildirimde. Tiplerdeki eski "Konu" ek alanı migration ile talebin konusuna taşındı. Mobil API'de `title` isteğe bağlı (eski uygulama bozulmaz). Liste sütunları gizlenebilir (18.12).
- **Talep detay sayfası yenilendi:** üstte özet kartı (konu, tür, durum, öncelik, kimde, kalan süre ve süre çizgisi), solda talep / ekler / Hareketler (konuşma görünümü), sağda Kişiler ve SLA; kısa açıklama başlıkta bir kez görünür, dosya adları okunur (`Ekran%20Resmi` → `Ekran Resmi`), açık ve koyu temada denendi (18.12).
- **Bildirim kontrolü:** onay beklerken geri çekilen talep onaycıya ve vekiline "geri çekildi" olarak bildiriliyor (önceden sessizdi); admin geri çekerse talep sahibine de gidiyor. İhlal üst bildirimi pasif kullanıcılara gitmiyor (18.12).
- **Vekalet:** "Veren" listesinde ekip amiri olmayan İK yöneticileri ve yedek onaycılar da var (yalnızca "Talep onayı" verebilirler). Yönetici müdahalesi penceresinde örnek isim yerine o anki onaycının adı (18.12).
- **Yönetici müdahalesi** (`ticket.approval.override`): yetkili kişi onaycı adına onaylar ya da reddeder, gerekçe zorunlu, kayıtta ve onaycıya bildirimde görünür. **Özel yetkiler Türkçe** (Roller ekranında ad, açıklama, kod). **Disk koruması:** kurulumda disk kontrolü, %90'da günde bir uyarı, kurulum sonrası eski imaj/önbellek temizliği. **Eski mobil uygulama korunuyor:** `X-Client-Features: steps-v2` göndermeyen uygulama eski adımları ve durumları görür (17.12).
- **Yönetici onayı:** talep tipinde ve konuya göre (yok / 1. kademe / 1. ve 2. kademe); onaycılar İK'daki 1. ve 2. kademe yönetici, yoksa yedek onaycı (`ticket.approval.fallback`), o da yoksa sistem yöneticisi. Onay beklerken ekip görmez, süre işlemez; son onayla süre başlar. 1. kademe "üst onaya gönder", talep sahibi "yöneticimin onayına gönder" diyebilir; kimse azaltamaz. Vekalette "Talep onayı" yetkisi; günlük hatırlatma; "Onayımı Bekleyenler" ve admin için "Onay Bekleyenler" sekmeleri. **Organizasyon Şeması** ekranı (17.12).
- **Havuza Bırak** talep sayfasında (talebi tutan ya da amir, gerekçeyle); mobil `release`. Pasif ekibin amirliği yalnızca o ekipte açık talep kaldıkça geçerli (17.12).
- **Ekip SLA'sı vardiyalara göre:** ekibin süresi, ekipten (amir dahil) en az bir kişinin İK planına göre çalıştığı saatlerde işler; plan yoksa ekip takvimi. Plan değişince açık taleplerin son tarihleri yenilenir (geçmiş ihlal değişmez). Ekranda "Çalışma saati dışı" ve "Vardiya dışı · süre durdu" (17.12).
- **Bekleme nedenleri panelden** (Talep Ayarları › Bekleme Nedenleri): ad, ipucu, sıra, aktif/pasif, "talep sahibini bekler"; silinmez, pasife alınır; sistem nedeni kapatılamaz. Mevcut kodlar aynı kaldı (17.12).
- **Üzerime Al** tek adım: talep doğrudan Devam Ediyor, yanıt süresi durur; talep sahibine tek bildirim. **Beklet**: her nedende not zorunlu, pencerede kural yazıyor; "talep sahibinden bilgi" bekletmesinde talep sahibi not yazınca talep kendiliğinden devam eder (17.12).
- Talep sürerken **Kişi Ekle / Kişi Çıkar** (talep sahibi ve amir; geçmişte görünür, eklenene bildirim). Bildirim metinleri okuyana göre: talep sahibi "Talebiniz alındı", CC "Bilgilendirildiğiniz yeni talep" (önceden herkese "Ekibinize yeni talep, atayın" gidiyordu). CC satırındaki fazla "—" kalktı (17.12).
- Talep açarken **onay ekranı** (tip, ekip, öncelik, bilgilendirilecekler) ve **"Yöneticimi bilgilendir"** (İK'daki yönetici CC olur; mobil API'de `notify_manager`, `/me` içinde `managers`). Kılavuz ve performans PDF'i güncellendi (17.12).
- Production ayar kontrolü: ilk çıkış test kısıtıyla, push log'u ayrı dosyada (`push-*.log`) (16.12).

- Ekipler İK birimlerine bağlandı; üyeler İK'dan otomatik geliyor.
- 3 talep tipi, 15 ekip ve Tema Park lokasyonları kuruldu.
- Kurumsal e-postası olmayanlar ekibe eklenebiliyor; seçerken uyarı çıkıyor.
- İşlem geçmişinde ve kenara alınan İK mesajlarında TC/parola özeti yok; kaynağında durduruldu, eskiler temizlendi (16.12, test sitesinde 0 doğrulandı). Boş İK güncelleme kayıtları da artık oluşmuyor.
- Web ve telefon bildirimleri GYS üzerinden çalışıyor (tek Firebase projesi `gys-notification-e1e3a`); dokununca talep açılıyor (16.12, Murat ile denendi). Her gönderim `message_id` ile log'da.
- İK çalışma takvimi test sitesinde okunuyor; SLA kişinin vardiyasına göre sayılıyor, atama listesinde vardiya/izin, personel sayfasında 7 günlük plan, ekip sayfasında bugünkü durum.
- Vekalet sistemi, kişi kartı, gece temizliği (`system:prune`) hazır.
- Muafiyeti onaylanan gecikme artık "Muaf tutuldu" olarak gri görünüyor.
- Okunmamış bildirimler belirgin, sayaç kırmızı.
- `sa` hesabına not bildirimi gitmeme hatası düzeltildi.
- TM-05 formu ve vardiya belgesi hazırlandı.
