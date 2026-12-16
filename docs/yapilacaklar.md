# Yapılacaklar

Talep Yönetim Sistemi · 16 Aralık 2026 itibarıyla. Hedef: en geç 25.12.2026 canlı.

## Bizim yapacaklarımız

| # | İş | Neden | Durum |
|---|---|---|---|
| 1 | **İşlem geçmişini temizle:** TC ve parola özetlerini kaynağında kayda almamak; mevcut kayıtları silmek; İK güncellemelerinin gereksiz kayıtlarını durdurmak | 1.577 kayıtta TC, 5 kayıtta parola özeti var; her İK güncellemesi binlerce boş kayıt üretiyor. Production'a taşınmamalı | Bekliyor |
| 2 | **Test sitesini temizle:** pasif demo ekiplerdeki 9 bitmemiş test talebini iptal et (TKT-2026-00001, 02, 03, 07, 12, 14, 15, 16, 18) | Raporlar ve bildirimler karışmasın | Bekliyor |
| 3 | **Production hazırlığı:** `PUSH_VIA_GYS` ve Firebase web değerlerinin production ayarlarına geçtiğini kontrol et; kurulum belgesini son haline getir | Production test sitesinin ayarlarından üretiliyor | Bekliyor |
| 4 | **Yayındaki iki sayfa:** kullanım kılavuzu ve 17 Kasım mutabakatı herkese açık ve eski kuralları anlatıyor; güncelle ya da kapat | Yanlış bilgi yayılmasın | Karar bekliyor |
| 5 | **Test sitesini yeni sunucuya taşı** (172.23.43.115); prova kopyası hazır, temiz veriyle yeniden doldurulacak | Eski sunucu kapanacak | Yeni sunucunun Kafka erişimi bekleniyor |
| 6 | **Vardiya entegrasyonu (2. aşama):** canlıda takvim topic'i ve izni; GYS'nin açık sorularının cevabı | Test sitesinde 1.564 kişinin planı geliyor; canlı için ayrı topic/izin gerekir | Canlı izni bekleniyor |
| 7 | **TM-05 formlarını sisteme gir:** ek form alanları, yetkiler, varsa ek lokasyonlar | Ekipler kuruldu, kalan tanımlar formdan gelecek | Formlar 16.12'de, giriş 19.12 |
| 8 | **Vekalet:** "Vekalet verebilir" yetkisini kimlerin alacağını belirle (Roller ekranı); test sitesinde dene. İleride: amir izindeyken ve vekaleti yokken bildirimleri İK'daki üst yöneticiye çıkarmak (vardiya ile) | Vekalet altyapısı hazır, yetki dağıtılmadı | Yetki dağıtımı bekliyor |
| 9 | **Yetkileri dağıt:** SLA muafiyeti onaylayacaklar, ihlal üst bildirimi alacaklar, sistem uyarıları alacaklar, panel yöneticileri (tip, ekip, takvim) | Şu an bu yetkiler yalnızca SA'da ve bizde; kimse onaylamazsa muafiyet bekler, ihlal kimseye çıkmaz | Kişiler belirlenmeli |
| 10 | **Mobil bildirim, son adım:** bildirime dokununca talebin açılmasını dene (uygulama açıkken, arka plandayken, kapalıyken; not ve atama bildirimiyle) | Bildirim telefona düşüyor; dokunma yönlendirmesi GYS'de yapıldı, doğrulanmadı | Denenecek |
| 11 | **Yedekten geri yükleme denemesi:** production'da ilk yedeği boş bir veritabanına geri yükleyip açılıyor mu bak | Yedek alınıyor ama geri yüklenebildiği hiç denenmedi | Production kurulumunda |
| 12 | **Canlıya geçiş günü:** eski sistemi yeni kayda kapat, `arizatakip` adresini yeni sisteme yönlendir, mobil ekibe production adresini ver, kullanıcılara kısa duyuru ve kılavuz | Kullanıcılar eski yere talep açmaya devam etmesin | Canlıya geçişte |
| 13 | **Canlıdan sonraki ilk hafta:** e-posta ve telefon bildirimlerinin gerçek kişilere gittiğini, SLA uyarılarının ve İK akışının çalıştığını her gün kontrol et | Testte bildirimler yalnızca bize gidiyordu | Canlıya geçişte |

## Başkalarından beklenenler

| İş | Kimde | Not |
|---|---|---|
| Bildirime dokununca talebin açılması (`data.source = "ticket"` → `data.ticket_id`) | GYS mobil ekibi | Telefon bildirimi 16.12.2026'da çalıştı; dokununca yalnızca uygulama açılıyor |
| Vardiya belgesindeki 5 sorunun cevabı | GYS | `docs/vardiya-entegrasyonu.md` |
| `talep.gursoygrup.com.tr` DNS kaydı | IT | Production için |
| Keycloak'a production dönüş adresi (`https://talep.gursoygrup.com.tr/auth/callback`) | GYS | Production için |
| Yeni sunucudan Kafka'ya (10.50.24.20:9094) erişim | IT | Taşıma için |
| TM-05 tanım formları | Birim yöneticileri | Son gün 16.12 |

## Senin yapacakların

- Eski arıza takip sistemindeki açık talepleri orada kapatmak.
- Canlıya geçişte S3'teki test yedeklerini temizlemek.

## Tamamlananlar (son günler)

- Ekipler İK birimlerine bağlandı; üyeler İK'dan otomatik geliyor.
- 3 talep tipi, 15 ekip ve Tema Park lokasyonları kuruldu.
- Kurumsal e-postası olmayanlar ekibe eklenebiliyor; seçerken uyarı çıkıyor.
- Web ve telefon bildirimleri GYS üzerinden çalışıyor (tek Firebase projesi `gys-notification-e1e3a`).
- İK çalışma takvimi test sitesinde okunuyor; SLA kişinin vardiyasına göre sayılıyor, atama listesinde vardiya/izin, personel sayfasında 7 günlük plan, ekip sayfasında bugünkü durum.
- Vekalet sistemi, kişi kartı, gece temizliği (`system:prune`) hazır.
- Muafiyeti onaylanan gecikme artık "Muaf tutuldu" olarak gri görünüyor.
- Okunmamış bildirimler belirgin, sayaç kırmızı.
- `sa` hesabına not bildirimi gitmeme hatası düzeltildi.
- TM-05 formu ve vardiya belgesi hazırlandı.
