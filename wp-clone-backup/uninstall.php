<?php
/**
 * Fired when the plugin is deleted from the WordPress admin.
 *
 * @package WP_Clone_Backup
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
	die;
}

global $wpdb;

$settings       = (array) get_option('wpcb_settings', array());
$delete_backups = !empty($settings['delete_backups_on_uninstall']);

wp_clear_scheduled_hook('wpcb_scheduled_backup');
wp_clear_scheduled_hook('wpcb_scheduled_backup_step');

// Remove plugin options (including any leftover job state rows).
delete_option('wpcb_settings');
delete_option('wpcb_download_secret');
delete_option('wpcb_resume_job');
$job_like = $wpdb->esc_like('wpcb_job_') . '%';
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $job_like));

delete_transient('wpcb_active_job');

// Backups are user data and are preserved by default. Delete them only after
// the administrator explicitly enabled that option, and only from a directory
// carrying our ownership marker (important for custom/mounted storage paths).
if ($delete_backups) {
	$upload  = wp_upload_dir();
	$default = !empty($upload['basedir']) ? trailingslashit($upload['basedir']) . 'wpcb-backups' : '';
	$dir     = (defined('WPCB_BACKUP_DIR') && WPCB_BACKUP_DIR) ? (string) WPCB_BACKUP_DIR : $default;
	$dir     = (string) apply_filters('wpcb_backup_dir', $dir, $default);
	$dir     = untrailingslashit(wp_normalize_path($dir));
	$root    = wp_normalize_path(ABSPATH);
	$content = wp_normalize_path(WP_CONTENT_DIR);
	$uploads = !empty($upload['basedir']) ? untrailingslashit(wp_normalize_path($upload['basedir'])) : '';

	$safe = '' !== $dir
		&& preg_match('#^(?:[A-Za-z]:/|/)#', $dir)
		&& '/' !== $dir
		&& !preg_match('#^[A-Za-z]:/$#', $dir)
		&& $dir !== untrailingslashit($root)
		&& $dir !== untrailingslashit($content)
		&& ('' === $uploads || $dir !== $uploads)
		&& file_exists($dir . '/.wpcb-storage');

	if ($safe && is_dir($dir)) {
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($it as $file) {
			if ($file->isDir()) {
				@rmdir($file->getPathname());
			} else {
				@unlink($file->getPathname());
			}
		}
		@rmdir($dir);
	}
}
