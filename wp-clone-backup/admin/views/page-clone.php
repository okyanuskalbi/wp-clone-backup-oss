<?php
/**
 * "Clone / Migrate" tab.
 *
 * @package WP_Clone_Backup
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}
?>

<div class="wpcb-card wpcb-howto">
	<h2><?php esc_html_e('Nasıl çalışır?', 'wp-clone-backup'); ?></h2>
	<ol>
		<li><?php esc_html_e('KAYNAK sitede (taşımak istediğiniz site): aşağıdaki "Taşıma Paketi Oluştur" ile tam bir yedek alın ve çıkan "Taşıma Bağlantısı"nı kopyalayın.', 'wp-clone-backup'); ?></li>
		<li><?php esc_html_e('HEDEF sitede (yeni domain): bu eklentiyi kurun, bu sekmeye gelin, bağlantıyı "Bu siteye klonla" alanına yapıştırın ve başlatın.', 'wp-clone-backup'); ?></li>
		<li><?php esc_html_e('Hedef site paketi kendisi indirir, dosyaları ve veritabanını geri yükler, URL\'leri otomatik olarak yeni domaine çevirir. Manuel dosya taşımaya gerek yoktur.', 'wp-clone-backup'); ?></li>
	</ol>
	<p class="description"><?php esc_html_e('Hedefteki veriler değişebilir. Önce ayrı bir yedek alın. Veritabanını aktarırsanız ve yönetici girişini korumazsanız kaynak sitenin hesapları geçerli olur.', 'wp-clone-backup'); ?></p>
</div>

<div class="wpcb-card">
	<h2><span class="dashicons dashicons-upload"></span> <?php esc_html_e('A) Bu siteyi taşımak için: Taşıma Paketi Oluştur', 'wp-clone-backup'); ?></h2>
	<p class="description"><?php esc_html_e('Veritabanını ve seçili içerik klasörlerini paketler. Geçici bağlantıya sahip herkes yedeği indirebilir. Bağlantıyı yalnızca kendi hedef sitenizde kullanın.', 'wp-clone-backup'); ?></p>
	<p>
		<button type="button" class="button button-primary button-hero" id="wpcb-clone-create">
			<span class="dashicons dashicons-database-export" style="margin-top:6px;"></span>
			<?php esc_html_e('Taşıma Paketi Oluştur', 'wp-clone-backup'); ?>
		</button>
	</p>
</div>

<div class="wpcb-card">
	<h2><span class="dashicons dashicons-download"></span> <?php esc_html_e('B) Başka bir siteyi buraya klonla (URL\'den çek)', 'wp-clone-backup'); ?></h2>
	<p class="description"><?php esc_html_e('Yalnızca kontrolünüzdeki bir siteden aldığınız doğrudan HTTPS bağlantısını kullanın. Yönlendirmeler ve özel ağlar desteklenmez. Yerel sitelerde Geri Yükle sekmesinden ZIP yükleyin.', 'wp-clone-backup'); ?></p>
	<p>
		<input type="url" id="wpcb-clone-url" class="regular-text" style="width:100%;max-width:720px;" autocomplete="off" spellcheck="false" aria-label="<?php esc_attr_e('Taşıma bağlantısı', 'wp-clone-backup'); ?>" placeholder="https://source.example/" />
	</p>
	<div class="wpcb-components">
		<label class="wpcb-check"><input type="checkbox" id="wpcb-clone-db" checked /> <?php esc_html_e('Veritabanı', 'wp-clone-backup'); ?></label>
		<label class="wpcb-check"><input type="checkbox" id="wpcb-clone-files" checked /> <?php esc_html_e('Dosyalar', 'wp-clone-backup'); ?></label>
		<label class="wpcb-check"><input type="checkbox" id="wpcb-clone-keep-admin" /> <?php esc_html_e('Bu sitenin yönetici girişini koru', 'wp-clone-backup'); ?></label>
	</div>
	<p class="description"><?php esc_html_e('“Yönetici girişini koru” işaretliyse, klonlamadan sonra BU sitenin mevcut kullanıcı adı ve şifresiyle giriş yaparsınız (kaynak sitenin yönetici bilgileri yerine). Diğer tüm içerik kaynaktan gelir.', 'wp-clone-backup'); ?></p>
	<p>
		<button type="button" class="button button-primary" id="wpcb-clone-pull">
			<?php esc_html_e('Bu siteye klonla', 'wp-clone-backup'); ?>
		</button>
	</p>
</div>

<div class="wpcb-progress" id="wpcb-clone-progress" style="display:none;">
	<div class="wpcb-bar-outer"><div class="wpcb-bar-inner" style="width:0;"></div></div>
	<p class="wpcb-progress-msg"></p>
	<details class="wpcb-log-wrap"><summary><?php esc_html_e('Ayrıntılı günlük', 'wp-clone-backup'); ?></summary><pre class="wpcb-log"></pre></details>
</div>

<div class="wpcb-result notice notice-success inline" id="wpcb-clone-result" style="display:none;"></div>
