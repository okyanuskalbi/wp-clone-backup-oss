<?php
/**
 * "Settings" tab.
 *
 * @package WP_Clone_Backup
 * @var array $settings
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}

$components = isset($settings['components']) ? (array) $settings['components'] : array();
$labels     = array(
	'database' => __('Veritabanı', 'wp-clone-backup'),
	'plugins'  => __('Eklentiler', 'wp-clone-backup'),
	'themes'   => __('Temalar', 'wp-clone-backup'),
	'uploads'  => __('Yüklemeler (medya)', 'wp-clone-backup'),
	'others'   => __('Diğer wp-content dosyaları', 'wp-clone-backup'),
);
?>

<div class="wpcb-card">
	<form method="post" action="">
		<?php wp_nonce_field('wpcb_save_settings'); ?>

		<h2><?php esc_html_e('Varsayılan Yedek Bileşenleri', 'wp-clone-backup'); ?></h2>
		<div class="wpcb-components">
			<?php foreach ($labels as $key => $label) : ?>
				<label class="wpcb-check">
					<input type="checkbox" name="components[]" value="<?php echo esc_attr($key); ?>" <?php checked(in_array($key, $components, true)); ?> />
					<?php echo esc_html($label); ?>
				</label>
			<?php endforeach; ?>
		</div>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e('Otomatik yedek', 'wp-clone-backup'); ?></th>
				<td>
					<label>
						<input name="schedule_enabled" type="checkbox" value="1" <?php checked(!empty($settings['schedule_enabled'])); ?> />
						<?php esc_html_e('WP-Cron ile otomatik yedek al', 'wp-clone-backup'); ?>
					</label>
					<select name="schedule_frequency">
						<option value="daily" <?php selected(isset($settings['schedule_frequency']) ? $settings['schedule_frequency'] : 'daily', 'daily'); ?>><?php esc_html_e('Her gün', 'wp-clone-backup'); ?></option>
						<option value="weekly" <?php selected(isset($settings['schedule_frequency']) ? $settings['schedule_frequency'] : 'daily', 'weekly'); ?>><?php esc_html_e('Her hafta', 'wp-clone-backup'); ?></option>
					</select>
					<p class="description"><?php esc_html_e('Ziyaret trafiği olmayan sitelerde gerçek zamanlı cron için hosting cron görevi kullanılması önerilir.', 'wp-clone-backup'); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="exclude_dirs"><?php esc_html_e('Hariç tutulacaklar', 'wp-clone-backup'); ?></label></th>
				<td>
					<input name="exclude_dirs" id="exclude_dirs" type="text" class="regular-text" style="width:100%;max-width:640px;" value="<?php echo esc_attr(isset($settings['exclude_dirs']) ? $settings['exclude_dirs'] : ''); ?>" />
					<p class="description"><?php esc_html_e('Yedeğe dahil edilmeyecek klasör/dosya adları (virgülle ayırın).', 'wp-clone-backup'); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="max_backups"><?php esc_html_e('Saklanacak yedek sayısı', 'wp-clone-backup'); ?></label></th>
				<td>
					<input name="max_backups" id="max_backups" type="number" min="0" class="small-text" value="<?php echo esc_attr(isset($settings['max_backups']) ? (int) $settings['max_backups'] : 10); ?>" />
					<p class="description"><?php esc_html_e('Bu sayıyı aşan en eski yedekler otomatik silinir. 0 = sınırsız.', 'wp-clone-backup'); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e('Eklenti silinirken yedekler', 'wp-clone-backup'); ?></th>
				<td>
					<label>
						<input name="delete_backups_on_uninstall" type="checkbox" value="1" <?php checked(!empty($settings['delete_backups_on_uninstall'])); ?> />
						<?php esc_html_e('Eklenti kaldırılırken yerel yedek arşivlerini de kalıcı olarak sil', 'wp-clone-backup'); ?>
					</label>
					<p class="description"><strong><?php esc_html_e('Varsayılan kapalıdır.', 'wp-clone-backup'); ?></strong> <?php esc_html_e('Yedek kaybını önlemek için yalnızca gerçekten istiyorsanız açın.', 'wp-clone-backup'); ?></p>
				</td>
			</tr>
		</table>

		<?php submit_button(__('Ayarları Kaydet', 'wp-clone-backup'), 'primary', 'wpcb_settings_submit'); ?>
	</form>
</div>

<div class="wpcb-card">
	<h2><?php esc_html_e('Sistem Bilgisi', 'wp-clone-backup'); ?></h2>
	<table class="widefat striped" style="max-width:720px;">
		<tbody>
			<tr><td><?php esc_html_e('PHP ZipArchive', 'wp-clone-backup'); ?></td><td><?php echo WPCB_Filesystem::has_ziparchive() ? '✅ ' . esc_html__('mevcut', 'wp-clone-backup') : 'ℹ️ ' . esc_html__('yok — WP Clone paketleri akış okuyucuyla çalışır; dışarıdan sıkıştırılmış ZIP paketleri açılamayabilir', 'wp-clone-backup'); ?></td></tr>
			<tr><td><?php esc_html_e('Yedek klasörü yazılabilir', 'wp-clone-backup'); ?></td><td><?php echo wp_is_writable(WPCB_Filesystem::get_backup_dir()) ? '✅' : '❌'; ?> <code><?php echo esc_html(WPCB_Filesystem::get_backup_dir()); ?></code></td></tr>
			<tr><td><?php esc_html_e('Depolama konumu', 'wp-clone-backup'); ?></td><td><?php echo defined('WPCB_BACKUP_DIR') && WPCB_BACKUP_DIR ? esc_html__('Özel WPCB_BACKUP_DIR', 'wp-clone-backup') : esc_html__('Varsayılan korumalı uploads klasörü', 'wp-clone-backup'); ?><br><span class="description"><?php esc_html_e('Web kökü dışında saklamak için wp-config.php dosyasında WPCB_BACKUP_DIR sabitini mutlak bir klasör yolu olarak tanımlayın.', 'wp-clone-backup'); ?></span></td></tr>
			<tr><td>PHP</td><td><?php echo esc_html(PHP_VERSION); ?></td></tr>
			<tr>
				<td><?php esc_html_e('PHP mimarisi', 'wp-clone-backup'); ?></td>
				<td>
					<?php if (PHP_INT_SIZE >= 8) : ?>
						✅ 64-bit
					<?php else : ?>
						⚠️ 32-bit — <strong><?php esc_html_e('2 GB üzeri yedekler bozulur! 64-bit PHP gerekir.', 'wp-clone-backup'); ?></strong>
					<?php endif; ?>
				</td>
			</tr>
			<tr><td>libzip</td><td><?php echo esc_html(defined('ZipArchive::LIBZIP_VERSION') ? ZipArchive::LIBZIP_VERSION : (phpversion('zip') ?: '?')); ?></td></tr>
			<tr><td><?php esc_html_e('Bellek limiti', 'wp-clone-backup'); ?></td><td><?php echo esc_html(ini_get('memory_limit')); ?></td></tr>
			<tr><td><?php esc_html_e('Maks. çalışma süresi', 'wp-clone-backup'); ?></td><td><?php echo esc_html(ini_get('max_execution_time')); ?>s</td></tr>
			<tr><td><?php esc_html_e('Maks. yükleme boyutu', 'wp-clone-backup'); ?></td><td><?php echo esc_html(size_format(wp_max_upload_size())); ?></td></tr>
		</tbody>
	</table>
</div>

<?php if (WPCB_Restore::is_safe_mode_active()) : ?>
	<div class="wpcb-card" style="border-left:4px solid #d63638;">
		<h2><?php esc_html_e('Geri Yükleme Güvenli Modu Açık', 'wp-clone-backup'); ?></h2>
		<p><?php esc_html_e('Önceki geri yükleme tamamlanamadığı için ziyaretçiler bakım sayfasını görüyor; diğer eklentiler ve tema koruma amacıyla yüklenmiyor. En güvenli seçenek sağlam paketi yeniden geri yüklemektir.', 'wp-clone-backup'); ?></p>
		<form method="post" action="">
			<?php wp_nonce_field('wpcb_release_safe_mode'); ?>
			<p><button type="submit" class="button button-secondary" name="wpcb_release_safe_mode" value="1" onclick="return confirm('<?php echo esc_js(__('Güvenli modu kapatmak yarım kalmış dosya/veritabanını çalıştırabilir. Devam edilsin mi?', 'wp-clone-backup')); ?>');"><?php esc_html_e('Güvenli Modu Kapat', 'wp-clone-backup'); ?></button></p>
		</form>
	</div>
<?php endif; ?>

<div class="wpcb-card">
	<h2><?php esc_html_e('Hata Günlüğü', 'wp-clone-backup'); ?></h2>
	<p class="description"><?php esc_html_e('Yedekleme / geri yükleme sırasında bir hata olursa nedeni buraya yazılır (fatal/bellek hataları dahil).', 'wp-clone-backup'); ?></p>
	<p>
		<button type="button" class="button" id="wpcb-log-refresh"><?php esc_html_e('Yenile', 'wp-clone-backup'); ?></button>
		<button type="button" class="button" id="wpcb-log-clear"><?php esc_html_e('Temizle', 'wp-clone-backup'); ?></button>
	</p>
	<pre class="wpcb-log" id="wpcb-log-view" style="max-height:360px;"><?php esc_html_e('(Yenile\'ye basın)', 'wp-clone-backup'); ?></pre>
</div>
