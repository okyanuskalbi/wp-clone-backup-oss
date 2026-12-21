<?php
/**
 * SQL import checkpoints with a disposable file and a fake wpdb.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}
define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/wp-clone-backup/includes/class-wpcb-database.php';

class FixtureDB {
    public $seen = array();
    public $last_error = '';
    public $suppress = false;
    public $show = false;
    public function suppress_errors($state) {
        $old = $this->suppress;
        $this->suppress = $state;
        return $old;
    }
    public function hide_errors() {
        $old = $this->show;
        $this->show = false;
        return $old;
    }
    public function show_errors() { $this->show = true; }
    public function query($statement) {
        $this->seen[] = $statement;
        if (count($this->seen) === 2) {
            $this->last_error = bin2hex(random_bytes(16));
            return false;
        }
        return 1;
    }
}
function assert_db($ok) {
    if (!$ok) {
        throw new RuntimeException('Database fixture failed at check ' . ($GLOBALS['checks'] + 1));
    }
    ++$GLOBALS['checks'];
}
$checks = 0;
$wpdb = new FixtureDB();
$file = tempnam(sys_get_temp_dir(), 'wpcb-db-');
if (false === $file) { exit(1); }
try {
    $data = "-- fixture\n\nSELECT * FROM " . WPCB_Database::PREFIX_TOKEN . "posts;\nSELECT 1;\nSELECT 2;\n";
    file_put_contents($file, $data);
    $a = WPCB_Database::import_chunk($file, 0, 'stage_', 13);
    assert_db($a['queries'] === 1 && !$a['done']);
    assert_db($wpdb->seen === array('SELECT * FROM stage_posts;'));
    assert_db(empty($a['errors']));
    $b = WPCB_Database::import_chunk($file, $a['offset'], 'stage_', 1024);
    assert_db($b['done'] && $b['offset'] === strlen($data));
    assert_db($b['queries'] === 2 && count($wpdb->seen) === 3);
    assert_db(count($b['errors']) === 1);
    assert_db(strpos(serialize($b), $wpdb->last_error) === false);
    assert_db(!$wpdb->suppress && !$wpdb->show);
    echo "Passed $checks checks for SQL checkpoints, prefix replacement and error privacy.\n";
} finally {
    unlink($file);
}
