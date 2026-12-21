<?php
/**
 * Run with php tests/run.php. Loads individual production classes, not a site.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}

if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "The PHP zip extension is required to check the generated archives.\n");
    exit(1);
}

function check($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$GLOBALS['checks'];
}

function clean_fixture($dir) {
    foreach (new FilesystemIterator($dir) as $file) {
        if ($file->isDir() && !$file->isLink()) {
            clean_fixture($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($dir);
}

function archive_round_trip($dir, $zip64) {
    $limit = WPCB_Zip_Writer::$zip64_threshold;
    // Exercise the ZIP64 encoder with small inputs, not a multi-GB allocation.
    if ($zip64) {
        WPCB_Zip_Writer::$zip64_threshold = 128;
    }

    try {
        $path = $dir . '/archive.zip';
        $side = $dir . '/directory.bin';
        $source = $dir . '/payload.bin';
        $bytes = str_repeat("\0\xffData!", 90000); // More than one 512 KiB copy.
        $name = 'uploads/örnek.bin';
        file_put_contents($source, $bytes);

        $zip = WPCB_Filesystem::open_write_at($path, 0);
        $cd = WPCB_Filesystem::open_write_at($side, 0);
        $offset = WPCB_Zip_Writer::append_file($zip, $cd, 0, $source, $name);
        $cd_offset = ftell($cd);
        check(ftell($zip) === (int) $offset, 'Incorrect checkpoint after a file copy');
        fclose($zip);
        fclose($cd);

        // A request wrote data but did not persist a new checkpoint.
        file_put_contents($path, 'unfinished entry', FILE_APPEND);
        file_put_contents($side, 'unfinished record', FILE_APPEND);
        $zip = WPCB_Filesystem::open_write_at($path, $offset);
        $cd = WPCB_Filesystem::open_write_at($side, $cd_offset);
        $offset = WPCB_Zip_Writer::append_string($zip, $cd, $offset, 'empty.txt', '');
        $offset = WPCB_Zip_Writer::append_string($zip, $cd, $offset, 'last.txt', 'complete');
        fclose($cd);
        clearstatcache(true, $side);
        WPCB_Zip_Writer::finish($zip, $side, $offset, 3);
        fclose($zip);

        $raw = file_get_contents($path);
        check((strpos($raw, "PK\x06\x06") !== false) === $zip64, 'Unexpected ZIP64 record');
        check(strpos($raw, 'unfinished') === false, 'Stale data survived a retry');
        $reader = new ZipArchive();
        check($reader->open($path, ZipArchive::CHECKCONS) === true, 'Invalid archive');
        check($reader->numFiles === 3, 'Unexpected number of entries');
        foreach (array($name => $bytes, 'empty.txt' => '', 'last.txt' => 'complete') as $entry => $expected) {
            check($reader->getFromName($entry) === $expected, 'Wrong content for ' . $entry);
        }
        $reader->close();

        // The fallback reader should also recover a complete local record
        // when the central directory is unavailable.
        $partial = $dir . '/local-records.zip';
        file_put_contents($partial, substr($raw, 0, (int) $offset));
        $out = $dir . '/restored.bin';
        check(WPCB_Filesystem::zip_extract_entry_streaming($partial, $name, $out), 'Fallback read failed');
        check(file_get_contents($out) === $bytes, 'Fallback data changed');

        // An incomplete final record must not overwrite the existing file.
        file_put_contents($partial, substr($raw, 0, (int) $offset - 1));
        check(!WPCB_Filesystem::zip_extract_entry_streaming($partial, 'last.txt', $out), 'Short copy accepted');
        check(file_get_contents($out) === $bytes, 'Short copy replaced the destination');
        check(!file_exists($out . '.wpcb-new'), 'Temporary extraction file left behind');
    } finally {
        WPCB_Zip_Writer::$zip64_threshold = $limit;
    }
}

function migration_cases() {
    $source = array('home_url' => 'https://old.test', 'site_url' => 'https://old.test/wp');
    $dest = array('home_url' => 'https://new.example.test', 'site_url' => 'https://new.example.test/core');
    $pairs = WPCB_Search_Replace::build_url_replacements($source, $dest);
    $migrate = function ($input) use ($pairs) {
        return WPCB_Search_Replace::recursive_replace($pairs['from'], $pairs['to'], $input);
    };

    $widget = function ($site) {
        return serialize(array(
            'content' => serialize(array('url' => $site['site_url'] . '/çizim.png')),
            'title' => 'Ürünler',
            'visible' => false,
            'count' => 0,
            'footer' => null,
        ));
    };
    check($migrate($widget($source)) === $widget($dest), 'Nested byte lengths or field types changed');
    check($migrate('http://old.test/a') === 'http://new.example.test/a', 'HTTP URL not migrated');
    check($migrate('//old.test/b') === '//new.example.test/b', 'Protocol-relative URL not migrated');
    check($migrate(json_encode($source['home_url'])) === json_encode($dest['home_url']), 'JSON URL not migrated');
    check($migrate('https://unrelated.test/a') === 'https://unrelated.test/a', 'Unrelated domain changed');
    check($migrate(serialize(false)) === serialize(false), 'Serialized false changed');
}

function cancellation_cases() {
    $job = WPCB_Backup::start(array('uploads'), array());
    check($job['phase'] === 'scan', 'Could not create a test backup');
    $id = $job['id'];
    $state = get_option('wpcb_job_' . $id);
    $saved = WPCB_Filesystem::get_backup_dir() . 'completed.zip';
    file_put_contents($saved, 'saved');
    file_put_contents($state['zip_path'], 'partial');
    file_put_contents($state['workdir'] . 'scratch', 'temporary');
    check(!empty(WPCB_Backup::start(array('uploads'), array())['error']), 'Second job bypassed lock');
    check(!empty(WPCB_Backup::cancel('job_missing')['error']), 'Unknown job was accepted');
    check(WPCB_Plugin::active_job()['id'] === $id, 'Unknown job cleared active lock');

    $result = WPCB_Backup::cancel($id);
    check(!empty($result['cancelled']), 'Cancel failed');
    check(!file_exists($state['zip_path']), 'Partial archive not removed');
    check(!is_dir($state['workdir']), 'Job directory not removed');
    check(file_get_contents($saved) === 'saved', 'Completed archive changed');
    check(WPCB_Plugin::active_job() === false, 'Lock not released');
    check(!get_option(WPCB_Plugin::RESUME_KEY), 'Resume pointer not cleared');
    check(WPCB_Backup::peek($id) === false, 'Cancelled job still resumable');
    check(!empty(WPCB_Backup::cancel($id)['error']), 'Cancelled twice');

    $state['phase'] = 'done';
    $state['zip_path'] = $saved;
    update_option('wpcb_job_' . $id, $state);
    check(!empty(WPCB_Backup::cancel($id)['error']), 'Finished job could be cancelled');
    check(file_get_contents($saved) === 'saved', 'Finished archive removed');
}

$checks = 0;
$dir = sys_get_temp_dir() . '/wpcb-' . bin2hex(random_bytes(10));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot create a temporary test directory');
}

try {
    define('ABSPATH', $dir . '/site/');
    define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
    define('MINUTE_IN_SECONDS', 60);
    require __DIR__ . '/wp-stubs.php';
    foreach (array('filesystem', 'zip-writer', 'search-replace', 'plugin', 'logger', 'backup') as $class) {
        require dirname(__DIR__) . '/wp-clone-backup/includes/class-wpcb-' . $class . '.php';
    }

    archive_round_trip($dir, false);
    archive_round_trip($dir, true);
    migration_cases();
    cancellation_cases();
    echo "Passed $checks checks for ZIP, simulated ZIP64, recovery, URL migration and cancellation.\n";
} finally {
    clean_fixture($dir);
}
