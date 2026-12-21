<?php
/**
 * Run with php tests/backup-flow.php. Only generated fixtures touch disk.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

if (PHP_SAPI !== 'cli' || defined('ABSPATH') || !class_exists('ZipArchive')) {
    exit(1);
}

// WordPress boot and formatting helpers. There are no network or database calls.
function plugin_dir_path($file) { return dirname($file) . '/'; }
function plugin_dir_url($file) { return home_url() . '/plugins/wp-clone-backup/'; }
function plugin_basename($file) { return basename(dirname($file)) . '/' . basename($file); }
function register_activation_hook($file, $callback) {}
function register_deactivation_hook($file, $callback) {}
function add_action($hook, $callback) {}
function get_theme_root() { return WP_CONTENT_DIR . '/themes'; }
function site_url() { return home_url(); }
function get_bloginfo($field) { return 'fixture'; }
function is_multisite() { return false; }
function number_format_i18n($number) { return (string) $number; }
function date_i18n($format, $timestamp) { return gmdate($format, $timestamp); }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function wp_parse_args($values, $defaults) { return array_merge($defaults, $values); }
function add_query_arg($params, $url) { return $url . '?' . http_build_query($params); }

function verify_flow($ok, $message) {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$GLOBALS['checks'];
}

function cleanup_flow($path) {
    foreach (new FilesystemIterator($path) as $item) {
        if ($item->isDir() && !$item->isLink()) {
            cleanup_flow($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($path);
}

$checks = 0;
$root = sys_get_temp_dir() . '/wpcb-flow-' . bin2hex(random_bytes(10));
if (!mkdir($root, 0700)) {
    throw new RuntimeException('Cannot create isolated test directory');
}

try {
    define('ABSPATH', $root . '/site/');
    define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
    define('WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins');
    define('MINUTE_IN_SECONDS', 60);
    define('DAY_IN_SECONDS', 86400);
    define('WPCB_FILES_PER_STEP', 1); // Force multiple real checkpoints.
    $wpdb = (object) array('prefix' => 'wp_', 'charset' => 'utf8mb4');
    require __DIR__ . '/wp-stubs.php';
    require dirname(__DIR__) . '/wp-clone-backup/wp-clone-backup.php';

    $uploads = wp_upload_dir()['basedir'];
    $files = array('sample.bin' => "test\0data\xff", 'items/örnek.txt' => 'fixture', 'empty.txt' => '');
    wp_mkdir_p($uploads . '/items');
    wp_mkdir_p($uploads . '/skip-me');
    foreach ($files as $name => $bytes) {
        file_put_contents($uploads . '/' . $name, $bytes);
    }
    file_put_contents($uploads . '/skip-me/excluded.txt', 'excluded');
    file_put_contents(WP_CONTENT_DIR . '/not-uploads.txt', 'excluded');

    $job = WPCB_Backup::start(array('uploads'), array('skip-me'));
    verify_flow($job['phase'] === 'scan', 'Could not start the job');
    $key = 'wpcb_job_' . $job['id'];
    $initial = get_option($key);
    $counts = array();
    for ($step = 0; !$job['done'] && $step < 25; ++$step) {
        clearstatcache();
        $job = WPCB_Backup::step($job['id']);
        verify_flow($job['phase'] !== 'error', 'Backup step failed. ' . $job['error']);
        $saved = get_option($key);
        verify_flow($saved['phase'] === $job['phase'], 'Persisted phase is stale');
        verify_flow(!array_key_exists('download_url', $saved['result']), 'Saved a download link');
        $counts[] = $saved['file_index'];
    }
    verify_flow($job['phase'] === 'done' && $job['percent'] == 100, 'Backup never completed');
    verify_flow(array_values(array_unique($counts)) === range(0, count($files)), 'Missed a file checkpoint');
    verify_flow($job['scan_bytes'] == array_sum(array_map('strlen', $files)), 'Incorrect scanned file size');
    verify_flow(!is_dir($initial['workdir']), 'Temporary backup files remain');
    verify_flow(WPCB_Plugin::active_job() === false, 'Completed job retained its lock');

    // Keep the signed response in memory only. Never print it, even on failure.
    $link = $job['result']['download_url'] ?? '';
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
    verify_flow(!empty($query['token']) && $query['file'] === $job['result']['file'], 'Missing live download');
    verify_flow(strpos(serialize(get_option($key)), $query['token']) === false, 'Link data in saved state');

    $path = $initial['zip_path'];
    clearstatcache();
    verify_flow(is_file($path) && filesize($path) === $job['result']['size'], 'Incorrect ZIP size');
    $zip = new ZipArchive();
    verify_flow($zip->open($path, ZipArchive::CHECKCONS) === true, 'Unreadable ZIP');
    try {
        verify_flow($zip->numFiles === count($files) + 1, 'Unexpected files in uploads-only backup');
        verify_flow($zip->getNameIndex(0) === 'wpcb-manifest.json', 'Manifest missing from first entry');
        $manifest = json_decode($zip->getFromIndex(0), true);
        verify_flow($manifest['plugin_version'] === WPCB_VERSION && $manifest['format'] === 2, 'Wrong version metadata');
        verify_flow($manifest['components'] === array('uploads') && $manifest['has_database'] === false, 'Wrong scope');
        foreach ($files as $name => $bytes) {
            verify_flow($zip->getFromName('wp-content/uploads/' . $name) === $bytes, 'Incorrect content for ' . $name);
        }
    } finally {
        $zip->close();
    }
    $listed = WPCB_Filesystem::list_backups();
    verify_flow(count($listed) === 1 && $listed[0]['manifest'] === $manifest, 'Backup missing from local inventory');
    echo "Passed $checks checks in $step steps for the uploads-only backup flow.\n";
} finally {
    cleanup_flow($root);
}
