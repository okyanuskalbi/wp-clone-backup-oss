<?php
/**
 * Backup engine: a resumable state machine driven by repeated AJAX "step"
 * calls so it never trips PHP's execution-time or memory limits.
 *
 * Phases: init -> database -> files -> finalize -> done.
 *
 * @package WP_Clone_Backup
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}

class WPCB_Backup {

	/**
	 * Begin a backup job and return its initial state.
	 *
	 * @param string[] $components
	 * @param string[] $exclude
	 * @param string   $origin     manual|scheduled
	 * @return array
	 */
	public static function start(array $components, array $exclude, $origin = 'manual') {
		global $wpdb;

		if (!WPCB_Filesystem::ensure_backup_dir()) {
			return self::error_state('Yedek klasörü oluşturulamadı veya yazılabilir değil.');
		}

		// Refuse to start while another heavy job is actively running.
		$busy = WPCB_Plugin::is_busy();
		if ($busy) {
			$kind = (isset($busy['type']) && 'restore' === $busy['type']) ? 'geri yükleme' : 'yedekleme';
			return self::error_state('Şu anda devam eden bir ' . $kind . ' işlemi var. Lütfen tamamlanmasını bekleyin ya da birkaç dakika sonra tekrar deneyin.');
		}

		/**
		 * Filter the components that will be backed up (database, plugins,
		 * themes, uploads, others). Extensions can force-include or drop items.
		 *
		 * @param string[] $components
		 * @param string[] $exclude
		 */
		$components = (array) apply_filters('wpcb_backup_components', $components, $exclude);

		$id      = 'job_' . wp_generate_password(12, false, false);
		$workdir = WPCB_Filesystem::get_backup_dir() . '.tmp-' . $id . '/';
		wp_mkdir_p($workdir);

		$host     = sanitize_file_name(wp_parse_url(home_url(), PHP_URL_HOST));
		$zip_name = 'wpcb-' . ($host ? $host : 'site') . '-' . gmdate('Ymd-His') . '-' . wp_generate_password(6, false, false) . '.zip';

		$state = array(
			'id'             => $id,
			'type'           => 'backup',
			'origin'         => ('scheduled' === $origin ? 'scheduled' : 'manual'),
			'phase'          => 'scan',
			'components'     => array_values($components),
			'exclude'        => array_values(array_filter(array_map('trim', $exclude))),
			'workdir'        => $workdir,
			'zip_path'       => WPCB_Filesystem::get_backup_dir() . $zip_name,
			'zip_name'       => $zip_name,
			'sql_path'       => $workdir . 'database.sql',
			'filelist_path'  => $workdir . 'filelist.txt',
			'filelist_offset'=> 0,
			'scan_listed'    => false,
			'scan_offset'    => 0,
			'scan_file_bytes'=> 0,
			'scan_db_bytes'  => 0,
			'scan_bytes'     => 0,
			'tables'         => array(),
			'table_index'    => 0,
			'table_offset'   => 0,
			'cur_started'    => false,
			'cur_last'       => null,
			'total_rows'     => 0,
			'done_rows'      => 0,
			'total_files'    => 0,
			'file_index'     => 0,
			'zip_offset'     => 0,
			'entry_count'    => 0,
			'cdir_path'      => $workdir . 'cdir.bin',
			'cdir_offset'    => 0,
			'sql_offset'     => 0,
			'manifest'       => array(),
			'started'        => time(),
			'log'            => array(),
			'error'          => '',
			'result'         => array(),
		);

		self::log($state, 'Yedekleme başlatıldı.');
		WPCB_Plugin::lock_job($id, 'backup');
		self::save($state);

		/**
		 * Fires once a backup job has been created (before the first step runs).
		 *
		 * @param string $id
		 * @param array  $state
		 */
		do_action('wpcb_backup_started', $id, $state);

		return self::public_state($state);
	}

	/**
	 * Advance a job by one step.
	 *
	 * @param string $id
	 * @return array
	 */
	public static function step($id) {
		$state = self::load($id);
		if (!$state) {
			return self::error_state('İş bulunamadı (zaman aşımına uğramış olabilir).');
		}
		if (get_transient('wpcb_cancelled_' . sanitize_key($id))) {
			$state['phase'] = 'error';
			$state['error'] = 'Yedekleme kullanıcı tarafından iptal edildi.';
			$state['done'] = true;
			self::save($state);
			WPCB_Plugin::unlock_job($state['id']);
			return self::public_state($state);
		}

		try {
			switch ($state['phase']) {
				case 'scan':
					self::do_scan($state);
					break;
				case 'init':
					self::do_init($state);
					break;
				case 'database':
					self::do_database($state);
					break;
				case 'files':
					self::do_files($state);
					break;
				case 'finalize':
					self::do_finalize($state);
					break;
				case 'verify':
					self::do_verify($state);
					break;
			}
		} catch (\Throwable $e) {
			$ctx = $state['phase'];
			if ('database' === $state['phase'] && isset($state['tables'][$state['table_index']]['name'])) {
				$ctx .= ' / tablo: ' . $state['tables'][$state['table_index']]['name'] . ' @offset ' . $state['table_offset'];
			} elseif ('files' === $state['phase']) {
				$ctx .= ' / dosya #' . $state['file_index'];
			}
			$state['phase'] = 'error';
			$state['error'] = WPCB_Logger::redact($e->getMessage());
			self::log($state, 'HATA: ' . $e->getMessage());
			WPCB_Logger::write('BACKUP hata [' . $ctx . ']: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
		}

		// Keep the lock fresh while running; release it once we reach a terminal
		// phase so the next job can start immediately.
		if (in_array($state['phase'], array('done', 'error'), true)) {
			WPCB_Plugin::unlock_job($state['id']);
			if ('error' === $state['phase']) {
				/** Fires when a backup job fails. @param string $error @param array $state */
				do_action('wpcb_backup_failed', $state['error'], $state);
			}
		} else {
			WPCB_Plugin::lock_job($state['id'], 'backup');
		}

		self::save($state);
		return self::public_state($state);
	}

	// -----------------------------------------------------------------------
	// Phases
	// -----------------------------------------------------------------------

	/**
	 * Pre-backup scan: measure the total size (files + database) in advance and
	 * report it, before any archiving work starts. The file list is built here
	 * once (it is reused by the files phase). On a large site the file-size pass
	 * is chunked across steps so it never trips the execution-time limit.
	 *
	 * The 'wpcb_backup_size_allowed'
	 * filter receives the measured byte total and can return an error string to
	 * block an over-quota backup.
	 */
	private static function do_scan(array &$state) {
		// Step 1: build the file list once + take the (instant) DB size estimate.
		if (empty($state['scan_listed'])) {
			$file_components = array_intersect($state['components'], array('plugins', 'themes', 'uploads', 'others'));
			if (!empty($file_components)) {
				$lh = fopen($state['filelist_path'], 'wb');
				if (!$lh) {
					throw new Exception('Dosya listesi oluşturulamadı.');
				}
				$state['total_files'] = WPCB_Filesystem::build_file_list($lh, $state['components'], $state['exclude']);
				fclose($lh);
			}
			$state['scan_db_bytes'] = in_array('database', $state['components'], true) ? WPCB_Database::estimate_size() : 0.0;
			$state['scan_listed']   = true;
			$state['scan_offset']   = 0;
			$state['scan_file_bytes'] = 0.0;
			self::log($state, 'Tarama başladı: ' . number_format_i18n($state['total_files']) . ' dosya' .
				($state['scan_db_bytes'] > 0 ? ', veritabanı ~' . size_format($state['scan_db_bytes']) : '') . '.');
			return;
		}

		// Step 2+: sum file sizes in chunks (5000 stat() calls per step).
		if ($state['total_files'] > 0) {
			$lh = fopen($state['filelist_path'], 'rb');
			if ($lh) {
				if ($state['scan_offset'] > 0) {
					fseek($lh, (int) $state['scan_offset']);
				}
				$n = 0;
				while ($n < 5000 && ($line = fgets($lh)) !== false) {
					$line = rtrim($line, "\r\n");
					if ('' === $line) {
						continue;
					}
					$tab = strpos($line, "\t");
					$abs = (false === $tab) ? $line : substr($line, 0, $tab);
					$sz  = @filesize($abs);
					if (false !== $sz && $sz > 0) {
						$state['scan_file_bytes'] += (float) $sz;
					}
					$n++;
				}
				$state['scan_offset'] = ftell($lh);
				$eof = feof($lh);
				fclose($lh);
				self::log($state, 'Taranıyor: ' . size_format((float) $state['scan_file_bytes'] + (float) $state['scan_db_bytes']) . ' ...');
				if (!$eof) {
					return; // more files to measure
				}
			}
		}

		// Scan complete: record the total and let an add-on gate it by size.
		$state['scan_bytes'] = (float) $state['scan_file_bytes'] + (float) $state['scan_db_bytes'];
		$gb = $state['scan_bytes'] / 1073741824.0;
		self::log($state, 'Tarama tamamlandı. Toplam boyut: ' . size_format($state['scan_bytes']) . ' (' . number_format($gb, 2) . ' GB).');

		// Peak usage contains the archive plus the temporary SQL dump. Refuse to
		// fill the filesystem when the host exposes a reliable free-space value.
		// A reserve absorbs ZIP headers, logs and a database estimate that changed
		// slightly while the live site was being scanned.
		$free = @disk_free_space(WPCB_Filesystem::get_backup_dir());
		$required = (float) $state['scan_file_bytes'] + (2.0 * (float) $state['scan_db_bytes']);
		$required = $required * 1.05 + 100 * 1024 * 1024;
		if (false !== $free && (float) $free < $required) {
			throw new Exception(
				'Yedek için yeterli boş disk alanı yok. Gerekli yaklaşık ' . size_format($required) .
				', kullanılabilir ' . size_format((float) $free) . '.'
			);
		}

		/**
		 * Filter: allow or block a backup by its measured size. Return true to
		 * allow, or a string error message to abort if storage is insufficient.
		 * Receives the total bytes and the job state.
		 *
		 * @param bool|string $allowed
		 * @param float       $bytes
		 * @param array       $state
		 */
		$allowed = apply_filters('wpcb_backup_size_allowed', true, $state['scan_bytes'], $state);
		if (true !== $allowed) {
			throw new Exception(is_string($allowed) && '' !== $allowed
				? $allowed
				: 'Bu yedek, izin verilen boyut sınırını aşıyor (' . number_format($gb, 2) . ' GB).');
		}

		/**
		 * Fires after a successful pre-backup scan (size approved). Extensions
		 * can record the size estimate here.
		 *
		 * @param float $bytes
		 * @param array $state
		 */
		do_action('wpcb_backup_scanned', $state['scan_bytes'], $state);

		$state['phase'] = 'init';
	}

	private static function do_init(array &$state) {
		global $wpdb;

		// Build manifest.
		$state['manifest'] = array(
			'plugin'         => 'wp-clone-backup',
			'plugin_version' => WPCB_VERSION,
			'format'         => 2,
			'created_at'     => gmdate('c'),
			'components'     => $state['components'],
			'has_database'   => in_array('database', $state['components'], true),
			'site'           => array(
				'home_url'     => home_url(),
				'site_url'     => site_url(),
				'abspath'      => ABSPATH,
				'wp_version'   => get_bloginfo('version'),
				'php_version'  => PHP_VERSION,
				'table_prefix' => $wpdb->prefix,
				'charset'      => $wpdb->charset,
				'is_multisite' => is_multisite(),
			),
		);

		/**
		 * Filter the manifest array just before it is written into the archive.
		 * Extensions can attach extra metadata (storage target, encryption
		 * marker, schedule id, etc.). Keep the existing keys intact.
		 *
		 * @param array $manifest
		 * @param array $state
		 */
		$state['manifest'] = (array) apply_filters('wpcb_manifest', $state['manifest'], $state);

		// Write the manifest as the VERY FIRST entry of the archive (format 2).
		// On a multi-GB clone the target must read the manifest from offset 0;
		// if it sat at the end (format 1), reading it required seeking past the
		// 2 GB mark, which 32-bit PHP / older libzip cannot do — that was the
		// "manifest yok" failure after a full multi-GB download. Creating the
		// archive here with 'wb' also resets it cleanly if init is retried.
		$manifest_json = wp_json_encode($state['manifest'], JSON_PRETTY_PRINT);
		$zfh = fopen($state['zip_path'], 'wb');
		$cfh = fopen($state['cdir_path'], 'wb');
		if (!$zfh || !$cfh) {
			if ($zfh) { fclose($zfh); }
			if ($cfh) { fclose($cfh); }
			throw new Exception('Arşiv oluşturulamadı (yazma izni / disk dolu olabilir).');
		}
		$state['zip_offset']  = WPCB_Zip_Writer::append_string($zfh, $cfh, 0, 'wpcb-manifest.json', $manifest_json);
		$state['entry_count'] = 1;
		$state['cdir_offset'] = ftell($cfh);
		fclose($cfh);
		fclose($zfh);

		// Database: open the .sql file, write header, enumerate tables + counts.
		if (in_array('database', $state['components'], true)) {
			$fh = fopen($state['sql_path'], 'wb');
			if (!$fh) {
				throw new Exception('SQL dosyası oluşturulamadı.');
			}
			WPCB_Database::write_header($fh);
			$state['sql_offset'] = ftell($fh);
			fclose($fh);

			/**
			 * Filter the list of table names included in the backup. Extensions
			 * can append extra tables (e.g. multisite subsite tables) or remove
			 * some. Names must be real, existing tables.
			 *
			 * @param string[] $tables
			 * @param array    $state
			 */
			$tables = (array) apply_filters('wpcb_backup_tables', WPCB_Database::get_tables(), $state);
			foreach ($tables as $t) {
				$rows = WPCB_Database::count_rows($t);
				$state['tables'][] = array(
					'name' => $t,
					'rows' => $rows,
					'pk'   => WPCB_Database::get_keyset_column($t),
				);
				$state['total_rows'] += $rows;
			}
			self::log($state, count($tables) . ' tablo bulundu, toplam ' . number_format_i18n($state['total_rows']) . ' satır.');
		}

		// Files: the scan phase already built the list (and counted them). Only
		// rebuild here as a fallback for a job resumed from a pre-scan version.
		$file_components = array_intersect($state['components'], array('plugins', 'themes', 'uploads', 'others'));
		if (!empty($file_components) && empty($state['scan_listed'])) {
			$lh = fopen($state['filelist_path'], 'wb');
			if (!$lh) {
				throw new Exception('Dosya listesi oluşturulamadı.');
			}
			$state['total_files'] = WPCB_Filesystem::build_file_list($lh, $state['components'], $state['exclude']);
			fclose($lh);
			self::log($state, number_format_i18n($state['total_files']) . ' dosya yedeklenecek.');
		}

		// Decide next phase.
		if ($state['manifest']['has_database'] && !empty($state['tables'])) {
			$state['phase'] = 'database';
		} elseif ($state['total_files'] > 0) {
			$state['phase'] = 'files';
		} else {
			$state['phase'] = 'finalize';
		}
	}

	private static function do_database(array &$state) {
		// Resume-safe: write at the last saved offset, truncating any partial
		// bytes left by a step that died before saving (avoids duplicated rows).
		$sql_at = isset($state['sql_offset']) ? $state['sql_offset'] : (file_exists($state['sql_path']) ? filesize($state['sql_path']) : 0);

		if ($state['table_index'] >= count($state['tables'])) {
			// All tables done: write footer and move on.
			$fh = WPCB_Filesystem::open_write_at($state['sql_path'], $sql_at);
			if ($fh) {
				WPCB_Database::write_footer($fh);
				$state['sql_offset'] = ftell($fh);
				fclose($fh);
			}
			$state['phase'] = ($state['total_files'] > 0) ? 'files' : 'finalize';
			return;
		}

		$table = $state['tables'][$state['table_index']];
		$fh    = WPCB_Filesystem::open_write_at($state['sql_path'], $sql_at);
		if (!$fh) {
			throw new Exception('SQL dosyasına yazılamadı.');
		}

		// First step for this table: emit its schema.
		if (empty($state['cur_started'])) {
			WPCB_Database::write_create_table($fh, $table['name']);
			$state['cur_started']  = true;
			$state['cur_last']     = null;
			$state['table_offset'] = 0;
		}

		if (!empty($table['pk'])) {
			// Fast keyset pagination (never slows down on huge tables).
			$res     = WPCB_Database::write_rows_keyset($fh, $table['name'], $table['pk'], $state['cur_last'], WPCB_DB_ROWS_PER_STEP);
			$written = $res['written'];
			if ($written > 0) {
				$state['cur_last'] = $res['last'];
			}
		} else {
			// Fallback: OFFSET pagination for tables without a numeric PK.
			$written = WPCB_Database::write_rows($fh, $table['name'], $state['table_offset'], WPCB_DB_ROWS_PER_STEP);
			$state['table_offset'] += $written;
		}
		$state['sql_offset'] = ftell($fh);
		fclose($fh);

		$state['done_rows'] += $written;

		if ($written < WPCB_DB_ROWS_PER_STEP) {
			// Finished this table; advance and reset per-table cursors.
			self::log($state, 'Tablo tamamlandı: ' . $table['name'] . ' (' . number_format_i18n($table['rows']) . ' satır)');
			$state['table_index'] += 1;
			$state['cur_started']  = false;
			$state['cur_last']     = null;
			$state['table_offset'] = 0;
		}
	}

	private static function do_files(array &$state) {
		if ($state['file_index'] >= $state['total_files']) {
			$state['phase'] = 'finalize';
			return;
		}

		$lh = fopen($state['filelist_path'], 'rb');
		if (!$lh) {
			throw new Exception('Dosya listesi okunamadı.');
		}
		if ($state['filelist_offset'] > 0) {
			fseek($lh, $state['filelist_offset']);
		}

		$pairs = array();
		$count = 0;
		$bytes = 0;
		while ($count < WPCB_FILES_PER_STEP && $bytes < WPCB_FILES_BYTES_PER_STEP && ($line = fgets($lh)) !== false) {
			$line = rtrim($line, "\r\n");
			if ('' === $line) {
				continue;
			}
			$parts = explode("\t", $line, 2);
			if (2 === count($parts)) {
				$pairs[] = array($parts[0], $parts[1]);
				$bytes  += (int) @filesize($parts[0]);
			}
			$count++;
		}
		$state['filelist_offset'] = ftell($lh);
		fclose($lh);

		if (!empty($pairs)) {
			// Resume-safe: clamp both files back to the last SAVED offsets before
			// appending. If the previous attempt of this step died mid-write, its
			// orphaned partial bytes are discarded instead of silently shifting
			// every later central-directory offset (which produced unreadable
			// archives that still downloaded "successfully").
			$cdir_at = isset($state['cdir_offset']) ? $state['cdir_offset'] : (file_exists($state['cdir_path']) ? filesize($state['cdir_path']) : 0);
			$zfh = WPCB_Filesystem::open_write_at($state['zip_path'], $state['zip_offset']);
			$cfh = WPCB_Filesystem::open_write_at($state['cdir_path'], $cdir_at);
			if (!$zfh || !$cfh) {
				if ($zfh) { fclose($zfh); }
				if ($cfh) { fclose($cfh); }
				throw new Exception('Arşiv dosyası yazılamadı (disk dolu olabilir).');
			}
			foreach ($pairs as $pair) {
				$new_offset = WPCB_Zip_Writer::append_file($zfh, $cfh, $state['zip_offset'], $pair[0], $pair[1]);
				if ($new_offset !== $state['zip_offset']) {
					$state['zip_offset'] = $new_offset;
					$state['entry_count']++;
				}
			}
			$state['cdir_offset'] = ftell($cfh);
			fclose($cfh);
			fclose($zfh);
		}

		$prev = $state['file_index'];
		$state['file_index'] += $count;

		// Periodic progress note in the persistent log so we can see how far a
		// backup got even if a later step is interrupted.
		if (intdiv($prev, 5000) !== intdiv($state['file_index'], 5000)) {
			self::log($state, number_format_i18n($state['file_index']) . '/' . number_format_i18n($state['total_files']) . ' dosya arşivlendi');
		}
	}

	private static function do_finalize(array &$state) {
		// Resume-safe: discard partial bytes from an interrupted earlier attempt
		// of this step before appending (same reasoning as in do_files).
		$cdir_at = isset($state['cdir_offset']) ? $state['cdir_offset'] : (file_exists($state['cdir_path']) ? filesize($state['cdir_path']) : 0);
		$zfh = WPCB_Filesystem::open_write_at($state['zip_path'], $state['zip_offset']);
		$cfh = WPCB_Filesystem::open_write_at($state['cdir_path'], $cdir_at);
		if (!$zfh || !$cfh) {
			if ($zfh) { fclose($zfh); }
			if ($cfh) { fclose($cfh); }
			throw new Exception('Arşiv sonlandırılamadı.');
		}

		// Add the SQL dump as a stored entry.
		if ($state['manifest']['has_database'] && file_exists($state['sql_path'])) {
			$new = WPCB_Zip_Writer::append_file($zfh, $cfh, $state['zip_offset'], $state['sql_path'], 'database.sql');
			if ($new !== $state['zip_offset']) {
				$state['zip_offset'] = $new;
				$state['entry_count']++;
			}
		}

		// The manifest is no longer added here: as of format 2 it is written as
		// the first archive entry in do_init() so huge clones can read it from
		// offset 0 (see the note there). Only the SQL dump remains to be added.
		fclose($cfh);

		// Write the central directory + end-of-central-directory.
		WPCB_Zip_Writer::finish($zfh, $state['cdir_path'], $state['zip_offset'], $state['entry_count']);
		fclose($zfh);

		// The archive is now complete on disk. Verification (which re-opens the
		// whole archive) and cleanup are deferred to their own step so a big DB
		// copy and a full-archive read never share one request — on shared hosts
		// that combination could exceed the web-server gateway timeout and fail a
		// backup that is otherwise finished. A retry of 'verify' re-opens the same
		// finished archive without re-copying the SQL.
		$state['phase'] = 'verify';
		self::log($state, 'Arşiv yazıldı, doğrulanıyor...');
	}

	private static function do_verify(array &$state) {
		// Self-verify before announcing success: a package that cannot be read
		// back must never be offered for download/migration. This catches any
		// archive corruption at the source, with a clear log, instead of after
		// a multi-GB transfer on the target.
		self::verify_archive($state);

		// Clean up the working directory.
		self::rrmdir($state['workdir']);

		// Enforce retention.
		self::enforce_retention();

		$size       = file_exists($state['zip_path']) ? filesize($state['zip_path']) : 0;
		$scan_bytes = isset($state['scan_bytes']) ? (float) $state['scan_bytes'] : 0.0;
		$state['result'] = array(
			'file'         => $state['zip_name'],
			'size'         => $size,
			'size_human'   => size_format($size),
			'download_url' => WPCB_Filesystem::get_signed_download_url($state['zip_name'], WPCB_CLONE_LINK_TTL),
			// Pre-backup scanned source size (before compression/packaging).
			'scan_bytes'   => $scan_bytes,
			'scan_human'   => $scan_bytes > 0 ? size_format($scan_bytes) : '',
		);
		$state['phase'] = 'done';
		self::log($state, 'Yedekleme tamamlandı: ' . $state['zip_name'] . ' (' . size_format($size) . ')');

		/**
		 * Fires when a backup archive has been finalised on disk. This is the
		 * primary extension point for storage add-ons (upload to S3, Google
		 * Drive, Dropbox, SFTP, ...) and for completion notifications.
		 *
		 * @param array  $result   { file, size, size_human, download_url }
		 * @param string $zip_path Absolute path to the finished archive.
		 * @param array  $state
		 */
		do_action('wpcb_backup_completed', $state['result'], $state['zip_path'], $state);
	}

	/**
	 * Read the finished archive back and confirm it is structurally sound:
	 * the central directory opens, the entry count matches what we wrote and
	 * the manifest is readable. Throws (failing the job loudly) on mismatch.
	 */
	private static function verify_archive(array &$state) {
		// Streaming check works everywhere and validates the start of the file.
		if (false === WPCB_Filesystem::read_manifest_fast($state['zip_path'])) {
			throw new Exception('Yedek doğrulaması başarısız: manifest arşivin başında okunamadı. Yedeği yeniden alın.');
		}
		if (!class_exists('ZipArchive')) {
			$entries = WPCB_Filesystem::zip_list_entries_streaming($state['zip_path']);
			if (false === $entries || count($entries) !== (int) $state['entry_count']) {
				throw new Exception('Yedek doğrulaması başarısız: akış dizinindeki dosya sayısı uyuşmuyor. Yedeği yeniden alın.');
			}
			self::log($state, 'Arşiv doğrulandı: ZipArchive olmadan ' . number_format_i18n(count($entries)) . ' giriş akış okuyucuyla kontrol edildi.');
			return;
		}
		$za   = new ZipArchive();
		$code = $za->open($state['zip_path']);
		if (true !== $code) {
			WPCB_Logger::write('BACKUP doğrulama: ZipArchive::open hata#' . $code . ' — ' . WPCB_Filesystem::zip_diagnostics($state['zip_path']));
			throw new Exception('Yedek doğrulaması başarısız: arşiv merkez dizini okunamadı (kod ' . $code . '). Yedeği yeniden alın; sorun sürerse Ayarlar > Hata Günlüğü\'ne bakın.');
		}
		$found = (int) $za->numFiles;
		$za->close();
		if ($found !== (int) $state['entry_count']) {
			WPCB_Logger::write('BACKUP doğrulama: giriş sayısı uyuşmuyor (beklenen ' . $state['entry_count'] . ', bulunan ' . $found . ').');
			throw new Exception('Yedek doğrulaması başarısız: arşivdeki dosya sayısı beklenenle uyuşmuyor (' . $found . ' / ' . $state['entry_count'] . '). Yedeği yeniden alın.');
		}
		self::log($state, 'Arşiv doğrulandı: ' . number_format_i18n($found) . ' giriş, merkez dizin sağlam.');
	}

	// -----------------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------------

	/**
	 * Delete the oldest archives beyond the configured limit.
	 */
	public static function enforce_retention() {
		$max = (int) WPCB_Plugin::get_setting('max_backups', 10);
		if ($max <= 0) {
			return;
		}
		$backups = WPCB_Filesystem::list_backups(); // newest first
		if (count($backups) <= $max) {
			return;
		}
		$old = array_slice($backups, $max);
		foreach ($old as $b) {
			WPCB_Filesystem::delete_backup($b['file']);
		}
	}

	/**
	 * Compute a coarse progress percentage for the UI.
	 *
	 * @return int
	 */
	private static function percent(array $state) {
		switch ($state['phase']) {
			case 'scan':
				return 1;
			case 'init':
				return 4;
			case 'database':
				$db = $state['total_rows'] > 0 ? min(1, $state['done_rows'] / $state['total_rows']) : 1;
				return (int) (5 + $db * 45);
			case 'files':
				$fl = $state['total_files'] > 0 ? ($state['file_index'] / $state['total_files']) : 1;
				return (int) (50 + min(1, $fl) * 45);
			case 'finalize':
				return 97;
			case 'verify':
				return 99;
			case 'done':
				return 100;
			case 'error':
				return 100;
		}
		return 0;
	}

	private static function message(array $state) {
		switch ($state['phase']) {
			case 'scan':
				$b = (float) $state['scan_file_bytes'] + (float) $state['scan_db_bytes'];
				return 'Boyut taranıyor: ' . size_format($b) . ' ...';
			case 'init':
				return 'Hazırlanıyor...';
			case 'database':
				$name = isset($state['tables'][$state['table_index']]['name']) ? $state['tables'][$state['table_index']]['name'] : '';
				return 'Veritabanı yedekleniyor: ' . $name . ' (' . number_format_i18n($state['done_rows']) . '/' . number_format_i18n($state['total_rows']) . ' satır)';
			case 'files':
				return 'Dosyalar arşivleniyor: ' . number_format_i18n($state['file_index']) . '/' . number_format_i18n($state['total_files']);
			case 'finalize':
				return 'Sonlandırılıyor...';
			case 'verify':
				return 'Arşiv doğrulanıyor...';
			case 'done':
				return 'Tamamlandı.';
			case 'error':
				return 'Hata: ' . $state['error'];
		}
		return '';
	}

	private static function log(array &$state, $msg) {
		$state['log'][] = '[' . gmdate('H:i:s') . '] ' . WPCB_Logger::redact($msg);
		if (count($state['log']) > 100) {
			$state['log'] = array_slice($state['log'], -100);
		}
	}

	private static function public_state(array $state) {
		$scan_bytes = isset($state['scan_bytes']) ? (float) $state['scan_bytes'] : 0.0;
		return array(
			'id'         => $state['id'],
			'phase'      => $state['phase'],
			'percent'    => self::percent($state),
			'message'    => self::message($state),
			'done'       => in_array($state['phase'], array('done', 'error'), true),
			'error'      => $state['error'],
			'result'     => $state['result'],
			'log'        => $state['log'],
			'origin'     => isset($state['origin']) ? $state['origin'] : 'manual',
			// Pre-backup scan size (bytes + human/GB) for the UI.
			'scan_bytes' => $scan_bytes,
			'scan_human' => $scan_bytes > 0 ? size_format($scan_bytes) : '',
			'scan_gb'    => $scan_bytes > 0 ? round($scan_bytes / 1073741824.0, 2) : 0,
		);
	}

	private static function error_state($msg) {
		return array(
			'id'      => '',
			'phase'   => 'error',
			'percent' => 100,
			'message' => 'Hata: ' . $msg,
			'done'    => true,
			'error'   => $msg,
			'result'  => array(),
			'log'     => array($msg),
		);
	}

	// State persistence (options table, no autoload).
	private static function option_key($id) {
		return 'wpcb_job_' . $id;
	}

	private static function save(array $state) {
		// Generate an admin link only for the live response. Persist no link.
		unset($state['result']['download_url']);
		update_option(self::option_key($state['id']), $state, false);
	}

	private static function load($id) {
		$id    = preg_replace('/[^a-zA-Z0-9_]/', '', $id);
		$state = get_option(self::option_key($id));
		return is_array($state) ? $state : false;
	}

	public static function forget($id) {
		$id = preg_replace('/[^a-zA-Z0-9_]/', '', $id);
		delete_option(self::option_key($id));
	}

	/** Cancel a resumable backup and remove only its owned partial files. */
	public static function cancel($id) {
		$id = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $id);
		if ('' === $id) {
			return array('error' => 'Geçersiz yedekleme kimliği.');
		}
		$state = self::load($id);
		if (!$state) {
			return array('error' => 'İptal edilecek yedekleme bulunamadı.');
		}
		if (in_array($state['phase'], array('done', 'error'), true)) {
			return array('error' => 'Bu yedekleme zaten sonlanmış.');
		}

		set_transient('wpcb_cancelled_' . sanitize_key($id), 1, 10 * MINUTE_IN_SECONDS);
		$workdir = isset($state['workdir']) ? (string) $state['workdir'] : '';
		$zip_path = isset($state['zip_path']) ? (string) $state['zip_path'] : '';
		$backup_dir = trailingslashit(WPCB_Filesystem::get_backup_dir());
		if ($workdir && 0 === strpos(wp_normalize_path($workdir), wp_normalize_path($backup_dir))) {
			self::rrmdir($workdir);
		}
		if ($zip_path && 0 === strpos(wp_normalize_path($zip_path), wp_normalize_path($backup_dir))) {
			@unlink($zip_path);
		}
		self::forget($id);
		WPCB_Plugin::unlock_job($id);
		return array('cancelled' => true, 'id' => $id, 'message' => 'Yedekleme iptal edildi ve geçici dosyalar temizlendi.');
	}

	/**
	 * Read-only snapshot of a job's public state, without advancing it. Used by
	 * the "resume" UI to show where an interrupted job stands.
	 *
	 * @param string $id
	 * @return array|false
	 */
	public static function peek($id) {
		$state = self::load($id);
		return $state ? self::public_state($state) : false;
	}

	/**
	 * Recursively remove a directory.
	 */
	public static function rrmdir($dir) {
		if (!is_dir($dir)) {
			return;
		}
		$items = array_diff(scandir($dir), array('.', '..'));
		foreach ($items as $item) {
			$path = $dir . '/' . $item;
			if (is_dir($path)) {
				self::rrmdir($path);
			} else {
				@unlink($path);
			}
		}
		@rmdir($dir);
	}
}
