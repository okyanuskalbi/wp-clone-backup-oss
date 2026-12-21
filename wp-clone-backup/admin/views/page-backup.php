<?php
/**
 * "Backup" tab.
 *
 * @package WP_Clone_Backup
 * @var array $settings Current settings (provided by WPCB_Admin::render()).
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}

$components = isset($settings['components']) ? (array) $settings['components'] : array('database', 'plugins', 'themes', 'uploads', 'others');
$labels     = array(
	'database' => __('Veritabanı', 'wp-clone-backup'),
	'plugins'  => __('Eklentiler', 'wp-clone-backup'),
	'themes'   => __('Temalar', 'wp-clone-backup'),
	'uploads'  => __('Yüklemeler (medya)', 'wp-clone-backup'),
	'others'   => __('Diğer wp-content dosyaları', 'wp-clone-backup'),
);
?>

<div class="wpcb-card">
	<h2><?php esc_html_e('Yeni Yedek Oluştur', 'wp-clone-backup'); ?></h2>
	<p class="description"><?php esc_html_e('Yedeklemek istediğiniz bileşenleri seçin. Tümü tek bir .zip paketinde saklanır.', 'wp-clone-backup'); ?></p>

	<div class="wpcb-components">
		<?php foreach ($labels as $key => $label) : ?>
			<label class="wpcb-check">
				<input type="checkbox" class="wpcb-component" value="<?php echo esc_attr($key); ?>" <?php checked(in_array($key, $components, true)); ?> />
				<?php echo esc_html($label); ?>
			</label>
		<?php endforeach; ?>
	</div>

	<p>
		<label for="wpcb-exclude"><strong><?php esc_html_e('Hariç tutulacak klasör/dosya adları (virgülle):', 'wp-clone-backup'); ?></strong></label><br />
		<input type="text" id="wpcb-exclude" class="regular-text" style="width:100%;max-width:640px;" value="<?php echo esc_attr(isset($settings['exclude_dirs']) ? $settings['exclude_dirs'] : ''); ?>" />
	</p>

	<p>
		<button type="button" class="button button-primary button-hero" id="wpcb-backup-start">
			<span class="dashicons dashicons-database-export" style="margin-top:6px;"></span>
			<?php esc_html_e('Yedeklemeyi Başlat', 'wp-clone-backup'); ?>
		</button>
		<button type="button" class="button button-link-delete" id="wpcb-backup-cancel" style="display:none;">
			<?php esc_html_e('Yedeklemeyi İptal Et', 'wp-clone-backup'); ?>
		</button>
	</p>

	<div class="wpcb-progress" id="wpcb-backup-progress" style="display:none;">
		<div class="wpcb-bar-outer"><div class="wpcb-bar-inner" style="width:0;"></div></div>
		<p class="wpcb-progress-msg"></p>
		<details class="wpcb-log-wrap"><summary><?php esc_html_e('Ayrıntılı günlük', 'wp-clone-backup'); ?></summary><pre class="wpcb-log"></pre></details>
	</div>

	<div class="wpcb-result notice notice-success inline" id="wpcb-backup-result" style="display:none;"></div>
</div>

<div class="wpcb-card">
	<h2><?php esc_html_e('Mevcut Yedekler', 'wp-clone-backup'); ?></h2>
	<p class="description">
		<?php
		printf(
			/* translators: %s: backup folder path */
			esc_html__('Yedekler şu korumalı klasörde saklanır: %s', 'wp-clone-backup'),
			'<code>' . esc_html(str_replace(ABSPATH, '', WPCB_Filesystem::get_backup_dir())) . '</code>'
		);
		?>
	</p>
	<table class="wp-list-table widefat fixed striped wpcb-backups">
		<thead>
			<tr>
				<th><?php esc_html_e('Dosya', 'wp-clone-backup'); ?></th>
				<th><?php esc_html_e('Tarih', 'wp-clone-backup'); ?></th>
				<th><?php esc_html_e('Boyut', 'wp-clone-backup'); ?></th>
				<th><?php esc_html_e('Kaynak Site', 'wp-clone-backup'); ?></th>
				<th style="width:320px;"><?php esc_html_e('İşlemler', 'wp-clone-backup'); ?></th>
			</tr>
		</thead>
		<tbody id="wpcb-backup-list">
			<tr class="wpcb-empty"><td colspan="5"><?php esc_html_e('Henüz yedek yok.', 'wp-clone-backup'); ?></td></tr>
		</tbody>
	</table>
</div>
