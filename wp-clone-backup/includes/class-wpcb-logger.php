<?php
/**
 * Tiny file logger. Writes to a single rotating log inside the protected
 * backup directory so we can see *why* a backup/restore failed - including
 * uncatchable fatals (e.g. memory exhaustion) captured by a shutdown handler.
 *
 * @package WP_Clone_Backup
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}

class WPCB_Logger {

	const MAX_BYTES  = 1048576; // 1 MB
	const KEEP_LINES = 400;

	/**
	 * Absolute path of the log file.
	 *
	 * @return string
	 */
	public static function path() {
		return WPCB_Filesystem::get_backup_dir() . 'wpcb-debug.log';
	}

	/**
	 * Keep signed links, common credential fields and request headers out of
	 * diagnostics. Operators must still review logs before sharing them.
	 */
	public static function redact($message) {
		$text = is_string($message) ? $message : wp_json_encode($message, JSON_UNESCAPED_SLASHES);
		$text = str_replace('\\/', '/', (string) $text);
		$text = preg_replace('~https?://[^\s<>"\x27]+~i', '[url]', (string) $text);
		$text = preg_replace('~\b(authorization|set-cookie|cookie)["\x27]?\s*[:=][^\r\n]*~i', '$1: [redacted]', (string) $text);
		$text = preg_replace('~\b((?:[a-z0-9]+[_-])*(?:token|api[_-]?key|pass(?:word)?|secret|signature|user_pass|nonce))\b["\x27]?\s*[:=]\s*(?:"[^"]*"|\x27[^\x27]*\x27|[^\s&;,]+)~i', '$1=[redacted]', (string) $text);
		return (string) $text;
	}

	/**
	 * Append a line to the log.
	 *
	 * @param string $message
	 */
	public static function write($message) {
		$dir = WPCB_Filesystem::get_backup_dir();
		if (!is_dir($dir)) {
			WPCB_Filesystem::ensure_backup_dir();
		}
		$path = self::path();
		$line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . self::redact($message) . "\n";
		@file_put_contents($path, $line, FILE_APPEND | LOCK_EX);

		if (@filesize($path) > self::MAX_BYTES) {
			self::rotate();
		}
	}

	/**
	 * Keep only the most recent lines so the log can never grow without bound.
	 */
	private static function rotate() {
		$path = self::path();
		$content = @file($path, FILE_IGNORE_NEW_LINES);
		if (is_array($content) && count($content) > self::KEEP_LINES) {
			$kept = array_slice($content, -self::KEEP_LINES);
			@file_put_contents($path, "-- (eski kayıtlar kırpıldı) --\n" . implode("\n", $kept) . "\n", LOCK_EX);
		}
	}

	/**
	 * Return the last $lines lines of the log (newest at the bottom).
	 *
	 * @param int $lines
	 * @return string
	 */
	public static function tail($lines = 250) {
		$path = self::path();
		if (!file_exists($path)) {
			return '';
		}
		$content = @file($path, FILE_IGNORE_NEW_LINES);
		if (!is_array($content)) {
			return '';
		}
		$content = array_slice($content, -$lines);
		return self::redact(implode("\n", $content));
	}

	/**
	 * Delete the log file.
	 */
	public static function clear() {
		$path = self::path();
		if (file_exists($path)) {
			@unlink($path);
		}
	}
}
