# Vekalet ve izin: deneme senaryosu (test sitesi)

Kişiler: **SA** (sistem yöneticisi), **Brahim** (amir rolünde), **Murat** (vekil). Gerçek amirlere bildirim gitmesin diye ayrı bir deneme ekibi kullanılır. Her adımda **Beklenen** sonuç tutmazsa ekran görüntüsü alın.

## 0. Hazırlık (SA)
1. Kurulumu çalıştırın (son sürüm).
2. **Roller › Ekip Amiri** › Özel yetkiler › **Vekalet verebilme** işaretli olsun › Kaydet.
3. **Talep Ayarları › Ekipler › Yeni**:
   - Ad: **Deneme Ekibi**, Talep tipi: **BT Destek**, Amir: **Brahim**, Ekip üyeleri: **Murat**.
   - İK birimi seçmeyin, takvim boş (7/24), Kaydet.
   - **Beklenen:** Brahim'e "Ekip Amiri" rolü kendiliğinden gelir.

## 1. Amir kendisi vekalet verir (Brahim)
1. **Talepler › Vekaletler › Vekalet Ver.**
2. Vekil: Murat · Yetkiler: **Atama ve devretme**, **Reddetme** · Ekipler: Deneme Ekibi · Bildirimler: **İkimize de gelsin** · Bitiş: yarın.
3. **Beklenen:**
   - Listede "Aktif".
   - Murat'ın zilinde "Brahim size vekalet verdi".
   - Listede "Veren" altında "tarafından girildi" yazmaz, çünkü kendisi verdi.

## 2. Yeni talep, bildirim ikisine de gider (SA)
1. SA, BT Destek tipinde **Deneme Ekibi**'ne bir talep açar.
2. **Beklenen:**
   - Brahim'in **ve** Murat'ın zilinde "Ekibinize yeni talep".
   - Kişiler kartında Ekip satırının altında "Amir: Brahim…" ve "Vekil: Murat".

## 3. Vekil işlem yapar (Murat)
1. Murat talebi açar.
2. **Beklenen:**
   - **Ata** ve **Reddet** görünür.
   - **Başka Ekibe Aktar** ve **İptal Et** görünmez, çünkü verilmedi.
3. Murat talebi **Brahim'e atar.**
4. **Beklenen:** Geçmişte "Bekliyor → Atandı · Murat (Brahim adına)".

## 4. Bildirim "yalnızca vekile" (Brahim)
1. Vekaletler'de 1. adımdaki vekaleti **Geri Al.**
2. **Beklenen:**
   - Murat'ın zilinde "vekaleti geri aldı".
   - Murat'ta 3. adımdaki talepte Ata düğmesi kaybolur (sayfayı yenileyin).
3. Yeni vekalet: aynı ayarlar, Bildirimler: **Yalnızca vekile gitsin**.
4. SA yeni bir talep açar.
5. **Beklenen:** "Ekibinize yeni talep" **yalnızca Murat'a** gelir, Brahim'e gelmez.

## 5. Yönetici başkası adına verir (SA)
1. **Vekaletler › Vekalet Ver › Veren: Brahim** › Vekil: Murat › Yetki: **Ekip performans raporunu görme** › Ekip: Deneme Ekibi.
2. **Beklenen:**
   - Listede Veren "Brahim", altında "SA tarafından girildi".
   - Brahim'in zilinde "… sizin adınıza Murat kişisine vekalet verdi".
   - Murat'ta **Raporlar › Ekip Performans Raporu** açılır, ekip listesinde Deneme Ekibi görünür.
3. Bu vekaleti **Geri Al.**

## 6. Sınırlar
1. 4. adımdaki vekalet dururken Brahim iki vekalet daha vermeye çalışır (vekil olarak başka birini seçebilir).
   - **Beklenen:** Birincisi verilir. İkincisinde "Aynı anda en fazla 2 vekalet…" uyarısı çıkar (sayı Sistem Ayarları'ndan). Fazladan verdiğinizi sonra Geri Al ile kapatın.
2. Murat'ın Vekaletler ekranında **Vekalet Ver** düğmesi yoktur.
   - **Beklenen:** Yalnızca aldığı vekaletleri görür; vekil aldığı yetkiyi devredemez.

## 7. İzin: kişi kendi işini bırakır (Brahim)
1. 3. adımda Brahim'e atanan talepte Brahim **İşleme Al** der (Devam Ediyor olur).
2. **Talepler** listesinde **Üzerimdekileri Havuza Bırak** › Neden: İzin.
3. **Beklenen:**
   - Talep "Açık" (havuzda) olur.
   - Geçmişte "Devam Ediyor → Açık · Brahim", not "İzin".
   - Vekile tek bir özet bildirim gider: "Brahim: 1 talep havuza döndü". Brahim'in kendisine gitmez.

## 8. İzin: vekil başkasının işini devreder (Murat)
1. Murat (4. adımdaki vekaletle) bir talebi Brahim'e atar.
2. **Talepler › Personelin Taleplerini Devret** › Kimin talepleri: Brahim › Ne yapılsın: **Bir kişiye devret** › Murat › Neden: İzin.
3. **Beklenen:**
   - Talep Murat'a geçer.
   - Murat'a "Size talep atandı" gelir.
   - Geçmişte "Murat (Brahim adına)".
4. Bir talebi **Beklemeye** alıp aynı işlemi tekrarlayın.
   - **Beklenen:** Atlanır: "Beklemede ya da onay bekliyor: süre zaten durmuş".

## 9. Temizlik (SA)
- Vekaletler'de açık kalanları **Geri Al.**
- Deneme Ekibi'nin taleplerini İptal Et, sonra ekibi **pasife al**.
  - Bitmemiş talep varken pasife alınamaz; uyarı çıkması da beklenen davranış.
