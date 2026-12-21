# WP Clone & Backup

[English](README.md) · [Geliştirici kılavuzu](docs/EXTENDING.md) · [Katkıda bulunma](CONTRIBUTING.md) · [Güvenlik](SECURITY.md)

WordPress sitenizi yerel bir ZIP dosyasına yedekleyin, seçtiğiniz bileşenleri geri yükleyin veya siteyi başka bir kuruluma taşıyın. Eklenti, uzun işlemleri kısa adımlara böler ve ilerlemeyi kaydeder. Böylece sunucunun işlem süresi sınırlı olduğunda yarım kalan işe devam edebilirsiniz. Harici depolama hizmeti veya ek bir hesap gerekmez.

**1.3.2 sürüm adayı** · WordPress 5.0+ · PHP 7.2+ · GPL-3.0-or-later

[Sürüm notları](CHANGELOG.md) · [Test planı](docs/RELEASE.md) · [Kurtarma raporu şablonu](docs/RECOVERY-REPORT.md)

## İlk yedeğinizi geri yükleyerek sınayın

İlk denemeyi örnek verilerle, canlı siteden ayrı bir WordPress kurulumunda yapın. Yönetim paneli Türkçedir. Varsayılan olarak `manage_options` yetkisi gerekir.

1. **Eklentiler → Yeni Eklenti Ekle → Eklenti Yükle** bölümünden `wp-clone-backup-1.3.2.zip` dosyasını seçin. Eklentiyi kurup etkinleştirin. Kaynak koddan kurulum için yalnızca [wp-clone-backup/](wp-clone-backup/) klasörünü `wp-content/plugins/` dizinine kopyalayın. Güncellemeleri elle yükleyin.
2. **Clone & Backup → Ayarlar** bölümünde depolama dizinini ve yedek dışında kalacak dosyaları kontrol edin. Sunucudaki boş alanın ve hesabınızın disk kotasının hem arşive hem de geçici veritabanı dosyalarına yeteceğinden emin olun.
3. **Yedekle** sekmesinde bileşenleri seçip **Yedeklemeyi Başlat** düğmesine basın. Sekmeyi açık tutun. İşlem kesilirse panele dönün ve **Devam Et** düğmesi göründüğünde kullanın.
4. Tamamlanan ZIP dosyasını **İndir** düğmesiyle alın. Sunucu dışında güvenli bir kopya saklayın. Eklenti, arşivdeki bilgi dosyasını ve kayıt sayısını denetler. Yedeğin gerçekten kullanılabildiğini görmek için geri yüklemeyi deneyin.
5. İkinci bir test kurulumunda **Geri Yükle** sekmesinden ZIP dosyasını yükleyin veya sunucudaki bir arşivi seçin. Yalnızca değiştirmek istediğiniz bileşenleri geri yükleyin. Yönetici girişini, görselleri, bağlantıları, eklenti ayarlarını ve örnek bir veritabanı kaydını kontrol edin.

> **Geri yükleme, hedefteki dosyaların ve veritabanının üzerine yazabilir.** Önce hedef siteyi ayrıca yedekleyin ve bu yedekten geri yükleme yapabildiğinizi doğrulayın. Veritabanıyla birlikte kaynak sitenin kullanıcıları da aktarılır. Hedefteki mevcut yönetici hesabınızla da giriş yapabilmek için **Bu sitenin yönetici girişini koru** seçeneğini işaretleyin. Yalnızca güvendiğiniz kaynaklardan gelen arşivleri kullanın.

## Yedeğin kapsamı

| Seçim | Kapsam |
| --- | --- |
| Veritabanı | WordPress tablo ön ekiyle eşleşen tablolar. Aynı veritabanını paylaşan uygulamalar varsa tablo kapsamını önceden kontrol edin. |
| Dosyalar | Seçtiğiniz eklentiler, temalar, yüklemeler ve `wp-content` altındaki diğer uygun dosyalar. Hariç tutma ayarları geçerlidir. |
| Ayrıca yedeklenmesi gerekenler | WordPress çekirdeği, kök dizindeki `wp-config.php`, sunucu ayarları ve dış hizmetlerde saklanan veriler. Sunucuya özgü bazı özel eklenti dosyaları geri yükleme sırasında atlanır. |

Multisite ağının tamamını geri yükleme desteği yoktur. Sipariş alan mağazalarda son yedeği alırken veri girişini duraklatın. Böylece siparişler ile dosyalar arasında tutarsızlık oluşma riskini azaltırsınız. 2 GB üzerindeki paketler için her iki sunucuda da 64 bit PHP kullanın. Disk kotası, dosya izinleri ve yükleme sınırları geçerlidir.

## Siteler arasında doğrudan taşıma

Kaynakta **Klonla / Taşı → Taşıma Paketi Oluştur** adımını izleyin. Hedefte aynı sekmeyi açın, geçici bağlantıyı yapıştırın ve **Bu siteye klonla** düğmesine basın. Hedef sunucu paketi parçalar hâlinde indirir. Bağlantı geçerli olduğu sürece bağlantıyı bilen herkes yedeği indirebilir. Bağlantıyı gizli tutun.

Doğrudan aktarımda, genel bir IP adresine çözümlenen ve yönlendirme yapmayan bir HTTPS bağlantısı kullanın. Özel ağlarda veya çevrimdışı çalışırken ZIP dosyasını güvenli bir şekilde taşıyıp **Geri Yükle** bölümünden yükleyin.

Eklenti, veritabanını taşırken site adreslerini günceller ve PHP ile serileştirilmiş değerleri işler. Sonrasında bileşenleri, menüleri ve oluşturulan görsel dosyalarını kontrol edin. Kesintiden sonra güvenli mod açık kalırsa siteyi erişime kapalı tutun ve sağlam bir arşivle yeniden deneyin. Güvenli modu erken kapatmak eksik yüklenen siteyi erişime açabilir.

## Depolama, saklama ve gizlilik

- Arşivler **şifrelenmez**. Kullanıcı verileri, yüklenmiş belgeler ve hassas eklenti ayarları içerebilir. ZIP dosyasını, geçici dosyaları, işlem kayıtlarını ve hata günlüklerini koruyun.
- Varsayılan konum genellikle `wp-content/uploads/wpcb-backups/` dizinidir. Mümkünse web kökünün dışında yalnızca yedeklere ayrılmış, yazılabilir bir dizin kullanın. `wp-config.php` içinde `WPCB_BACKUP_DIR` sabitine dizinin mutlak yolunu verin. **Ayarlar** bölümündeki yolu doğrulayın. Özellikle `.htaccess` kurallarını okumayan sunucularda dosyalara doğrudan web erişiminin kapalı olduğunu kontrol edin.
- Zamanlanmış yedekleme başlangıçta kapalıdır. **Ayarlar** bölümünden günlük veya haftalık WP-Cron çalıştırmalarını etkinleştirebilirsiniz. Az ziyaret edilen sitelerde işlemlerin tamamlandığını kontrol edin. Varsayılan olarak en yeni on yerel yedek saklanır. Sınırı sıfır yaparsanız eski yedekler otomatik olarak silinmez.
- Eklentiyi devre dışı bırakmak yedekleri silmez. Kaldırma sırasında arşivlerin silinmesini özellikle seçmediyseniz yedekler korunur. Kaldırdıktan sonra depolama dizinini ayrıca denetleyin.

## Geliştiriciler için

Yedekleme sonuçlarını kaydetmek veya başka bir depolama hizmetiyle entegrasyon kurmak için [geliştirici kılavuzuna](docs/EXTENDING.md) bakın. Değişiklik önermeden önce [katkı rehberini](CONTRIBUTING.md), hassas bir sorun bildirmeden önce [güvenlik politikasını](SECURITY.md) okuyun.

[GNU Genel Kamu Lisansı](LICENSE) sürüm 3 veya daha yeni bir sürüm kapsamında dağıtılır.
