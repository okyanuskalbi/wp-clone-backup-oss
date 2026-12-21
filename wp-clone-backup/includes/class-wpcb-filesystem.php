<?php
/**
 * Filesystem helpers: backup directory, zip create/extract, file listing and
 * a signed (token based) secure download endpoint.
 *
 * @package WP_Clone_Backup
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}

class WPCB_Filesystem {

	/**
	 * Absolute path to the (protected) backup storage directory, with a
	 * trailing slash.
	 *
	 * @return string
	 */
	public static function get_backup_dir() {
		$upload = wp_upload_dir();
		$default = !empty($upload['basedir'])
			? trailingslashit($upload['basedir']) . 'wpcb-backups'
			: trailingslashit(WP_CONTENT_DIR) . 'wpcb-backups';
		$dir = (defined('WPCB_BACKUP_DIR') && WPCB_BACKUP_DIR)
			? (string) WPCB_BACKUP_DIR
			: $default;

		/**
		 * Change the local archive directory. Use an absolute path, preferably
		 * outside the public web root. The constant is easier for wp-config.php;
		 * this filter lets hosting/integration plugins select mounted storage.
		 *
		 * @param string $dir
		 * @param string $default
		 */
		$dir = (string) apply_filters('wpcb_backup_dir', $dir, $default);
		$dir = wp_normalize_path($dir);

		// Never accept a relative path: its meaning changes with the current
		// working directory and could make cleanup target the wrong location.
		$trimmed = untrailingslashit($dir);
		$blocked = array(
			untrailingslashit(wp_normalize_path(ABSPATH)),
			untrailingslashit(wp_normalize_path(WP_CONTENT_DIR)),
		);
		if (!empty($upload['basedir'])) {
			$blocked[] = untrailingslashit(wp_normalize_path($upload['basedir']));
		}
		if (!preg_match('#^(?:[A-Za-z]:/|/)#', $dir)
			|| '/' === $dir
			|| preg_match('#^[A-Za-z]:/$#', $dir)
			|| in_array($trimmed, $blocked, true)) {
			$dir = wp_normalize_path($default);
		}
		return trailingslashit($dir);
	}

	/**
	 * Create the backup directory and drop protection files so the contents
	 * cannot be browsed or downloaded directly over HTTP.
	 *
	 * @return bool True if the directory exists/was created and is writable.
	 */
	public static function ensure_backup_dir() {
		$dir = self::get_backup_dir();

		if (!is_dir($dir)) {
			wp_mkdir_p($dir);
		}

		// Cleanup code only touches directories carrying this ownership marker.
		// This is especially important when WPCB_BACKUP_DIR points at mounted or
		// otherwise shared storage.
		$marker = $dir . '.wpcb-storage';
		if (is_dir($dir) && !file_exists($marker)) {
			@file_put_contents($marker, "WP Clone & Backup storage\n");
		}

		// Apache: deny everything.
		$htaccess = $dir . '.htaccess';
		if (is_dir($dir) && !file_exists($htaccess)) {
			$rules  = "# WP Clone & Backup - deny direct access\n";
			$rules .= "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n";
			$rules .= "<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n";
			@file_put_contents($htaccess, $rules);
		}

		// Stop directory listing on servers that ignore .htaccess.
		$index = $dir . 'index.html';
		if (is_dir($dir) && !file_exists($index)) {
			@file_put_contents($index, '<!-- Silence is golden. -->');
		}

		// IIS / web.config.
		$webconfig = $dir . 'web.config';
		if (is_dir($dir) && !file_exists($webconfig)) {
			$xml  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n";
			$xml .= "  <system.webServer>\n    <authorization>\n      <deny users=\"*\" />\n";
			$xml .= "    </authorization>\n  </system.webServer>\n</configuration>\n";
			@file_put_contents($webconfig, $xml);
		}

		return is_dir($dir) && wp_is_writable($dir);
	}

	/**
	 * Map of backup "components" to their source directory and the path prefix
	 * used inside the archive (relative to the WordPress root).
	 *
	 * @return array<string,array{source:string,prefix:string}>
	 */
	public static function get_file_components() {
		$theme_root = get_theme_root();
		$upload     = wp_upload_dir();

		return array(
			'plugins' => array('source' => untrailingslashit(WP_PLUGIN_DIR), 'prefix' => 'wp-content/plugins'),
			'themes'  => array('source' => untrailingslashit($theme_root), 'prefix' => 'wp-content/themes'),
			'uploads' => array('source' => untrailingslashit($upload['basedir']), 'prefix' => 'wp-content/uploads'),
		);
	}

	/**
	 * Directory names inside wp-content that are always skipped for the
	 * "others" component (handled elsewhere or pointless to back up).
	 *
	 * @return string[]
	 */
	public static function others_skip_list() {
		$storage_name = basename(untrailingslashit(self::get_backup_dir()));
		return array_values(array_unique(array('plugins', 'themes', 'uploads', 'upgrade', 'cache', 'wpcb-backups', $storage_name)));
	}

	/**
	 * Write the full list of files to back up into $list_handle, one entry per
	 * line as "absolute_path\tarchive_path". Returns the number of files added.
	 *
	 * @param resource $list_handle  Open write handle.
	 * @param string[] $components   Selected components.
	 * @param string[] $exclude      Directory/file names to exclude.
	 * @return int
	 */
	public static function build_file_list($list_handle, array $components, array $exclude) {
		$count = 0;
		$map   = self::get_file_components();

		// Always exclude our own backup directory so backups never end up
		// inside other backups (it lives under wp-content/uploads).
		if (!in_array('wpcb-backups', $exclude, true)) {
			$exclude[] = 'wpcb-backups';
		}

		foreach (array('plugins', 'themes', 'uploads') as $component) {
			if (!in_array($component, $components, true) || empty($map[$component])) {
				continue;
			}
			$count += self::scan_dir($map[$component]['source'], $map[$component]['prefix'], $exclude, $list_handle);
		}

		// "others": remaining top-level entries in wp-content.
		if (in_array('others', $components, true)) {
			$skip = array_merge(self::others_skip_list(), $exclude);
			$entries = @scandir(WP_CONTENT_DIR);
			if (is_array($entries)) {
				foreach ($entries as $entry) {
					if ('.' === $entry || '..' === $entry || in_array($entry, $skip, true)) {
						continue;
					}
					$abs = trailingslashit(WP_CONTENT_DIR) . $entry;
					if (is_dir($abs)) {
						$count += self::scan_dir($abs, 'wp-content/' . $entry, $exclude, $list_handle);
					} elseif (is_file($abs)) {
						fwrite($list_handle, $abs . "\t" . 'wp-content/' . $entry . "\n");
						$count++;
					}
				}
			}
		}

		return $count;
	}

	/**
	 * Recursively scan a directory, writing "abs\tarchive" lines for each file.
	 *
	 * @return int Number of files written.
	 */
	private static function scan_dir($source, $prefix, array $exclude, $list_handle) {
		if (!is_dir($source)) {
			return 0;
		}
		$count  = 0;
		$source = untrailingslashit($source);
		$prefix = untrailingslashit($prefix);

		try {
			$dir_iterator = new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS);
			$backup_dir  = wp_normalize_path(untrailingslashit(self::get_backup_dir()));
			$filter = new RecursiveCallbackFilterIterator($dir_iterator, function ($current) use ($exclude, $backup_dir) {
				$current_path = wp_normalize_path($current->getPathname());
				if ($current_path === $backup_dir || 0 === strpos($current_path, $backup_dir . '/')) {
					return false;
				}
				return !in_array($current->getFilename(), $exclude, true);
			});
			$iterator = new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::LEAVES_ONLY);

			foreach ($iterator as $file) {
				if (!$file->isFile()) {
					continue;
				}
				$abs = $file->getPathname();
				$rel = ltrim(substr($abs, strlen($source)), '/\\');
				$rel = str_replace('\\', '/', $rel);
				fwrite($list_handle, $abs . "\t" . $prefix . '/' . $rel . "\n");
				$count++;
			}
		} catch (Exception $e) {
			// Unreadable path - skip it rather than abort the whole backup.
		}

		return $count;
	}

	// -----------------------------------------------------------------------
	// Zip helpers
	// -----------------------------------------------------------------------

	/**
	 * @return bool Whether the bundled ZipArchive extension is available.
	 */
	public static function has_ziparchive() {
		return class_exists('ZipArchive');
	}

	/**
	 * Add a single file to a zip archive (opening/closing each call so data is
	 * flushed to disk and memory stays low).
	 *
	 * @return bool
	 */
	public static function zip_add_file($zip_path, $file_abs, $archive_name) {
		if (!self::has_ziparchive()) {
			return false;
		}
		$zip = new ZipArchive();
		if (true !== $zip->open($zip_path, ZipArchive::CREATE)) {
			return false;
		}
		$ok = $zip->addFile($file_abs, $archive_name);
		$zip->close();
		return $ok;
	}

	/**
	 * Add a batch of files in a single open/close cycle (much faster than
	 * opening the archive per file). $pairs is a list of [abs_path, archive_name].
	 *
	 * @param string  $zip_path
	 * @param array[] $pairs
	 * @return int Number of files actually added.
	 */
	public static function zip_add_files_batch($zip_path, array $pairs) {
		if (!self::has_ziparchive()) {
			return 0;
		}
		$zip = new ZipArchive();
		if (true !== $zip->open($zip_path, ZipArchive::CREATE)) {
			return 0;
		}
		$added = 0;
		foreach ($pairs as $pair) {
			list($abs, $name) = $pair;
			if (is_file($abs) && is_readable($abs) && $zip->addFile($abs, $name)) {
				// Store without compression: most uploads (images/video/zip)
				// are already compressed, so deflating them is slow and
				// pointless and can trigger gateway timeouts on big files.
				if (method_exists($zip, 'setCompressionName')) {
					@$zip->setCompressionName($name, ZipArchive::CM_STORE);
				}
				$added++;
			}
		}
		$zip->close();
		return $added;
	}

	/**
	 * Add a string as a file inside the archive.
	 *
	 * @return bool
	 */
	public static function zip_add_string($zip_path, $archive_name, $contents) {
		if (!self::has_ziparchive()) {
			return false;
		}
		$zip = new ZipArchive();
		if (true !== $zip->open($zip_path, ZipArchive::CREATE)) {
			return false;
		}
		$ok = $zip->addFromString($archive_name, $contents);
		// Keep it stored (no deflate): our streaming reader — the fallback used
		// when ZipArchive cannot read a huge/damaged central directory — only
		// handles method 0 without a data descriptor. Matches WPCB_Zip_Writer,
		// which writes every backup entry stored.
		if ($ok && method_exists($zip, 'setCompressionName')) {
			@$zip->setCompressionName($archive_name, ZipArchive::CM_STORE);
		}
		$zip->close();
		return $ok;
	}

	/**
	 * Extract a batch of entries to absolute target paths, streaming each so
	 * memory stays low. $pairs is a list of [archive_name, target_abs].
	 *
	 * @return array{ok:int,errors:string[]}
	 */
	public static function extract_entries_batch($zip_path, array $pairs) {
		$out = array('ok' => 0, 'errors' => array());
		if (!self::has_ziparchive()) {
			$out['errors'][] = 'ZipArchive yok.';
			return $out;
		}
		$zip = new ZipArchive();
		if (true !== $zip->open($zip_path)) {
			$out['errors'][] = 'Arşiv açılamadı.';
			return $out;
		}
		foreach ($pairs as $pair) {
			list($name, $target) = $pair;
			if ('' === $name || '/' === substr($name, -1)) {
				continue; // directory entry
			}
			$dir = dirname($target);
			if (!is_dir($dir)) {
				wp_mkdir_p($dir);
			}
			$stream = $zip->getStream($name);
			if (!$stream) {
				$out['errors'][] = 'Okunamadı: ' . $name;
				continue;
			}
			// Write to a sibling temp file, then rename() into place. The rename
			// is atomic, so a PHP file being replaced is never observable in a
			// half-written state — a concurrent request either gets the old
			// version or the new one, never a truncated parse error.
			$tmp  = $target . '.wpcb-new';
			$dest = fopen($tmp, 'wb');
			if (!$dest) {
				fclose($stream);
				$out['errors'][] = 'Yazılamadı: ' . $target;
				continue;
			}
			stream_copy_to_stream($stream, $dest);
			fclose($dest);
			fclose($stream);
			if (!self::replace_into_place($tmp, $target)) {
				$out['errors'][] = 'Yerine taşınamadı: ' . $target;
				continue;
			}
			$out['ok']++;
		}
		$zip->close();
		return $out;
	}

	/**
	 * Extract a single entry to an absolute path.
	 *
	 * Falls back to the sequential streaming reader when ZipArchive cannot read
	 * the archive (e.g. a damaged central directory on an otherwise intact
	 * stored archive produced by our own writer).
	 *
	 * @return bool
	 */
	public static function extract_single($zip_path, $archive_name, $target_abs) {
		$res = self::extract_entries_batch($zip_path, array(array($archive_name, $target_abs)));
		if ($res['ok'] > 0) {
			return true;
		}
		return self::zip_extract_entry_streaming($zip_path, $archive_name, $target_abs);
	}

	/**
	 * Open $path for writing at exactly $offset, truncating anything beyond it.
	 *
	 * Multi-request jobs append to files across many HTTP requests. If a request
	 * dies AFTER writing some bytes but BEFORE its progress is saved, the retry
	 * would append the same data again after the orphaned partial bytes —
	 * silently corrupting every later offset in the file. Clamping the file back
	 * to the last saved offset before each write makes retries safe.
	 *
	 * @param string    $path
	 * @param int|float $offset Last known-good size (write position).
	 * @return resource|false
	 */
	public static function open_write_at($path, $offset) {
		$pos = (float) $offset;
		// 'c' = open for write without truncating, create if missing.
		$fh = fopen($path, 'cb');
		if (!$fh) {
			return false;
		}
		if ($pos <= PHP_INT_MAX) {
			ftruncate($fh, (int) $pos);
			fseek($fh, (int) $pos);
			return $fh;
		}
		// Offset beyond what this PHP can address (32-bit + >2 GB): clamping is
		// impossible, fall back to plain append (legacy behaviour).
		fclose($fh);
		return fopen($path, 'ab');
	}

	/**
	 * List entries by walking local file headers from the START of the archive,
	 * without ZipArchive. Works only for stored (uncompressed) archives like the
	 * ones our own writer produces, and survives a damaged/unreadable central
	 * directory. Returns [name, size, data_offset] triples or false.
	 *
	 * @return array[]|false
	 */
	public static function zip_list_entries_streaming($zip_path) {
		$fh = @fopen($zip_path, 'rb');
		if (!$fh) {
			return false;
		}
		$out    = array();
		$offset = 0.0;
		while (true) {
			if ($offset > PHP_INT_MAX) { // unaddressable on this PHP (32-bit)
				fclose($fh);
				return false;
			}
			if (0 !== fseek($fh, (int) $offset)) {
				break;
			}
			$hdr = fread($fh, 30);
			if (false === $hdr || strlen($hdr) < 4) {
				break;
			}
			$sig = substr($hdr, 0, 4);
			if ("\x50\x4b\x03\x04" !== $sig) {
				// Central directory / EOCD reached: done. Anything else: corrupt.
				if ("\x50\x4b\x01\x02" === $sig || "\x50\x4b\x05\x06" === $sig || "\x50\x4b\x06\x06" === $sig || "\x50\x4b\x06\x07" === $sig) {
					break;
				}
				fclose($fh);
				return false;
			}
			if (strlen($hdr) < 30) {
				fclose($fh);
				return false;
			}
			$flags     = unpack('v', substr($hdr, 6, 2))[1];
			$method    = unpack('v', substr($hdr, 8, 2))[1];
			$comp_size = (float) unpack('V', substr($hdr, 18, 4))[1];
			$usize     = (float) unpack('V', substr($hdr, 22, 4))[1];
			$name_len  = unpack('v', substr($hdr, 26, 2))[1];
			$extra_len = unpack('v', substr($hdr, 28, 2))[1];
			if (0 !== $method || ($flags & 0x0008)) {
				// Compressed or data-descriptor entries: not ours, let ZipArchive
				// handle this archive instead.
				fclose($fh);
				return false;
			}
			$name  = $name_len > 0 ? fread($fh, $name_len) : '';
			$extra = $extra_len > 0 ? fread($fh, $extra_len) : '';
			if (($name_len > 0 && strlen((string) $name) < $name_len) || ($extra_len > 0 && strlen((string) $extra) < $extra_len)) {
				fclose($fh);
				return false;
			}
			// ZIP64: real sizes live in the 0x0001 extra field.
			if (4294967295.0 === $comp_size || 4294967295.0 === $usize) {
				$p = 0;
				while ($p + 4 <= strlen($extra)) {
					$id  = unpack('v', substr($extra, $p, 2))[1];
					$len = unpack('v', substr($extra, $p + 2, 2))[1];
					if (0x0001 === $id && $len >= 16) {
						$usize     = self::u64_from(substr($extra, $p + 4, 8));
						$comp_size = self::u64_from(substr($extra, $p + 12, 8));
						break;
					}
					$p += 4 + $len;
				}
			}
			$data_offset = $offset + 30 + $name_len + $extra_len;
			if ('' !== $name && '/' !== substr($name, -1)) {
				$out[] = array($name, $usize, $data_offset);
			}
			$offset = $data_offset + $comp_size;
		}
		fclose($fh);
		return $out;
	}

	/**
	 * Copy $size stored bytes at $data_offset from an open archive handle into
	 * $target_abs (creating parent directories).
	 *
	 * @param resource  $zh
	 * @param int|float $data_offset
	 * @param int|float $size
	 * @return bool
	 */
	public static function copy_stored_from_handle($zh, $data_offset, $size, $target_abs) {
		$data_offset = (float) $data_offset;
		$size        = (float) $size;
		if ($data_offset > PHP_INT_MAX) {
			return false;
		}
		$dir = dirname($target_abs);
		if (!is_dir($dir)) {
			wp_mkdir_p($dir);
		}
		if (0 !== fseek($zh, (int) $data_offset)) {
			return false;
		}
		// Temp-then-rename: the swap is atomic, so a PHP file being replaced can
		// never be read half-written by a concurrent request.
		$tmp  = $target_abs . '.wpcb-new';
		$dest = fopen($tmp, 'wb');
		if (!$dest) {
			return false;
		}
		$remaining = $size;
		while ($remaining > 0) {
			$buf = fread($zh, (int) min(512 * 1024, $remaining));
			if (false === $buf || '' === $buf) {
				break;
			}
			fwrite($dest, $buf);
			$remaining -= strlen($buf);
		}
		fclose($dest);
		if ($remaining > 0) {
			@unlink($tmp);
			return false;
		}
		return self::replace_into_place($tmp, $target_abs);
	}

	/**
	 * Atomically move a fully-written temp file over its final path.
	 *
	 * @return bool
	 */
	private static function replace_into_place($tmp, $target) {
		if (@rename($tmp, $target)) {
			return true;
		}
		// Some filesystems refuse to rename over an existing file.
		@unlink($target);
		if (@rename($tmp, $target)) {
			return true;
		}
		@unlink($tmp);
		return false;
	}

	/**
	 * Extract one entry using the streaming walker (no ZipArchive).
	 *
	 * @return bool
	 */
	public static function zip_extract_entry_streaming($zip_path, $archive_name, $target_abs) {
		$entries = self::zip_list_entries_streaming($zip_path);
		if (!is_array($entries)) {
			return false;
		}
		foreach ($entries as $e) {
			if ($e[0] === $archive_name) {
				$zh = @fopen($zip_path, 'rb');
				if (!$zh) {
					return false;
				}
				$ok = self::copy_stored_from_handle($zh, $e[2], $e[1], $target_abs);
				fclose($zh);
				return $ok;
			}
		}
		return false;
	}

	/**
	 * Little-endian uint64 from 8 raw bytes, float-safe for 32-bit PHP.
	 *
	 * @return float
	 */
	private static function u64_from($bytes) {
		$lo = (float) unpack('V', substr($bytes, 0, 4))[1];
		$hi = (float) unpack('V', substr($bytes, 4, 4))[1];
		return $hi * 4294967296.0 + $lo;
	}

	/**
	 * One-line description of an archive's readability, for error logs.
	 *
	 * @return string
	 */
	public static function zip_diagnostics($zip_path) {
		return self::manifest_read_diagnostics($zip_path);
	}

	/**
	 * Read a single entry from a zip as a string. Returns false on failure.
	 *
	 * @return string|false
	 */
	public static function zip_read_entry($zip_path, $archive_name) {
		if (!self::has_ziparchive()) {
			return false;
		}
		$zip = new ZipArchive();
		if (true !== $zip->open($zip_path)) {
			return false;
		}
		$data = $zip->getFromName($archive_name);
		$zip->close();
		return $data;
	}

	/**
	 * Read the package manifest (wpcb-manifest.json) robustly.
	 *
	 * Tries a lightweight streaming read from the START of the file first (this
	 * is where format-2 backups put the manifest), then falls back to ZipArchive
	 * for older packages that wrote it last. Returns the JSON string or false.
	 *
	 * The streaming path is what makes multi-GB clones work on 32-bit PHP / old
	 * libzip: it never seeks past the first entry, so it cannot hit the 2 GB
	 * fseek wall that made ZipArchive return "manifest yok" on huge archives.
	 *
	 * @return string|false
	 */
	public static function read_manifest($zip_path) {
		$fast = self::read_manifest_fast($zip_path);
		if (false !== $fast) {
			return $fast;
		}
		// Older package (manifest written last) — needs ZipArchive, which can
		// only reach an end-of-file entry on 64-bit PHP with a modern libzip.
		$slow = self::zip_read_entry($zip_path, 'wpcb-manifest.json');
		if (false === $slow || '' === $slow) {
			WPCB_Logger::write('MANIFEST okunamadı: ' . self::manifest_read_diagnostics($zip_path));
		}
		return $slow;
	}

	/**
	 * Read wpcb-manifest.json from the very first local file header of the zip,
	 * without ZipArchive and without ever seeking toward the end of the file.
	 *
	 * Returns false if the first entry is not the manifest (e.g. an older
	 * format-1 package), so the caller can fall back to ZipArchive.
	 *
	 * @return string|false
	 */
	public static function read_manifest_fast($zip_path) {
		$fh = @fopen($zip_path, 'rb');
		if (!$fh) {
			return false;
		}
		// Fixed 30-byte local file header at offset 0.
		$hdr = fread($fh, 30);
		if (false === $hdr || strlen($hdr) < 30 || "\x50\x4b\x03\x04" !== substr($hdr, 0, 4)) {
			fclose($fh);
			return false; // not a local file header at the start
		}
		$method    = unpack('v', substr($hdr, 8, 2))[1];  // 0 = store, 8 = deflate
		$comp_size = unpack('V', substr($hdr, 18, 4))[1]; // compressed size (low 32)
		$name_len  = unpack('v', substr($hdr, 26, 2))[1];
		$extra_len = unpack('v', substr($hdr, 28, 2))[1];

		$name = $name_len > 0 ? fread($fh, $name_len) : '';
		if ('wpcb-manifest.json' !== $name) {
			fclose($fh);
			return false; // first entry isn't the manifest (older format)
		}
		if ($extra_len > 0) {
			fread($fh, $extra_len); // skip extra field
		}
		// The manifest is tiny and stored without ZIP64, so a sane size cap also
		// guards against a corrupt header pointing us at gigabytes of data.
		if ($comp_size <= 0 || $comp_size > 8 * 1024 * 1024) {
			fclose($fh);
			return false;
		}
		$data = fread($fh, (int) $comp_size);
		fclose($fh);
		if (false === $data || strlen($data) < (int) $comp_size) {
			return false;
		}
		if (8 === $method) { // deflate (we currently store, but stay safe)
			$data = function_exists('gzinflate') ? @gzinflate($data) : false;
		}
		return is_string($data) ? $data : false;
	}

	/**
	 * One-line description of why a manifest could not be read, for the log.
	 *
	 * @return string
	 */
	private static function manifest_read_diagnostics($zip_path) {
		$size = @filesize($zip_path);
		$bits = (PHP_INT_SIZE * 8) . '-bit PHP';
		$parts = array(
			'dosya=' . basename((string) $zip_path),
			'boyut=' . (false === $size ? 'okunamadı (32-bit + >2GB?)' : sprintf('%.0f bayt', (float) $size)),
			$bits,
		);
		if (class_exists('ZipArchive')) {
			$za   = new ZipArchive();
			$code = $za->open($zip_path);
			$parts[] = 'ZipArchive::open=' . ($code === true ? 'OK' : ('hata#' . $code));
			if (true === $code) {
				$parts[] = 'numFiles=' . $za->numFiles;
				$za->close();
			}
			if (defined('ZipArchive::LIBZIP_VERSION')) {
				$parts[] = 'libzip=' . ZipArchive::LIBZIP_VERSION;
			}
		} else {
			$parts[] = 'ZipArchive=yok';
		}
		return implode(', ', $parts);
	}

	/**
	 * Return entries as [name, uncompressed_size] pairs.
	 *
	 * @return array[]|false
	 */
	public static function zip_list_entries_with_size($zip_path) {
		if (!self::has_ziparchive()) {
			return false;
		}
		$zip = new ZipArchive();
		if (true !== $zip->open($zip_path)) {
			return false;
		}
		$out = array();
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$st = $zip->statIndex($i);
			if (is_array($st)) {
				$out[] = array($st['name'], (int) $st['size']);
			}
		}
		$zip->close();
		return $out;
	}

	/**
	 * Return the list of entry names in a zip.
	 *
	 * @return string[]|false
	 */
	public static function zip_list_entries($zip_path) {
		if (!self::has_ziparchive()) {
			return false;
		}
		$zip = new ZipArchive();
		if (true !== $zip->open($zip_path)) {
			return false;
		}
		$names = array();
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$names[] = $zip->getNameIndex($i);
		}
		$zip->close();
		return $names;
	}

	// -----------------------------------------------------------------------
	// Backup listing / deletion
	// -----------------------------------------------------------------------

	/**
	 * Keep an uploaded or remotely downloaded package after a failed restore by
	 * giving it a normal backup filename. It then appears in the backup list and
	 * can be selected for a clean retry instead of becoming an invisible
	 * ".incoming" file.
	 *
	 * @param string $path Absolute package path inside the backup directory.
	 * @return string|false New absolute path, or false when it cannot be kept.
	 */
	public static function preserve_recovery_package($path) {
		$dir = self::get_backup_dir();
		if (!is_file($path) || wp_normalize_path(dirname($path)) !== wp_normalize_path(untrailingslashit($dir))) {
			return false;
		}
		if (0 === strpos(basename($path), 'wpcb-')) {
			return $path;
		}
		$name = 'wpcb-recovery-' . gmdate('Ymd-His') . '-' . wp_generate_password(6, false, false) . '.zip';
		$dest = $dir . $name;
		return @rename($path, $dest) ? $dest : false;
	}

	/**
	 * List completed backups (newest first) with metadata read from each
	 * archive's manifest.
	 *
	 * @return array[]
	 */
	public static function list_backups() {
		$dir = self::get_backup_dir();
		$out = array();
		if (!is_dir($dir)) {
			return $out;
		}
		$files = glob($dir . 'wpcb-*.zip');
		if (!is_array($files)) {
			return $out;
		}
		foreach ($files as $path) {
			$file     = basename($path);
			$manifest = self::read_manifest($path);
			$meta     = $manifest ? json_decode($manifest, true) : array();
			$out[] = array(
				'file'       => $file,
				'size'       => filesize($path),
				'size_human' => size_format(filesize($path)),
				'mtime'      => filemtime($path),
				'date'       => date_i18n('Y-m-d H:i', filemtime($path)),
				'manifest'   => is_array($meta) ? $meta : array(),
			);
		}
		usort($out, function ($a, $b) {
			return $b['mtime'] <=> $a['mtime'];
		});
		return $out;
	}

	/**
	 * Delete a backup archive by its basename. Returns true on success.
	 *
	 * @return bool
	 */
	public static function delete_backup($file) {
		$path = self::safe_backup_path($file);
		if ($path && file_exists($path)) {
			return unlink($path);
		}
		return false;
	}

	/**
	 * Resolve a user supplied basename to a real path inside the backup dir,
	 * guarding against directory traversal. Returns false if invalid.
	 *
	 * @return string|false
	 */
	public static function safe_backup_path($file) {
		$file = basename(wp_unslash($file));
		if (!preg_match('/^[A-Za-z0-9._-]+\.zip$/', $file)) {
			return false;
		}
		return self::get_backup_dir() . $file;
	}

	// -----------------------------------------------------------------------
	// Signed download endpoint (used by manual download + remote "pull")
	// -----------------------------------------------------------------------

	/**
	 * Build a signed, time limited URL that streams a backup file through
	 * WordPress (the file itself stays in the protected directory).
	 *
	 * @param string $file        Backup basename.
	 * @param int    $ttl_seconds Seconds the link stays valid.
	 * @return string
	 */
	public static function get_signed_download_url($file, $ttl_seconds = 3600) {
		$file    = basename($file);
		$expires = time() + (int) $ttl_seconds;
		$token   = self::download_token($file, $expires);
		return add_query_arg(
			array(
				'wpcb_download' => '1',
				'file'          => rawurlencode($file),
				'expires'       => $expires,
				'token'         => $token,
			),
			home_url('/')
		);
	}

	/**
	 * HMAC token tying a filename to an expiry, using the site secret.
	 *
	 * @return string
	 */
	private static function download_token($file, $expires) {
		return hash_hmac('sha256', $file . '|' . $expires, self::get_download_secret());
	}

	/**
	 * Return the site-unique secret used to sign download links, generating and
	 * persisting one if it is missing or too short. This self-heals installs
	 * where the plugin was updated without re-running activation, or where the
	 * option was lost, so a signed link can never fall back to an empty (and
	 * therefore trivially forgeable) key.
	 *
	 * @return string
	 */
	private static function get_download_secret() {
		$secret = get_option('wpcb_download_secret');
		if (!is_string($secret) || strlen($secret) < 32) {
			$secret = wp_generate_password(64, true, true);
			update_option('wpcb_download_secret', $secret, false);
		}
		return $secret;
	}

	/**
	 * init hook: stream a backup file if a valid signed request is present.
	 */
	public static function maybe_serve_download() {
		if (empty($_GET['wpcb_download'])) {
			return;
		}

		// Prevent PHP from timing out or stopping early while streaming. This
		// must come before any output so it applies to the entire response.
		@set_time_limit(0);
		ignore_user_abort(true);

		$file    = isset($_GET['file']) ? basename(wp_unslash($_GET['file'])) : '';
		$expires = isset($_GET['expires']) ? (int) $_GET['expires'] : 0;
		$token   = isset($_GET['token']) ? (string) wp_unslash($_GET['token']) : '';

		if ('' === $file || $expires < time()) {
			status_header(403);
			die('Link expired.');
		}

		$expected = self::download_token($file, $expires);
		if (!hash_equals($expected, $token)) {
			status_header(403);
			die('Invalid token.');
		}

		$path = self::safe_backup_path($file);
		if (!$path || !file_exists($path)) {
			status_header(404);
			die('Not found.');
		}

		// Size as a float so a >2 GB length is never truncated to a 32-bit int.
		$size = filesize($path);
		if (false === $size || $size < 0) {
			// 32-bit PHP cannot even stat a file larger than 2 GB.
			WPCB_Logger::write('DOWNLOAD: dosya boyutu okunamadı (büyük olasılıkla 32-bit PHP + 2 GB üzeri): ' . $file);
			status_header(500);
			die('Dosya boyutu okunamadı. 2 GB üzeri paketler için kaynak sunucuda 64-bit PHP gerekir.');
		}
		$size  = (float) $size;
		$start = 0.0;
		$end   = $size - 1;
		$partial = false;

		// Support HTTP Range so large packages can be pulled in chunks (and
		// resumed) instead of in one timeout-prone request. Bounds are parsed as
		// floats so byte offsets beyond 2 GB stay exact on 32-bit PHP.
		if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d+)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
			$partial = true;
			$start   = (float) $m[1];
			if ('' !== $m[2]) {
				$end = (float) $m[2];
			}
			if ($end >= $size) {
				$end = $size - 1;
			}
			if ($start > $end || $start >= $size) {
				status_header(416);
				header('Content-Range: bytes */' . sprintf('%.0f', $size));
				exit;
			}
		}

		// Hard limit of 32-bit PHP: fseek() / fread() cannot address a position
		// beyond 2 GB, so a large package can be served up to ~2 GB and then
		// silently stalls. Detect it and fail loudly with a clear, logged reason
		// instead (the pulling site surfaces this as an HTTP 500).
		if (PHP_INT_SIZE < 8 && ($size > 2147483647 || $end > 2147483647)) {
			WPCB_Logger::write(
				'DOWNLOAD reddedildi: 32-bit PHP, 2 GB üzeri konum sunulamıyor (file=' . $file .
				', size=' . sprintf('%.0f', $size) . ', istenen son=' . sprintf('%.0f', $end) .
				'). Kaynak sitede 64-bit PHP gerekir.'
			);
			status_header(500);
			header('X-WPCB-Error: 32bit-2gb-limit');
			die('Bu paket 2 GB üzerindedir ve kaynak sunucu 32-bit PHP kullandığından kısmi indirme (Range) sunulamıyor. Kaynak sitede 64-bit PHP gerekir.');
		}

		$length = $end - $start + 1;

		nocache_headers();
		header('Accept-Ranges: bytes');
		header('Content-Type: application/zip');
		header('Content-Disposition: attachment; filename="' . $file . '"');
		header('X-Content-Type-Options: nosniff');
		if ($partial) {
			status_header(206);
			header('Content-Range: bytes ' . sprintf('%.0f', $start) . '-' . sprintf('%.0f', $end) . '/' . sprintf('%.0f', $size));
		}
		header('Content-Length: ' . sprintf('%.0f', $length));

		// Discard (not flush) any WordPress output buffering so no HTML
		// fragments or PHP notices contaminate the binary ZIP stream.
		while (@ob_get_level() > 0) { @ob_end_clean(); }
		$fh = fopen($path, 'rb');
		if ($fh) {
			if ($start > 0) {
				fseek($fh, (int) $start);
			}
			$remaining = $length; // float-safe byte counter
			while ($remaining > 0 && !feof($fh)) {
				$buf = fread($fh, (int) min(512 * 1024, $remaining));
				if (false === $buf || '' === $buf) {
					break;
				}
				echo $buf;
				$remaining -= strlen($buf);
				flush();
			}
			fclose($fh);
		}
		exit;
	}
}
