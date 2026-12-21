<?php
/**
 * "Restore" tab.
 *
 * @package WP_Clone_Backup
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}
?>

<div class="notice notice-warning inline wpcb-warn">
	<p>
		<strong><?php esc_html_e('Uyarı:', 'wp-clone-backup'); ?></strong>
		<?php esc_html_e('Geri yükleme mevcut veritabanının ve dosyaların üzerine yazar. İşlem sırasında siteniz kısa süre kullanılamayabilir. Devam etmeden önce mevcut sitenin bir yedeğini alın.', 'wp-clone-backup'); ?>
	</p>
</div>

<div class="wpcb-card">
	<h2><?php esc_html_e('Geri Yükleme Seçenekleri', 'wp-clone-backup'); ?></h2>
	<div class="wpcb-components">
		<label class="wpcb-check"><input type="checkbox" id="wpcb-restore-db" checked /> <?php esc_html_e('Veritabanını geri yükle', 'wp-clone-backup'); ?></label>
		<label class="wpcb-check"><input type="checkbox" id="wpcb-restore-files" checked /> <?php esc_html_e('Dosyaları geri yükle', 'wp-clone-backup'); ?></label>
		<label class="wpcb-check"><input type="checkbox" id="wpcb-restore-keep-admin" /> <?php esc_html_e('Bu sitenin yönetici girişini koru', 'wp-clone-backup'); ?></label>
	</div>
	<p class="description"><?php esc_html_e('Yedek başka bir domainde alındıysa, veritabanı geri yüklenirken URL\'ler otomatik olarak bu sitenin adresine çevrilir (serialize-güvenli).', 'wp-clone-backup'); ?></p>
	<p class="description"><?php esc_html_e('“Yönetici girişini koru” işaretliyse, geri yüklemeden sonra BU sitenin mevcut yönetici kullanıcı adı ve şifresiyle giriş yaparsınız (yedekteki kullanıcılar yine içe aktarılır; yalnızca sizin giriş hesabınız korunur/eklenir).', 'wp-clone-backup'); ?></p>
</div>

<div class="wpcb-card">
	<h2><?php esc_html_e('1) Bu sunucudaki bir yedekten', 'wp-clone-backup'); ?></h2>
	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th><?php esc_html_e('Dosya', 'wp-clone-backup'); ?></th>
				<th><?php esc_html_e('Tarih', 'wp-clone-backup'); ?></th>
				<th><?php esc_html_e('Boyut', 'wp-clone-backup'); ?></th>
				<th><?php esc_html_e('Kaynak Site', 'wp-clone-backup'); ?></th>
				<th style="width:160px;"><?php esc_html_e('İşlem', 'wp-clone-backup'); ?></th>
			</tr>
		</thead>
		<tbody id="wpcb-restore-list">
			<tr class="wpcb-empty"><td colspan="5"><?php esc_html_e('Henüz yedek yok.', 'wp-clone-backup'); ?></td></tr>
		</tbody>
	</table>
</div>

<div class="wpcb-card">
	<h2><?php esc_html_e('2) Bir .zip dosyası yükleyerek', 'wp-clone-backup'); ?></h2>
	<p class="description"><?php esc_html_e('Bu eklenti ile başka bir sitede alınmış bir yedek paketini (.zip) buraya yükleyebilirsiniz. Yalnızca güvendiğiniz arşivleri yükleyin. Sunucunun yükleme sınırı aşılırsa Klonla / Taşı sekmesini kullanın.', 'wp-clone-backup'); ?></p>
	<form id="wpcb-upload-form" enctype="multipart/form-data">
		<input type="file" name="backup" id="wpcb-upload-file" accept=".zip" />
		<button type="submit" class="button button-primary"><?php esc_html_e('Yükle ve Geri Yükle', 'wp-clone-backup'); ?></button>
	</form>
</div>

<div class="wpcb-progress" id="wpcb-restore-progress" style="display:none;">
	<div class="wpcb-bar-outer"><div class="wpcb-bar-inner" style="width:0;"></div></div>
	<p class="wpcb-progress-msg"></p>
	<details class="wpcb-log-wrap"><summary><?php esc_html_e('Ayrıntılı günlük', 'wp-clone-backup'); ?></summary><pre class="wpcb-log"></pre></details>
</div>

<div class="wpcb-result notice notice-success inline" id="wpcb-restore-result" style="display:none;"></div>
