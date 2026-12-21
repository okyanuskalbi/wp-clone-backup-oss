<?php
/**
 * Run separately with php tests/privacy.php. No WordPress or network access.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}

// The transport handles literal addresses only. No DNS or HTTP library is used.
function wp_safe_remote_head($url, $args) {
    $GLOBALS['requests'][] = array('HEAD', $args['redirection']);
    return array('code' => 200, 'content-length' => '12');
}
function wp_safe_remote_get($url, $args) {
    $GLOBALS['requests'][] = array($args['headers']['Range'], $args['redirection']);
    if ($GLOBALS['reply'] === 'exception') {
        throw new RuntimeException('Transfer interrupted at ' . $url);
    }
    return $GLOBALS['reply'];
}
function is_wp_error($response) { return false; }
function wp_remote_retrieve_response_code($response) { return $response['code']; }
function wp_remote_retrieve_header($response, $key) { return $response[$key] ?? ''; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function wp_json_encode($data, $flags = 0) { return json_encode($data, $flags); }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function home_url() { return 'https://destination.test'; }
function site_url() { return home_url(); }
function wp_upload_dir() { return array('basedir' => WP_CONTENT_DIR . '/uploads'); }
function untrailingslashit($s) { return rtrim($s, '/\\'); }
function trailingslashit($s) { return untrailingslashit($s) . '/'; }
function wp_normalize_path($s) { return str_replace('\\', '/', $s); }
function wp_mkdir_p($path) { return is_dir($path) || mkdir($path, 0700, true); }
function wp_is_writable($path) { return is_writable($path); }
function wp_generate_password($length) { return substr(bin2hex(random_bytes($length)), 0, $length); }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value) { $GLOBALS['options'][$key] = $value; }
function delete_option($key) { unset($GLOBALS['options'][$key]); }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value) { $GLOBALS['transients'][$key] = $value; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); }
function apply_filters($hook, $value) { return $value; }
function do_action($hook, ...$args) { $GLOBALS['events'][$hook] = $args; }
function size_format($value) { return $value . ' B'; }

function verify($ok, $message) {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$GLOBALS['checks'];
}

function test_redaction($marker) {
    $url = 'https://source.test/archive/' . $marker;
    $cases = array(
        'URL' => 'Download ' . $url . '?part=1',
        'Authorization' => 'Authorization: Bearer ' . $marker,
        'Cookies' => "Cookie: a=$marker\r\nSet-Cookie: b=$marker",
        'Parameter' => 'access_token=' . $marker,
        'Quoted field' => 'password: "example ' . $marker . '"',
        'Mixed case' => 'Api-Key=' . $marker,
        'Structured field' => array('secret' => $marker),
        'JSON-escaped URL' => json_encode(array('url' => $url)),
        'JSON cookie' => json_encode(array('Cookie' => 'a=' . $marker)),
        'Structured URL' => array('url' => $url),
        'Structured header' => array('Authorization' => 'Bearer ' . $marker),
    );
    foreach ($cases as $label => $input) {
        $out = WPCB_Logger::redact($input);
        verify($out !== '' && strpos($out, $marker) === false, "$label still visible in diagnostic");
    }
    $plain = 'Retry after HTTP 503';
    verify(WPCB_Logger::redact($plain) === $plain, 'Ordinary diagnostic changed');
    WPCB_Logger::write('Retry ' . $url);
    verify(strpos(file_get_contents(WPCB_Logger::path()), $marker) === false, 'Log write retained URL');
    file_put_contents(WPCB_Logger::path(), "Old entry $url\n", FILE_APPEND);
    verify(strpos(WPCB_Logger::tail(), $marker) === false, 'Log tail revealed a previous URL');
}

function test_download($source, $marker, $reply) {
    global $requests, $events;
    $requests = $events = array();
    $job = WPCB_Restore::start_download($source, array());
    verify($job['phase'] === 'download', 'Fixture download did not start');
    verify(strpos(serialize(array($job, $events)), $marker) === false, 'Source exposed by start event');

    $id = $job['id'];
    $GLOBALS['reply'] = array('code' => 206, 'content-range' => 'bytes 0-3/12', 'body' => 'abcd');
    $progress = WPCB_Restore::step($id);
    $state = get_option('wpcb_job_' . $id);
    verify($progress['phase'] === 'download' && (int) $state['download_offset'] === 4, 'Valid range rejected');
    verify(file_get_contents($state['zip_path']) === 'abcd', 'First piece changed');
    verify(strpos(serialize($progress), $marker) === false, 'Source exposed by progress');

    $GLOBALS['reply'] = $reply;
    $failed = WPCB_Restore::step($id);
    $state = get_option('wpcb_job_' . $id);
    verify($requests === array(array('HEAD', 0), array('bytes=0-3', 0), array('bytes=4-7', 0)),
        'Unexpected range, redirect setting or request count');
    verify($failed['phase'] === 'error' && !empty($events['wpcb_restore_failed']), 'Bad reply accepted');
    verify((int) $state['download_offset'] === 4, 'Offset advanced after rejection');
    verify(!is_file($state['zip_path']) || file_get_contents($state['zip_path']) === 'abcd',
        'Rejected data written to disk');
    verify(!isset($state['download_url']), 'Terminal state retained download URL');
    $visible = serialize(array($events, $failed, $state, WPCB_Logger::tail()));
    verify(strpos($visible, $marker) === false, 'Failed transfer exposed source details');
}

$checks = 0;
$requests = array();
$wpdb = (object) array('prefix' => 'wp_');
$dir = sys_get_temp_dir() . '/wpcb-privacy-' . bin2hex(random_bytes(10));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Unable to create temporary directory');
}

try {
    define('ABSPATH', $dir . '/site/');
    define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
    define('WPCB_DOWNLOAD_CHUNK', 4);
    define('WPCB_DOWNLOAD_TIMEOUT', 5);
    foreach (array('filesystem', 'logger', 'plugin', 'restore') as $class) {
        require dirname(__DIR__) . '/wp-clone-backup/includes/class-wpcb-' . $class . '.php';
    }

    $marker = bin2hex(random_bytes(10));
    foreach (array('http://1.1.1.1/', 'https://10.0.0.1/', 'https://127.0.0.1/') as $invalid) {
        $job = WPCB_Restore::start_download($invalid . $marker, array());
        verify($job['phase'] === 'error' && empty($job['id']), 'Disallowed source accepted');
        verify(strpos(serialize($job), $marker) === false, 'Rejection included source URL');
    }
    verify(!$requests, 'A rejected source reached the mocked transport');

    $source = 'https://1.1.1.1/package/' . $marker;
    foreach (array(
        array('code' => 206, 'content-range' => 'bytes 0-3/12', 'body' => 'abcd'),
        array('code' => 206, 'content-range' => 'bytes 4-7/12', 'body' => 'ef'),
        array('code' => 206, 'content-range' => 'bytes 4-7/16', 'body' => 'efgh'),
        array('code' => 206, 'content-range' => 'bytes 4-8/12', 'body' => 'efghi'),
        array('code' => 206, 'body' => 'efgh'),
        array('code' => 200, 'body' => 'abcdefghijkl'),
        'exception',
    ) as $reply) {
        test_download($source, $marker, $reply);
    }
    test_redaction($marker);
    echo "Passed $checks checks for diagnostic privacy and mocked range transfers.\n";
} finally {
    $files = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isDir() && !$file->isLink()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($dir);
}
