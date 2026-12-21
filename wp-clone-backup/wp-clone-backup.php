<?php
/**
 * Plugin Name:       WP Clone & Backup
 * Description:       Back up, restore and move a WordPress site in small steps, with local ZIP storage and no external account.
 * Version:           1.3.2
 * Requires at least: 5.0
 * Requires PHP:      7.2
 * Author:            okyanuskalbi
 * License:           GPLv3 or later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       wp-clone-backup
 *
 * WP Clone & Backup is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}

// ---------------------------------------------------------------------------
// Constants
// ---------------------------------------------------------------------------

define('WPCB_VERSION', '1.3.2');
define('WPCB_FILE', __FILE__);
define('WPCB_DIR', plugin_dir_path(__FILE__));
define('WPCB_URL', plugin_dir_url(__FILE__));
define('WPCB_BASENAME', plugin_basename(__FILE__));

/**
 * Capability required to use the plugin. Backups contain the whole database
 * (including user password hashes and secrets), so this must stay high.
 */
if (!defined('WPCB_CAPABILITY')) {
	define('WPCB_CAPABILITY', 'manage_options');
}

/**
 * Optional local storage path. Define WPCB_BACKUP_DIR in wp-config.php with an
 * absolute directory (preferably outside the public web root) to override the
 * wp-content/uploads/wpcb-backups default. Integrations may also use
 * the wpcb_backup_dir filter.
 */

/**
 * How much work each AJAX "step" is allowed to do before returning to the
 * browser. Keeping these small avoids PHP max_execution_time / memory limits
 * on shared hosting.
 */
if (!defined('WPCB_DB_ROWS_PER_STEP')) {
	define('WPCB_DB_ROWS_PER_STEP', 1000);
}
if (!defined('WPCB_FILES_PER_STEP')) {
	define('WPCB_FILES_PER_STEP', 1000);
}
// Also cap each file step by total bytes so a batch of large media files can
// never run long enough to hit a web-server (nginx) gateway timeout.
if (!defined('WPCB_FILES_BYTES_PER_STEP')) {
	define('WPCB_FILES_BYTES_PER_STEP', 100 * 1024 * 1024); // 100 MB per step
}
if (!defined('WPCB_SQL_BYTES_PER_STEP')) {
	define('WPCB_SQL_BYTES_PER_STEP', 2 * 1024 * 1024); // 2 MB of SQL executed per step
}

/**
 * Clone "pull" download tuning. Bigger chunks mean far fewer HTTP round-trips
 * (each one re-bootstraps WordPress on both ends), so large packages transfer
 * faster — but a chunk must still finish within the per-request timeout even on
 * a slow link, hence the matching, generous timeout.
 */
if (!defined('WPCB_DOWNLOAD_CHUNK')) {
	define('WPCB_DOWNLOAD_CHUNK', 32 * 1024 * 1024); // 32 MB per download step
}
if (!defined('WPCB_DOWNLOAD_TIMEOUT')) {
	define('WPCB_DOWNLOAD_TIMEOUT', 180); // seconds allowed to fetch one chunk
}

/**
 * How long a signed migration ("pull") link stays valid. A multi-GB transfer
 * can run for a long time, so this must be generous enough that the link never
 * expires mid-download. (Plain manual-download links stay short-lived.)
 */
if (!defined('WPCB_CLONE_LINK_TTL')) {
	define('WPCB_CLONE_LINK_TTL', 3 * DAY_IN_SECONDS); // migration links valid 3 days
}

// ---------------------------------------------------------------------------
// Autoloader for plugin classes (WPCB_*)
// ---------------------------------------------------------------------------

spl_autoload_register(function ($class) {
	if (strpos($class, 'WPCB_') !== 0) {
		return;
	}
	// WPCB_Search_Replace -> class-wpcb-search-replace.php
	$file = 'class-' . strtolower(str_replace('_', '-', $class)) . '.php';
	$path = WPCB_DIR . 'includes/' . $file;
	if (file_exists($path)) {
		require_once $path;
	} else {
		$admin_path = WPCB_DIR . 'admin/' . $file;
		if (file_exists($admin_path)) {
			require_once $admin_path;
		}
	}
});

// ---------------------------------------------------------------------------
// Activation / Deactivation
// ---------------------------------------------------------------------------

register_activation_hook(__FILE__, array('WPCB_Plugin', 'on_activate'));
register_deactivation_hook(__FILE__, array('WPCB_Plugin', 'on_deactivate'));

// ---------------------------------------------------------------------------
// Bootstrap
// ---------------------------------------------------------------------------

add_action('plugins_loaded', function () {
	WPCB_Plugin::instance();
});
