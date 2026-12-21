<?php
/**
 * Minimal WordPress surface for standalone fixture tests only.
 * No database, external requests, hooks, sessions or scheduled work.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

if (PHP_SAPI !== 'cli' || !defined('ABSPATH')) {
    exit(1);
}

function home_url() { return 'https://source.test'; }
function wp_parse_url($url, $component) { return parse_url($url, $component); }
function untrailingslashit($value) { return rtrim($value, '/\\'); }
function trailingslashit($value) { return untrailingslashit($value) . '/'; }
function wp_normalize_path($path) { return str_replace('\\', '/', $path); }
function wp_upload_dir() { return array('basedir' => WP_CONTENT_DIR . '/uploads'); }
function wp_mkdir_p($path) { return is_dir($path) || mkdir($path, 0700, true); }
function wp_is_writable($path) { return is_writable($path); }
function sanitize_file_name($name) { return basename($name); }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_-]/', '', strtolower($key)); }
function wp_generate_password($length) { return substr(bin2hex(random_bytes($length)), 0, $length); }
function size_format($value) { return $value . ' B'; }
function apply_filters($hook, $value) { return $value; }
function do_action($hook) {}

function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value) { $GLOBALS['options'][$key] = $value; }
function delete_option($key) { unset($GLOBALS['options'][$key]); }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value) { $GLOBALS['transients'][$key] = $value; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); }

// Recognize the serialized scalars and arrays used by migration_cases().
function is_serialized($data) {
    return in_array($data, array('N;', 'b:0;'), true)
        || (is_string($data) && @unserialize($data, array('allowed_classes' => false)) !== false);
}
