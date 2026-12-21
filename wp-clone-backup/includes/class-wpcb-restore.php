<?php
/**
 * Restore / migrate engine.
 *
 * Phases: init -> extract_files (chunked) -> database (single request) -> done.
 *
 * IMPORTANT: the database import runs in ONE request (with the time limit
 * lifted). Doing it across several requests would let WordPress re-bootstrap
 * against a half-imported database, which can drop the active-plugins list and
 * the logged-in session mid-restore. File extraction is safe to chunk because
 * it never touches the database, the session or the plugin list.
 *
 * @package WP_Clone_Backup
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}

class WPCB_Restore {

	/**
	 * Safe-mode guard dropped into mu-plugins for the duration of a file
	 * restore. While its flag file exists, WordPress loads NO other plugin and
	 * NO theme — so overwriting the live site's plugin/theme files mid-restore
	 * can never fatal the very WordPress that is running the restore steps.
	 * (Without this, extracting a different version of an active plugin bricks
	 * the target site AND deadlocks the restore, because admin-ajax itself dies
	 * on bootstrap.)
	 */
	const GUARD_FILE = 'wpcb-restore-guard.php';
	const GUARD_FLAG = '.wpcb-restore-active';

	/**
	 * wp-content drop-ins that load before mu-plugins and are host-specific
	 * (cache backends, DB shims). Restoring them from another server can fatal
	 * in a way no guard can intercept, so they are never extracted; the related
	 * plugin regenerates them for this host after the clone.
	 */
	private static $dropins = array(
		'advanced-cache.php', 'object-cache.php', 'db.php', 'db-error.php',
		'fatal-error-handler.php', 'maintenance.php', 'php-error.php',
		'sunrise.php', 'blog-deleted.php', 'blog-inactive.php', 'blog-suspended.php',
	);

	/**
	 * Begin a restore job.
	 *
	 * @param array $args { zip_path, restore_database, restore_files, delete_after }
	 * @return array
	 */
	public static function start(array $args) {
		$busy = WPCB_Plugin::is_busy();
		if ($busy) {
			return self::error_state('Şu anda devam eden başka bir işlem var. Lütfen tamamlanmasını bekleyin ya da birkaç dakika sonra tekrar deneyin.');
		}

		$zip_path = isset($args['zip_path']) ? $args['zip_path'] : '';
		if (!$zip_path || !file_exists($zip_path)) {
			return self::error_state('Geri yüklenecek yedek dosyası bulunamadı.');
		}

		// Read & validate the manifest.
		$manifest_raw = WPCB_Filesystem::read_manifest($zip_path);
		$manifest     = $manifest_raw ? json_decode($manifest_raw, true) : null;
		if (!is_array($manifest) || empty($manifest['site'])) {
			return self::error_state('Bu dosya geçerli bir WP Clone & Backup yedeği değil (manifest bulunamadı).');
		}

		global $wpdb;
		$id      = 'res_' . wp_generate_password(12, false, false);
		$workdir = WPCB_Filesystem::get_backup_dir() . '.restore-' . $id . '/';
		wp_mkdir_p($workdir);

		$site   = self::sanitize_manifest_site($manifest);
		$source = array(
			'home_url' => $site['home_url'],
			'site_url' => $site['site_url'],
			'abspath'  => $site['abspath'],
		);
		$dest = array(
			'home_url' => home_url(),
			'site_url' => site_url(),
			'abspath'  => ABSPATH,
		);
		$repl = WPCB_Search_Replace::build_url_replacements($source, $dest);

		$state = array(
			'id'                => $id,
			'type'              => 'restore',
			'phase'             => 'init',
			'zip_path'          => $zip_path,
			'workdir'           => $workdir,
			'restore_database'  => !empty($args['restore_database']),
			'restore_files'     => !empty($args['restore_files']),
			'keep_admin'        => !empty($args['keep_admin']),
			'delete_after'      => !empty($args['delete_after']),
			'manifest'          => $manifest,
			'source_prefix'     => '' !== $site['table_prefix'] ? $site['table_prefix'] : $wpdb->prefix,
			'target_prefix'     => $wpdb->prefix,
			'target_home'       => $dest['home_url'],
			'target_site_url'   => $dest['site_url'],
			'from'              => $repl['from'],
			'to'                => $repl['to'],
			'extract_list_path' => $workdir . 'extract-list.txt',
			'deferred_list_path'=> $workdir . 'deferred-list.txt',
			'extract_offset'    => 0,
			'total_extract'     => 0,
			'extracted'         => 0,
			'sql_path'          => $workdir . 'database.sql',
			'import_errors'     => array(),
			'import_error_count'=> 0,
			'started'           => time(),
			'log'               => array(),
			'error'             => '',
			'result'            => array(),
		);

		self::log($state, 'Geri yükleme başlatıldı. Kaynak: ' . $source['home_url']);
		if (!empty($repl['from'])) {
			self::log($state, 'URL değişimi tespit edildi: ' . implode(', ', $repl['from']) . ' -> ' . implode(', ', $repl['to']));
		}
		WPCB_Plugin::lock_job($id, 'restore');
		self::save($state);

		/** Fires once a restore job has been created. @param string $id @param array $state */
		do_action('wpcb_restore_started', $id, array_diff_key($state, array('download_url' => true)));

		return self::public_state($state);
	}

	/**
	 * Begin a clone "pull": download the package from a URL in chunks (so it
	 * never hits a gateway timeout), then restore it. Returns immediately.
	 *
	 * @param string $url
	 * @param array  $args { restore_database, restore_files }
	 * @return array
	 */
	public static function start_download($url, array $args) {
		// SSRF guard: refuse to fetch from loopback / link-local (cloud metadata)
		// addresses before we create any working state.
		$safe = self::is_safe_pull_url($url);
		if (true !== $safe) {
			return self::error_state($safe);
		}
		$busy = WPCB_Plugin::is_busy();
		if ($busy) {
			return self::error_state('Şu anda devam eden başka bir işlem var. Lütfen tamamlanmasını bekleyin ya da birkaç dakika sonra tekrar deneyin.');
		}
		if (!WPCB_Filesystem::ensure_backup_dir()) {
			return self::error_state('Geçici klasör yazılabilir değil.');
		}

		global $wpdb;
		$id      = 'res_' . wp_generate_password(12, false, false);
		$workdir = WPCB_Filesystem::get_backup_dir() . '.restore-' . $id . '/';
		wp_mkdir_p($workdir);
		$dest = WPCB_Filesystem::get_backup_dir() . '.incoming-' . $id . '.zip';

		$state = array(
			'id'                => $id,
			'type'              => 'restore',
			'phase'             => 'download',
			'zip_path'          => $dest,
			'workdir'           => $workdir,
			'restore_database'  => !empty($args['restore_database']),
			'restore_files'     => !empty($args['restore_files']),
			'keep_admin'        => !empty($args['keep_admin']),
			'delete_after'      => true,
			'download_url'      => $url,
			'download_offset'   => 0,
			'download_total'    => 0,
			'manifest'          => array(),
			'source_prefix'     => $wpdb->prefix,
			'target_prefix'     => $wpdb->prefix,
			'target_home'       => home_url(),
			'target_site_url'   => site_url(),
			'from'              => array(),
			'to'                => array(),
			'extract_list_path' => $workdir . 'extract-list.txt',
			'deferred_list_path'=> $workdir . 'deferred-list.txt',
			'extract_offset'    => 0,
			'total_extract'     => 0,
			'extracted'         => 0,
			'sql_path'          => $workdir . 'database.sql',
			'import_errors'     => array(),
			'import_error_count'=> 0,
			'started'           => time(),
			'log'               => array(),
			'error'             => '',
			'result'            => array(),
		);

		self::log($state, 'Paket indirilmeye başlanıyor...');
		WPCB_Plugin::lock_job($id, 'restore');
		self::save($state);

		/** Fires once a clone-pull restore job has been created. @param string $id @param array $state */
		do_action('wpcb_restore_started', $id, array_diff_key($state, array('download_url' => true)));

		return self::public_state($state);
	}

	public static function step($id) {
		$state = self::load($id);
		if (!$state) {
			return self::error_state('Geri yükleme işi bulunamadı.');
		}

		try {
			switch ($state['phase']) {
				case 'download':
					self::do_download($state);
					break;
				case 'init':
					self::do_init($state);
					break;
				case 'extract_files':
					self::do_extract_files($state);
					break;
				case 'database':
					self::do_database($state);
					break;
			}
		} catch (\Throwable $e) {
			$ctx = $state['phase'];
			$state['phase'] = 'error';
			$state['error'] = WPCB_Logger::redact($e->getMessage());
			if ('database' === $ctx) {
				// The source options table may already have landed before the failing
				// query. Pin the target address immediately and remove source-side job
				// pointers so wp-admin neither redirects away nor offers a phantom job.
				self::force_site_address(
					$state,
					isset($state['target_home']) ? $state['target_home'] : home_url(),
					isset($state['target_site_url']) ? $state['target_site_url'] : site_url()
				);
				self::purge_foreign_job_state($state['id']);
			}
			// Uploaded/pulled packages normally disappear after a successful
			// restore. On failure keep a valid package under a visible backup name
			// so the administrator can retry from the local backup list.
			if (!empty($state['delete_after']) && !empty($state['manifest']) && is_file($state['zip_path'])) {
				$kept = WPCB_Filesystem::preserve_recovery_package($state['zip_path']);
				if ($kept) {
					$state['zip_path'] = $kept;
					$state['delete_after'] = false;
					$state['result']['recovery_file'] = basename($kept);
					$state['error'] .= ' Paket kurtarma için yerel yedeklerde saklandı: ' . basename($kept) . '.';
				}
			}
			if (self::is_safe_mode_active()) {
				$state['result']['safe_mode'] = true;
				$state['error'] .= ' Site güvenli modda tutuluyor; sağlam paketi yeniden geri yükleyin veya Ayarlar bölümünden güvenli modu bilinçli olarak kapatın.';
			}
			self::log($state, 'HATA: ' . $e->getMessage());
			WPCB_Logger::write('RESTORE hata [' . $ctx . ']: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
		}

		// Keep the lock fresh while running; release it on a terminal phase.
		if (in_array($state['phase'], array('done', 'error'), true)) {
			unset($state['download_url']);
			WPCB_Plugin::unlock_job($state['id']);
			if ('error' === $state['phase']) {
				/** Fires when a restore job fails. @param string $error @param array $state */
				do_action('wpcb_restore_failed', $state['error'], $state);
			}
		} else {
			WPCB_Plugin::lock_job($state['id'], 'restore');
		}

		self::save($state);
		return self::public_state($state);
	}

	// -----------------------------------------------------------------------
	// Phases
	// -----------------------------------------------------------------------

	/**
	 * Download the package in chunks using HTTP Range. Each step fetches one
	 * chunk and appends it, so a multi-GB pull never exceeds the gateway
	 * timeout. When complete, validates the manifest and moves to 'init'.
	 */
	private static function do_download(array &$state) {
		@set_time_limit(0);
		if (function_exists('wp_raise_memory_limit')) {
			wp_raise_memory_limit('admin');
		}

		// Check the source again on every resumed request, including existing jobs.
		$safe = self::is_safe_pull_url($state['download_url']);
		if (true !== $safe) {
			throw new Exception($safe);
		}
		$chunk = WPCB_DOWNLOAD_CHUNK;

		// Determine total size once, and create/truncate the destination.
		if ($state['download_total'] <= 0) {
			$total = 0;
			$head  = wp_safe_remote_head($state['download_url'], array('timeout' => 30, 'redirection' => 0));
			if (!is_wp_error($head) && 200 === (int) wp_remote_retrieve_response_code($head)) {
				// Parse as float: an 8 GB length overflows a 32-bit int.
				$total = (float) wp_remote_retrieve_header($head, 'content-length');
			}
			if ($total <= 0) {
				$probe = wp_safe_remote_get($state['download_url'], array(
					'timeout' => 30,
					'redirection' => 0,
					'limit_response_size' => 1,
					'headers' => array('Range' => 'bytes=0-0'),
				));
				if (!is_wp_error($probe) && 206 === (int) wp_remote_retrieve_response_code($probe)) {
					$cr = wp_remote_retrieve_header($probe, 'content-range');
					if ($cr && preg_match('#/(\d+)\s*$#', $cr, $mm)) {
						$total = (float) $mm[1];
					}
				}
			}
			if ($total <= 0) {
				throw new Exception('Paket boyutu belirlenemedi. Taşıma bağlantısının süresi dolmuş veya geçersiz olabilir.');
			}
			$free = @disk_free_space(WPCB_Filesystem::get_backup_dir());
			$required = $total + 100 * 1024 * 1024;
			if (false !== $free && (float) $free < $required) {
				throw new Exception('Paket indirilemedi: yaklaşık ' . size_format($required) . ' boş alan gerekli, kullanılabilir alan ' . size_format((float) $free) . '.');
			}
			$state['download_total'] = $total;
			$fh = fopen($state['zip_path'], 'wb');
			if ($fh) {
				fclose($fh);
			}
			self::log($state, 'İndiriliyor, toplam boyut: ' . size_format($total));
		}

		// Keep offsets as floats so >2 GB values stay correct on 32-bit PHP, and
		// format Range bounds with %.0f to avoid integer overflow / sci-notation.
		$start = (float) $state['download_offset'];
		$end   = min((float) $state['download_total'] - 1, $start + $chunk - 1);

		$resp = wp_safe_remote_get($state['download_url'], array(
			'timeout'             => WPCB_DOWNLOAD_TIMEOUT,
			'redirection'         => 0,
			'headers'             => array('Range' => 'bytes=' . sprintf('%.0f', $start) . '-' . sprintf('%.0f', $end)),
			'limit_response_size' => $chunk + (1024 * 1024),
		));
		if (is_wp_error($resp)) {
			$transient = true;
			self::log($state, 'Geçici indirme hatası. Yeniden denenecek.');
			$code = 0;
		} else {
			$code = (int) wp_remote_retrieve_response_code($resp);
			$transient = in_array($code, array(408, 429, 500, 502, 503, 504), true);
			if ($transient) {
				self::log($state, 'Kaynak geçici hata verdi: HTTP ' . $code);
			}
		}

		// On a transient source error make no progress this step; the retrying
		// step machine will fetch the same chunk again shortly.
		if ($transient) {
			$state['download_fails'] = (isset($state['download_fails']) ? (int) $state['download_fails'] : 0) + 1;
			if ($state['download_fails'] > 25) {
				throw new Exception('Kaynak sunucu sürekli hata veriyor (HTTP ' . $code . '). Lütfen biraz sonra tekrar deneyin.');
			}
			sleep(2);
			return;
		}
		$state['download_fails'] = 0;

		// We require partial-content support; a 200 for a non-zero offset means
		// the source ignored Range (older plugin version on the source).
		if (200 === $code && $start > 0) {
			throw new Exception('Kaynak sunucu kısmi indirmeyi (Range) desteklemiyor. Lütfen KAYNAK sitedeki eklentiyi de güncelleyin.');
		}
		if (403 === $code) {
			throw new Exception('Taşıma bağlantısı geçersiz veya süresi dolmuş (HTTP 403). KAYNAK sitede yeni bir taşıma linki oluşturup buraya tekrar yapıştırın.');
		}
		if (206 !== $code && 200 !== $code) {
			throw new Exception('İndirme hatası: HTTP ' . $code);
		}

		$body = wp_remote_retrieve_body($resp);
		$got  = strlen($body);
		if ($got <= 0) {
			throw new Exception('İndirme durdu (kaynaktan boş yanıt).');
		}

		if (200 === $code && (float) $got !== (float) $state['download_total']) {
			throw new Exception('Kaynak dosyanın tamamını iletmedi. ZIP dosyasını yükleyerek devam edin.');
		}
		if (206 === $code) {
			$range = (string) wp_remote_retrieve_header($resp, 'content-range');
			if (!preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/i', trim($range), $bounds)
				|| (float) $bounds[1] !== $start || (float) $bounds[2] !== $start + $got - 1
				|| (float) $bounds[2] > $end || (float) $bounds[3] !== (float) $state['download_total']) {
				throw new Exception('Kaynak geçersiz bir dosya aralığı iletti. Taşıma durduruldu.');
			}
		}

		// Write at EXACTLY the saved offset, truncating any orphaned bytes from a
		// step that died after writing but before saving its progress. A plain
		// append here would duplicate that data on retry and shift every later
		// byte — the central directory then becomes unreadable even though the
		// byte count looks complete ("Arşiv içeriği okunamadı").
		$fh = WPCB_Filesystem::open_write_at($state['zip_path'], $start);
		if (!$fh) {
			throw new Exception('Geçici dosyaya yazılamadı (disk dolu olabilir).');
		}
		$written = fwrite($fh, $body);
		fclose($fh);
		if ($written !== $got) {
			throw new Exception('İndirilen parça tam yazılamadı. Boş alanı ve kotayı kontrol edin.');
		}

		$state['download_offset'] = $start + $got;
		if (200 === $code) {
			// Whole file arrived in one response.
			$state['download_offset'] = $state['download_total'];
		}

		// Log each chunk so the user sees real-time MB progress. The log is
		// capped at 100 lines by self::log(), so only the last ~3 GB of a very
		// large download appears, which is fine.
		$done_mb  = (int) round((float) $state['download_offset'] / (1024 * 1024));
		$total_mb = (int) round((float) $state['download_total'] / (1024 * 1024));
		$pct      = $total_mb > 0 ? (int) ($done_mb * 100 / $total_mb) : 0;
		self::log($state, 'İndiriliyor: ' . number_format($done_mb) . ' MB / ' . number_format($total_mb) . ' MB (%' . $pct . ')');

		if ($state['download_offset'] >= $state['download_total']) {
			self::log($state, 'İndirme tamamlandı (' . size_format($state['download_offset']) . ').');
			unset($state['download_url']);
			self::prepare_from_zip($state);
		}
	}

	/**
	 * Read & validate the manifest from the downloaded zip and compute the
	 * URL/path replacements, then hand off to the normal restore phases.
	 */
	private static function prepare_from_zip(array &$state) {
		$raw      = WPCB_Filesystem::read_manifest($state['zip_path']);
		$manifest = $raw ? json_decode($raw, true) : null;
		if (!is_array($manifest) || empty($manifest['site'])) {
			throw new Exception('İndirilen dosya geçerli bir WP Clone & Backup paketi değil (manifest yok). Kaynak site v1.1.2+ değilse, manifest paketin sonunda olduğundan 32-bit/eski sunucularda okunamayabilir — kaynağı güncelleyip yeni paket oluşturun.');
		}

		global $wpdb;
		$site                   = self::sanitize_manifest_site($manifest);
		$state['manifest']      = $manifest;
		$state['source_prefix'] = '' !== $site['table_prefix'] ? $site['table_prefix'] : $wpdb->prefix;
		$state['target_prefix'] = $wpdb->prefix;

		$source = array(
			'home_url' => $site['home_url'],
			'site_url' => $site['site_url'],
			'abspath'  => $site['abspath'],
		);
		$dest = array('home_url' => home_url(), 'site_url' => site_url(), 'abspath' => ABSPATH);
		$repl = WPCB_Search_Replace::build_url_replacements($source, $dest);
		$state['from'] = $repl['from'];
		$state['to']   = $repl['to'];
		if (!empty($repl['from'])) {
			self::log($state, 'URL değişimi: ' . implode(', ', $repl['from']) . ' -> ' . implode(', ', $repl['to']));
		}

		$state['phase'] = 'init';
	}

	private static function do_init(array &$state) {
		// Build the list of file entries to extract (only when restoring files).
		if ($state['restore_files']) {
			// From the NEXT request on, WordPress must boot in safe mode: file
			// extraction overwrites live plugin/theme code, and loading a
			// half-replaced plugin would fatal every request — including the
			// admin-ajax steps driving this very restore.
			self::ensure_restore_guard($state);
			$entries = WPCB_Filesystem::zip_list_entries_with_size($state['zip_path']);
			if (false === $entries) {
				// ZipArchive could not read the central directory. Our own
				// packages are plain stored archives, so fall back to walking
				// the local file headers from the start of the file instead.
				$diag = WPCB_Filesystem::zip_diagnostics($state['zip_path']);
				WPCB_Logger::write('RESTORE: ZipArchive listeleyemedi, akış moduna geçiliyor. ' . $diag);
				$stream = WPCB_Filesystem::zip_list_entries_streaming($state['zip_path']);
				if (false === $stream) {
					throw new Exception('Arşiv içeriği okunamadı (' . $diag . '). Paket aktarımda veya oluşturulurken bozulmuş olabilir; kaynak sitede YENİ bir yedek + taşıma linki oluşturup tekrar deneyin.');
				}
				self::log($state, 'Arşiv dizini ZipArchive ile okunamadı; akış modunda devam ediliyor.');
				// [name, size, data_offset] -> keep the offset as a 4th column so
				// extraction can copy directly without ZipArchive.
				$entries = $stream;
				$state['stream_extract'] = true;
			}
			$lh = fopen($state['extract_list_path'], 'wb');
			if (!$lh) {
				throw new Exception('Çıkarma listesi oluşturulamadı.');
			}
			$count = 0;
			foreach ($entries as $entry) {
				$name  = $entry[0];
				$esize = $entry[1];
				$target = self::map_entry_to_target($name);
				if (false === $target) {
					continue;
				}
				$line = $name . "\t" . sprintf('%.0f', (float) $esize) . "\t" . $target;
				if (!empty($state['stream_extract'])) {
					$line .= "\t" . sprintf('%.0f', (float) $entry[2]);
				}
				fwrite($lh, $line . "\n");
				$count++;
			}
			fclose($lh);
			$state['total_extract'] = $count;
			self::log($state, number_format_i18n($count) . ' dosya geri yüklenecek.');
		}

		if ($state['restore_files'] && $state['total_extract'] > 0) {
			$state['phase'] = 'extract_files';
		} elseif ($state['restore_database'] && !empty($state['manifest']['has_database'])) {
			$state['phase'] = 'database';
		} else {
			self::finish($state);
		}
	}

	private static function do_extract_files(array &$state) {
		// Also armed here (not only in do_init) so a job resumed from an older
		// plugin version — whose init ran without the guard — still gets safe
		// mode before any further live code is overwritten.
		self::ensure_restore_guard($state);

		if ($state['extracted'] >= $state['total_extract']) {
			if ($state['restore_database'] && !empty($state['manifest']['has_database'])) {
				$state['phase'] = 'database';
			} else {
				self::finish($state);
			}
			return;
		}

		$lh = fopen($state['extract_list_path'], 'rb');
		if (!$lh) {
			throw new Exception('Çıkarma listesi okunamadı.');
		}
		if ($state['extract_offset'] > 0) {
			fseek($lh, $state['extract_offset']);
		}

		$pairs = array();
		$count = 0;
		$bytes = 0;
		while ($count < WPCB_FILES_PER_STEP && $bytes < WPCB_FILES_BYTES_PER_STEP && ($line = fgets($lh)) !== false) {
			$line = rtrim($line, "\r\n");
			if ('' === $line) {
				continue;
			}
			$parts = explode("\t", $line);
			if (count($parts) >= 3) {
				// Decide here (extraction time), not at list-build time, so jobs
				// resumed from an older version's list get the same protection.
				$disp = self::entry_disposition($parts[2]);
				if ('defer' === $disp) {
					// mu-plugins load unconditionally on every bootstrap; writing
					// them mid-restore could fatal the step machine. Stash the
					// line and extract it as the very last act of the restore.
					self::defer_entry($state, $line);
				} elseif ('normal' === $disp) {
					// [name, target, size, data_offset?] — the offset column
					// exists only in streaming mode (set in do_init).
					$pairs[] = array($parts[0], $parts[2], (float) $parts[1], isset($parts[3]) ? (float) $parts[3] : -1.0);
				}
				// 'skip' (host-specific drop-ins, our own guard) is never written.
				$bytes += (int) $parts[1];
			}
			$count++;
		}
		$state['extract_offset'] = ftell($lh);
		fclose($lh);

		if (!empty($pairs)) {
			$failed = 0;
			if (!empty($state['stream_extract'])) {
				// Direct stored-data copy from known offsets (no ZipArchive).
				$zh = fopen($state['zip_path'], 'rb');
				if (!$zh) {
					throw new Exception('Arşiv okunamadı (akış modu).');
				}
				foreach ($pairs as $p) {
					if ($p[3] >= 0) {
						if (!WPCB_Filesystem::copy_stored_from_handle($zh, $p[3], $p[2], $p[1])) {
							$failed++;
						}
					}
				}
				fclose($zh);
			} else {
				$batch = array();
				foreach ($pairs as $p) {
					$batch[] = array($p[0], $p[1]);
				}
				$res = WPCB_Filesystem::extract_entries_batch($state['zip_path'], $batch);
				if (!empty($res['errors'])) {
					$failed += count($res['errors']);
				}
			}
			// Track silent extraction failures so an incomplete restore (missing
			// plugins/theme files) is surfaced at the end instead of leaving a
			// broken site that "finished" successfully.
			if ($failed > 0) {
				$state['extract_failures'] = (isset($state['extract_failures']) ? (int) $state['extract_failures'] : 0) + $failed;
			}
		}
		$state['extracted'] += $count;
	}

	/**
	 * Import the whole database in a single request, then run the
	 * serialization-safe URL search & replace.
	 */
	private static function do_database(array &$state) {
		// Arm safe mode before touching the options table. On a database-only
		// restore do_init routes straight here without extracting files, so this
		// is the first (and only) place the guard gets installed: if the import is
		// cut short, the guard stops the half-imported active_plugins list from
		// loading broken/missing plugins on the next bootstrap.
		self::ensure_restore_guard($state);

		// Lift limits for the heavy lifting.
		@set_time_limit(0);
		if (function_exists('ignore_user_abort')) {
			ignore_user_abort(true);
		}
		if (function_exists('wp_raise_memory_limit')) {
			wp_raise_memory_limit('admin');
		}

		// Snapshot the admin who is running this restore BEFORE the import wipes
		// the users table, so their existing login/password can be re-applied
		// afterwards (opt-in). Read from the live DB at the last possible moment
		// rather than persisted in the job option, so the password hash is never
		// stored outside the users table.
		$preserve_admin = !empty($state['keep_admin']) ? self::capture_current_admin() : null;

		// Capture THIS site's address before the import overwrites the options
		// table with the source's, so we can pin it back at the end (otherwise
		// wp-admin would redirect to the source domain).
		$local_home    = isset($state['target_home']) ? $state['target_home'] : home_url();
		$local_siteurl = isset($state['target_site_url']) ? $state['target_site_url'] : site_url();

		// Extract the SQL file.
		if (!WPCB_Filesystem::extract_single($state['zip_path'], 'database.sql', $state['sql_path'])) {
			throw new Exception('Veritabanı dosyası (database.sql) arşivden çıkarılamadı.');
		}

		self::log($state, 'Veritabanı içe aktarılıyor...');

		// Import everything in one continuous pass.
		$offset = 0;
		$total_queries = 0;
		do {
			$chunk  = WPCB_Database::import_chunk($state['sql_path'], $offset, $state['target_prefix'], 8 * 1024 * 1024);
			$offset = $chunk['offset'];
			$total_queries += $chunk['queries'];
			if (!empty($chunk['errors'])) {
				$state['import_error_count'] = (isset($state['import_error_count']) ? (int) $state['import_error_count'] : 0) + count($chunk['errors']);
				foreach ($chunk['errors'] as $err) {
					if (count($state['import_errors']) < 50) {
						$state['import_errors'][] = $err;
					}
				}
			}
		} while (!$chunk['done']);

		self::log($state, $total_queries . ' sorgu çalıştırıldı.');
		if (!empty($state['import_error_count'])) {
			$sample = !empty($state['import_errors'][0]) ? ' İlk hata: ' . $state['import_errors'][0] : '';
			throw new Exception(
				'Veritabanı içe aktarımı ' . (int) $state['import_error_count'] . ' SQL hatasıyla durduruldu; eksik geri yükleme başarı sayılmadı.' . $sample
			);
		}

		// Fix prefix-embedded option/usermeta keys if the prefix changed.
		WPCB_Database::fix_prefix_in_data($state['source_prefix'], $state['target_prefix']);

		// Serialization-safe search & replace for the domain/path change.
		if (!empty($state['from'])) {
			self::log($state, 'URL\'ler güncelleniyor (serialize-güvenli)...');
			$tables = WPCB_Database::get_tables();
			$changed = 0;
			foreach ($tables as $table) {
				$info = WPCB_Search_Replace::inspect_columns($table);
				if (empty($info['text'])) {
					continue;
				}
				$offset = 0;
				do {
					$res = WPCB_Search_Replace::replace_in_table(
						$table, $info['text'], $info['pk'], $offset, 1000, $state['from'], $state['to']
					);
					$changed += $res['changed'];
					$offset  += $res['rows'];
				} while ($res['rows'] >= 1000);
			}
			self::log($state, $changed . ' satır güncellendi.');

			// Guarantee the admin lands on THIS domain, not the source, even if
			// the table-wide replace above was interrupted on a prior attempt.
			self::force_site_address($state, $local_home, $local_siteurl);
		}

		// Re-apply the original admin login on top of the imported users, so the
		// site stays reachable with the SAME credentials as before the clone.
		// Runs last, after prefix-fix + search-replace, using the target prefix.
		if ($preserve_admin) {
			self::preserve_admin_login($state, $preserve_admin);
		}

		self::finish($state);
	}

	/**
	 * Capture the currently-authenticated admin (login + password hash + email)
	 * from the live database, before a restore replaces the users table.
	 *
	 * @return array|null
	 */
	private static function capture_current_admin() {
		if (!function_exists('wp_get_current_user')) {
			return null;
		}
		$u = wp_get_current_user();
		if (!$u || empty($u->ID) || empty($u->user_login) || empty($u->user_pass)) {
			return null;
		}
		return array(
			'user_login'   => (string) $u->user_login,
			'user_pass'    => (string) $u->user_pass, // already a stored hash
			'user_email'   => (string) $u->user_email,
			'display_name' => $u->display_name ? (string) $u->display_name : (string) $u->user_login,
		);
	}

	/**
	 * After the database import, make sure $admin (captured pre-import) can log
	 * in: update its password hash if the login now exists in the imported
	 * users table, otherwise insert it; either way grant administrator rights
	 * under the current (target) table prefix.
	 *
	 * @param array $state
	 * @param array $admin { user_login, user_pass, user_email, display_name }
	 */
	private static function preserve_admin_login(array &$state, array $admin) {
		global $wpdb;
		$users = $wpdb->prefix . 'users';
		$login = $admin['user_login'];

		// Identifiers (table names) are interpolated from $wpdb->prefix, never
		// user input; all VALUES are bound via prepare().
		$uid = $wpdb->get_var($wpdb->prepare("SELECT ID FROM `$users` WHERE user_login = %s LIMIT 1", $login));

		if ($uid) {
			$wpdb->query($wpdb->prepare("UPDATE `$users` SET user_pass = %s WHERE ID = %d", $admin['user_pass'], $uid));
		} else {
			$ok = $wpdb->query($wpdb->prepare(
				"INSERT INTO `$users` (user_login, user_pass, user_nicename, user_email, user_registered, display_name) VALUES (%s, %s, %s, %s, %s, %s)",
				$login,
				$admin['user_pass'],
				sanitize_title($login),
				$admin['user_email'],
				current_time('mysql'),
				$admin['display_name']
			));
			$uid = $ok ? (int) $wpdb->insert_id : 0;
		}

		if (!$uid) {
			self::log($state, 'UYARI: Yönetici girişi korunamadı (kullanıcı yazılamadı). Kaynak sitenin bilgileriyle giriş yapmanız gerekebilir.');
			return;
		}

		// administrator capability + legacy user_level, under the target prefix.
		self::upsert_usermeta($uid, $wpdb->prefix . 'capabilities', 'a:1:{s:13:"administrator";b:1;}');
		self::upsert_usermeta($uid, $wpdb->prefix . 'user_level', '10');

		$state['result']['admin_preserved'] = true;
		self::log($state, 'Hedef yönetici girişi korundu.');
	}

	/**
	 * Insert or update a single usermeta row by (user_id, meta_key).
	 */
	private static function upsert_usermeta($uid, $meta_key, $meta_value) {
		global $wpdb;
		$meta = $wpdb->prefix . 'usermeta';
		$id   = $wpdb->get_var($wpdb->prepare("SELECT umeta_id FROM `$meta` WHERE user_id = %d AND meta_key = %s LIMIT 1", $uid, $meta_key));
		if ($id) {
			$wpdb->query($wpdb->prepare("UPDATE `$meta` SET meta_value = %s WHERE umeta_id = %d", $meta_value, $id));
		} else {
			$wpdb->query($wpdb->prepare("INSERT INTO `$meta` (user_id, meta_key, meta_value) VALUES (%d, %s, %s)", $uid, $meta_key, $meta_value));
		}
	}

	/**
	 * Delete WP Clone & Backup job state that arrived with an imported database
	 * (the source site's own jobs), keeping only the job currently finishing.
	 * Without this the target shows the source's old backup as a phantom
	 * "interrupted job" it can never sensibly resume.
	 *
	 * @param string $current_id The restore job that owns this run.
	 */
	private static function purge_foreign_job_state($current_id) {
		global $wpdb;
		$like  = $wpdb->esc_like('wpcb_job_') . '%';
		$names = $wpdb->get_col($wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
			$like
		));
		$keep = 'wpcb_job_' . $current_id;
		foreach ((array) $names as $name) {
			if ($name !== $keep) {
				delete_option($name);
			}
		}

		// The imported resume pointer / lock belong to the source; the current
		// job clears its own pointer in step() right after finish().
		$ptr = get_option('wpcb_resume_job');
		if (is_array($ptr) && (empty($ptr['id']) || $ptr['id'] !== $current_id)) {
			delete_option('wpcb_resume_job');
		}
		delete_transient(WPCB_Plugin::LOCK_KEY);
	}

	/**
	 * Remove generated-asset and page caches left over from the source site.
	 * These hardcode the old domain in CSS/JS, so until they are rebuilt the
	 * cloned site shows broken fonts (cross-origin) and images. All listed
	 * directories are caches that their plugin/theme regenerates on demand, so
	 * deleting them is safe.
	 */
	private static function clear_destination_caches(array &$state) {
		$content = untrailingslashit(WP_CONTENT_DIR);
		$upload  = wp_upload_dir();
		$ubase   = !empty($upload['basedir']) ? untrailingslashit($upload['basedir']) : $content . '/uploads';

		$dirs = array(
			$content . '/cache',                 // generic / W3TC / WP Super Cache
			$content . '/litespeed',             // LiteSpeed Cache
			$content . '/et-cache',              // Divi
			$ubase . '/cache',
			$ubase . '/woodmart-css-cache',      // WoodMart
			$ubase . '/elementor/css',           // Elementor
			$ubase . '/bb-plugin/cache',         // Beaver Builder
			$ubase . '/oxygen/css',              // Oxygen
		);

		$cleared = 0;
		foreach ($dirs as $d) {
			if (is_dir($d)) {
				WPCB_Backup::rrmdir($d);
				$cleared++;
			}
		}

		// Also drop any object-cache/page-cache drop-in left active so the new
		// site starts on a clean cache layer for this host.
		if (function_exists('wp_cache_flush')) {
			wp_cache_flush();
		}

		if ($cleared > 0) {
			self::log($state, $cleared . ' önbellek klasörü temizlendi (CSS/JS yeni adrese göre yeniden üretilecek). Tarayıcıda sert yenileme (Ctrl+Shift+R) önerilir.');
		}
	}

	private static function finish(array &$state) {
		// A partial restore is never a successful restore. Keep safe mode and all
		// working files in place so the administrator can retry without exposing a
		// half-written theme/plugin set to visitors.
		if (!empty($state['extract_failures'])) {
			throw new Exception((int) $state['extract_failures'] . ' dosya arşivden çıkarılamadı; geri yükleme eksik kaldığı için güvenli biçimde durduruldu.');
		}
		if (!empty($state['import_errors'])) {
			throw new Exception('Veritabanı içe aktarımında hata bulundu; geri yükleme tamamlanmış sayılmadı.');
		}

		// Every other file is in place and (when selected) the database now
		// matches them, so the deferred mu-plugins can finally land; then drop
		// the safe-mode guard so the next bootstrap loads the restored site.
		if (!empty($state['restore_files'])) {
			self::extract_deferred($state);
			if (!empty($state['extract_failures'])) {
				throw new Exception((int) $state['extract_failures'] . ' dosya arşivden çıkarılamadı; geri yükleme eksik kaldığı için güvenli biçimde durduruldu.');
			}
		}
		self::remove_restore_guard($state);

		// A clone/restore that imported the database also pulled in the SOURCE
		// site's own WP Clone & Backup job records — the backup job + resume
		// pointer it used to build the package. Left behind, they surface here as
		// a phantom "interrupted job" pointing at the source's tables. Drop every
		// wpcb job artifact except the one we are finishing.
		self::purge_foreign_job_state($state['id']);

		// Drop generated CSS/JS and page caches so the cloned site rebuilds its
		// assets for THIS domain. A stale cache still references the source
		// domain, which blocks cross-origin fonts and breaks images until purged.
		self::clear_destination_caches($state);

		// Flush caches so the new data is visible.
		wp_cache_flush();

		// Remove the working directory and any temporary upload/download zip.
		WPCB_Backup::rrmdir($state['workdir']);
		if ($state['delete_after'] && file_exists($state['zip_path'])) {
			@unlink($state['zip_path']);
		}

		$new_home = isset($state['manifest']['site']['home_url']) ? $state['manifest']['site']['home_url'] : '';
		$state['result'] = array_merge((array) $state['result'], array(
			'home_url'       => home_url(),
			'prefix_changed' => ($state['source_prefix'] !== $state['target_prefix']),
			'url_changed'    => !empty($state['from']),
			'errors'         => $state['import_errors'],
		));
		$state['phase'] = 'done';
		self::log($state, 'Geri yükleme tamamlandı.');

		/**
		 * Fires when a restore/clone has finished successfully. Extensions can
		 * hook here for post-restore tasks or notifications.
		 *
		 * @param array $result
		 * @param array $state
		 */
		do_action('wpcb_restore_completed', $state['result'], $state);
	}

	// -----------------------------------------------------------------------
	// Safe-mode guard & entry routing
	// -----------------------------------------------------------------------

	/**
	 * Absolute mu-plugins directory (created on demand), trailing slash.
	 *
	 * @return string
	 */
	private static function guard_dir() {
		$dir = defined('WPMU_PLUGIN_DIR') && WPMU_PLUGIN_DIR
			? WPMU_PLUGIN_DIR
			: WP_CONTENT_DIR . '/mu-plugins';
		return trailingslashit($dir);
	}

	/**
	 * Whether a failed/interrupted restore is currently holding the public site
	 * in maintenance-safe mode.
	 *
	 * @return bool
	 */
	public static function is_safe_mode_active() {
		return file_exists(self::guard_dir() . self::GUARD_FLAG);
	}

	/**
	 * Administrator-triggered emergency release. A normal successful restore
	 * uses remove_restore_guard(); this public method exists only for recovery
	 * after an unrecoverable/manual decision.
	 *
	 * @return bool True when an active guard was removed.
	 */
	public static function release_safe_mode() {
		$dir = self::guard_dir();
		$was_active = file_exists($dir . self::GUARD_FLAG);
		@unlink($dir . self::GUARD_FLAG);
		@unlink($dir . self::GUARD_FILE);
		if ($was_active) {
			WPCB_Logger::write('RESTORE: güvenli mod yönetici tarafından elle kapatıldı.');
		}
		return $was_active && !file_exists($dir . self::GUARD_FLAG);
	}

	/**
	 * Install the safe-mode guard (idempotent): an mu-plugin that, while its
	 * flag file exists, stops WordPress from loading any other plugin or the
	 * theme. The flag is a FILE (not an option) so the database import — which
	 * replaces the options table wholesale — cannot accidentally disarm it
	 * mid-restore.
	 */
	private static function ensure_restore_guard(array &$state) {
		// Arm whenever files will be overwritten OR a database will be imported.
		// Both can brick the site if a step is cut short: file extraction
		// overwrites live plugin/theme code, and a DB import replaces the options
		// table (active_plugins/template/stylesheet) with the source's — either
		// one fatals the next bootstrap if left half-applied. The guard keeps all
		// other plugins and the theme off until finish() disarms it.
		if (empty($state['restore_files']) && empty($state['restore_database'])) {
			return;
		}
		$dir = self::guard_dir();
		if (!is_dir($dir)) {
			wp_mkdir_p($dir);
		}
		$guard = $dir . self::GUARD_FILE;
		$flag  = $dir . self::GUARD_FLAG;

		if (!file_exists($guard)) {
			$tmp = $guard . '.wpcb-new';
			if (false !== @file_put_contents($tmp, self::guard_source())) {
				@rename($tmp, $guard);
			}
		}
		if (!file_exists($flag)) {
			@file_put_contents($flag, $state['id']);
		}

		if (file_exists($guard) && file_exists($flag)) {
			if (empty($state['guard_armed'])) {
				$state['guard_armed'] = true;
				self::log($state, 'Güvenli mod açıldı: geri yükleme bitene kadar diğer eklentiler ve tema geçici olarak devre dışı (canlı dosyaların üzerine yazmak siteyi çökertmesin diye). İşlem bitince otomatik kapanır.');
				WPCB_Logger::write('RESTORE: güvenli mod mu-plugin yazıldı: ' . $guard);
			}
		} else {
			// Not fatal: extraction still works, only without crash protection.
			WPCB_Logger::write('RESTORE uyarı: güvenli mod dosyası yazılamadı (' . $dir . ' yazılabilir değil olabilir).');
		}

		// Drop-ins (object-cache.php, advanced-cache.php, db.php, …) load BEFORE
		// mu-plugins, so the guard above cannot suppress them. A drop-in left from
		// the source host (or a previous crashed run) routinely fatals every
		// request on the new server — which also kills the admin-ajax step that
		// imports the database, leaving the clone half-done. Move them aside for
		// the duration so the restore can run; the related plugin regenerates the
		// right one for this host afterwards.
		//
		// Only do this when EXTRACTING FILES: a cross-host file clone can carry the
		// source's wrong drop-ins. For a database-only restore the on-disk drop-ins
		// are the target's own working copies (and are never auto-restored), so
		// moving them aside would permanently disable a working object cache.
		if (!empty($state['restore_files'])) {
			self::neutralize_dropins($state);
		}
	}

	/**
	 * Rename host-specific drop-ins aside (idempotent) so they cannot fatal the
	 * restore steps or the post-restore site. Not restored automatically: after
	 * a cross-host clone the source's drop-in is wrong for this server, and the
	 * target's own is regenerated by its plugin on next load.
	 */
	private static function neutralize_dropins(array &$state) {
		if (!empty($state['dropins_neutralized'])) {
			return;
		}
		$state['dropins_neutralized'] = true;
		$content = untrailingslashit(WP_CONTENT_DIR);
		$count   = 0;
		foreach (self::$dropins as $f) {
			$path = $content . '/' . $f;
			if (file_exists($path)) {
				$aside = $path . '.wpcb-disabled';
				@unlink($aside); // clear any stale copy first
				if (@rename($path, $aside)) {
					$count++;
					WPCB_Logger::write('RESTORE: drop-in geçici devre dışı bırakıldı: ' . $f);
				}
			}
		}
		if ($count > 0) {
			self::log($state, $count . ' adet sunucuya özgü drop-in geçici devre dışı bırakıldı (object-cache.php, advanced-cache.php, db.php gibi) — çapraz sunucu klonlamasında bunlar siteyi çökertebilir.');
		}
	}

	/**
	 * Pin siteurl/home to the local addresses captured before the import, with a
	 * direct options write. A safety net so the admin can never redirect back to
	 * the source domain even if the table-wide URL replace was cut short.
	 */
	private static function force_site_address(array &$state, $home, $siteurl) {
		if ('' === (string) $home || '' === (string) $siteurl) {
			return;
		}
		global $wpdb;
		$opt = $wpdb->prefix . 'options';
		$wpdb->query($wpdb->prepare("UPDATE `$opt` SET option_value = %s WHERE option_name = 'home'", $home));
		$wpdb->query($wpdb->prepare("UPDATE `$opt` SET option_value = %s WHERE option_name = 'siteurl'", $siteurl));
		self::log($state, 'Site adresi bu domaine sabitlendi: ' . $home);
	}

	/**
	 * Remove the safe-mode guard. Called only from finish(): after an error the
	 * guard intentionally STAYS, keeping wp-admin reachable on a half-written
	 * site so the job can be resumed; it disappears when a retry completes.
	 */
	private static function remove_restore_guard(array &$state) {
		$dir = self::guard_dir();
		@unlink($dir . self::GUARD_FLAG);
		@unlink($dir . self::GUARD_FILE);
		if (!empty($state['guard_armed'])) {
			self::log($state, 'Güvenli mod kapatıldı: eklentiler ve tema yeniden etkin.');
		}
	}

	/**
	 * PHP source of the guard mu-plugin. Self-contained: it must keep working
	 * even while this plugin's own files are unreadable for a moment, so it
	 * references no WPCB class — only its sibling flag file and the plugin
	 * basename baked in at write time.
	 *
	 * @return string
	 */
	private static function guard_source() {
		$basename = WPCB_BASENAME; // e.g. "wp-clone-backup/wp-clone-backup.php"
		$src = <<<'PHP'
<?php
/**
 * WP Clone & Backup — geri yükleme güvenli modu (otomatik oluşturuldu).
 *
 * Bu dosya bir geri yükleme/klonlama sırasında eklenir ve işlem bitince
 * otomatik silinir. Yanındaki ".wpcb-restore-active" bayrak dosyası durdukça
 * WordPress başka hiçbir eklentiyi ve temayı YÜKLEMEZ; böylece canlı dosyalar
 * değiştirilirken site çökmez. Bir sorun olursa iki dosyayı da elle silmek
 * güvenli moddan çıkarır.
 */
if (!defined('ABSPATH')) { exit; }
if (!file_exists(__DIR__ . '/.wpcb-restore-active')) { return; }

$wpcb_keep_plugin = '%WPCB_BASENAME%';

add_filter('option_active_plugins', function ($plugins) use ($wpcb_keep_plugin) {
	$keep = array();
	foreach ((array) $plugins as $plugin) {
		if ($plugin === $wpcb_keep_plugin) { $keep[] = $plugin; }
	}
	return $keep;
}, PHP_INT_MAX);

add_filter('site_option_active_sitewide_plugins', function ($plugins) use ($wpcb_keep_plugin) {
	$keep = array();
	foreach ((array) $plugins as $plugin => $time) {
		if ($plugin === $wpcb_keep_plugin) { $keep[$plugin] = $time; }
	}
	return $keep;
}, PHP_INT_MAX);

// Point WordPress at a theme that does not exist: core then simply skips
// loading any theme code (no functions.php), which cannot fatal.
add_filter('pre_option_template',   function () { return 'wpcb-restore-safe-mode'; }, PHP_INT_MAX);
add_filter('pre_option_stylesheet', function () { return 'wpcb-restore-safe-mode'; }, PHP_INT_MAX);

// Visitors get a brief maintenance note; wp-admin, AJAX, cron and login are
// untouched so the restore keeps stepping and the admin can keep working.
add_action('template_redirect', function () {
	if (is_admin() || (defined('DOING_AJAX') && DOING_AJAX) || (defined('DOING_CRON') && DOING_CRON)) { return; }
	if (!headers_sent()) { status_header(503); header('Retry-After: 120'); header('Content-Type: text/html; charset=utf-8'); }
	echo '<!doctype html><html><head><meta charset="utf-8"><title>Bakım</title></head><body style="font-family:sans-serif;text-align:center;padding-top:10vh;"><h1>Site kısa bir bakımda</h1><p>Taşıma / geri yükleme sürüyor. Birkaç dakika içinde tekrar deneyin.</p></body></html>';
	exit;
}, 0);
PHP;
		return str_replace('%WPCB_BASENAME%', $basename, $src) . "\n";
	}

	/**
	 * Route one extract-list target: 'skip' (never write), 'defer' (write at
	 * the very end of the restore) or 'normal'.
	 *
	 * @param string $target Absolute target path from the extract list.
	 * @return string
	 */
	private static function entry_disposition($target) {
		$norm = self::normalize_path($target);
		$base = basename($norm);

		// Our own guard files must never be overwritten by package contents.
		if (self::GUARD_FILE === $base || self::GUARD_FLAG === $base) {
			return 'skip';
		}

		// Host-specific drop-ins directly in wp-content.
		$content = self::normalize_path(untrailingslashit(WP_CONTENT_DIR));
		if (in_array($base, self::$dropins, true) && $norm === $content . '/' . $base) {
			return 'skip';
		}

		// mu-plugins: loaded on every bootstrap, guard cannot suppress them.
		$mu = self::normalize_path(untrailingslashit(self::guard_dir()));
		if ($norm === $mu || 0 === strpos($norm, $mu . '/')) {
			return 'defer';
		}

		return 'normal';
	}

	/**
	 * Append one extract-list line to the deferred list (extracted in finish()).
	 */
	private static function defer_entry(array &$state, $line) {
		if (empty($state['deferred_list_path'])) {
			// Jobs started by an older version lack this key.
			$state['deferred_list_path'] = $state['workdir'] . 'deferred-list.txt';
		}
		$fh = fopen($state['deferred_list_path'], 'ab');
		if ($fh) {
			fwrite($fh, $line . "\n");
			fclose($fh);
		}
	}

	/**
	 * Extract everything stashed by defer_entry(), as the restore's last act.
	 */
	private static function extract_deferred(array &$state) {
		$list = !empty($state['deferred_list_path']) ? $state['deferred_list_path'] : $state['workdir'] . 'deferred-list.txt';
		if (!is_file($list)) {
			return;
		}
		$lines = file($list, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
		if (!is_array($lines) || empty($lines)) {
			return;
		}

		$done = 0;
		if (!empty($state['stream_extract'])) {
			$zh = fopen($state['zip_path'], 'rb');
			if ($zh) {
				foreach ($lines as $line) {
					$parts = explode("\t", $line);
					if (count($parts) >= 4 && (float) $parts[3] >= 0) {
						if (WPCB_Filesystem::copy_stored_from_handle($zh, (float) $parts[3], (float) $parts[1], $parts[2])) {
							$done++;
						}
					}
				}
				fclose($zh);
			}
		} else {
			$batch = array();
			foreach ($lines as $line) {
				$parts = explode("\t", $line);
				if (count($parts) >= 3) {
					$batch[] = array($parts[0], $parts[2]);
				}
			}
			if (!empty($batch)) {
				$res  = WPCB_Filesystem::extract_entries_batch($state['zip_path'], $batch);
				$done = $res['ok'];
			}
		}
		self::log($state, number_format_i18n($done) . ' ertelenmiş dosya (mu-plugins) en sonda yüklendi.');
		$expected = count($lines);
		if ($done < $expected) {
			$state['extract_failures'] = (isset($state['extract_failures']) ? (int) $state['extract_failures'] : 0) + ($expected - $done);
		}
	}

	// -----------------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------------

	/**
	 * Map an archive entry name to an absolute target path, or false to skip.
	 * Skips manifest/sql, the plugin's own directory (to avoid overwriting
	 * itself mid-restore) and anything outside wp-content.
	 *
	 * SECURITY: this is the choke point that prevents "ZIP slip" / archive
	 * traversal. A malicious package could contain an entry such as
	 * "wp-content/../../etc/passwd"; without the checks below it would be
	 * written outside wp-content and could overwrite arbitrary server files.
	 *
	 * @return string|false
	 */
	private static function map_entry_to_target($name) {
		// Normalise separators and reject NUL bytes outright (defence against
		// poisoned-null-byte path tricks on some PHP/OS combinations).
		$name = str_replace('\\', '/', (string) $name);
		if (false !== strpos($name, "\0")) {
			return false;
		}
		if (0 !== strpos($name, 'wp-content/')) {
			return false;
		}
		// Reject any ".." path segment anywhere in the entry name. This is the
		// primary ZIP-slip guard: with no ".." the resolved path can never climb
		// above its base directory.
		foreach (explode('/', $name) as $seg) {
			if ('..' === $seg) {
				return false;
			}
		}
		$rel = substr($name, strlen('wp-content/'));
		if ('' === $rel || '/' === substr($name, -1)) {
			return false;
		}

		$upload      = wp_upload_dir();
		$std_uploads = untrailingslashit(WP_CONTENT_DIR) . '/uploads';

		if (0 === strpos($rel, 'uploads/') && untrailingslashit($upload['basedir']) !== $std_uploads) {
			$base   = untrailingslashit($upload['basedir']);
			$target = $base . substr($rel, strlen('uploads'));
		} else {
			$base   = untrailingslashit(WP_CONTENT_DIR);
			$target = trailingslashit(WP_CONTENT_DIR) . $rel;
		}

		// Defence in depth: make sure the resolved target still lives inside its
		// intended base directory even if a crafted entry slipped past the
		// segment check above.
		if (!self::path_within($base, $target)) {
			return false;
		}

		// Never overwrite ourselves while running.
		if (0 === strpos($target, untrailingslashit(WPCB_DIR))) {
			return false;
		}

		return $target;
	}

	/**
	 * Lexically test whether $path is inside $base (no filesystem access, so it
	 * works for targets that do not exist yet). Both are normalised first.
	 *
	 * @return bool
	 */
	private static function path_within($base, $path) {
		$base = self::normalize_path($base);
		$path = self::normalize_path($path);
		if ('' === $base) {
			return false;
		}
		return $path === $base || 0 === strpos($path, $base . '/');
	}

	/**
	 * Collapse "." and ".." segments lexically and unify separators. Used so the
	 * containment check cannot be fooled by redundant or relative segments.
	 *
	 * @return string
	 */
	private static function normalize_path($path) {
		$path     = str_replace('\\', '/', (string) $path);
		$absolute = isset($path[0]) && '/' === $path[0];
		$parts    = array();
		foreach (explode('/', $path) as $seg) {
			if ('' === $seg || '.' === $seg) {
				continue;
			}
			if ('..' === $seg) {
				array_pop($parts);
				continue;
			}
			$parts[] = $seg;
		}
		return ($absolute ? '/' : '') . implode('/', $parts);
	}

	/**
	 * Only direct public HTTPS sources can be used for a migration.
	 * Offline and private installations can upload a trusted local ZIP.
	 *
	 * @param string $url
	 * @return true|string  True if allowed, otherwise an error message.
	 */
	private static function is_safe_pull_url($url) {
		$parts = wp_parse_url((string) $url);
		if (empty($parts['scheme']) || 'https' !== strtolower($parts['scheme'])
			|| isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
			|| (isset($parts['port']) && 443 !== (int) $parts['port'])) {
			return 'Yalnızca kullanıcı bilgisi içermeyen doğrudan HTTPS bağlantılarını kullanın.';
		}
		if (empty($parts['host'])) {
			return 'Bağlantıda geçerli bir alan adı bulunamadı.';
		}

		// Build the list of candidate IPs (the host may be an IP literal or a
		// name that resolves to several addresses).
		$host = $parts['host'];
		$ips  = array();
		$lit  = trim($host, '[]'); // IPv6 literals arrive bracketed
		if (filter_var($lit, FILTER_VALIDATE_IP)) {
			$ips[] = $lit;
		} else {
			$v4 = function_exists('gethostbynamel') ? @gethostbynamel($host) : false;
			if (is_array($v4)) {
				$ips = array_merge($ips, $v4);
			}
			$aaaa = function_exists('dns_get_record') && defined('DNS_AAAA') ? @dns_get_record($host, DNS_AAAA) : false;
			if (is_array($aaaa)) {
				foreach ($aaaa as $rec) {
					if (!empty($rec['ipv6'])) {
						$ips[] = $rec['ipv6'];
					}
				}
			}
		}

		if (empty($ips)) {
			return 'Kaynak adresi doğrulanamadı. Yerel ZIP yüklemeyi deneyin.';
		}
		foreach ($ips as $ip) {
			// FILTER_FLAG_NO_RES_RANGE rejects reserved ranges, which include
			// loopback (127/8, ::1) and link-local (169.254/16, fe80::/10).
			if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE)) {
				return 'Bu bağlantı yerel/dahili bir adrese (loopback veya link-local) işaret ediyor ve güvenlik nedeniyle engellendi.';
			}
			if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE)
				|| (defined('FILTER_FLAG_GLOBAL_RANGE') && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE))
				|| 0 === stripos($ip, '::ffff:')) {
				return 'Bu bağlantı özel bir ağ adresine işaret ediyor ve site ayarlarınca engellendi.';
			}
		}
		return true;
	}

	/**
	 * Sanitise the untrusted "site" block of a package manifest before any of
	 * its values are used as search/replace needles or table prefixes. URLs are
	 * passed through esc_url_raw (so junk schemes are dropped), control bytes
	 * are stripped from the path, and the prefix is reduced to a safe identifier.
	 *
	 * @param array $manifest
	 * @return array{home_url:string,site_url:string,abspath:string,table_prefix:string}
	 */
	private static function sanitize_manifest_site(array $manifest) {
		$site  = isset($manifest['site']) && is_array($manifest['site']) ? $manifest['site'] : array();
		$strip = static function ($v) {
			return str_replace(array("\0", "\r", "\n"), '', is_string($v) ? $v : '');
		};
		return array(
			'home_url'     => isset($site['home_url']) ? esc_url_raw($strip($site['home_url'])) : '',
			'site_url'     => isset($site['site_url']) ? esc_url_raw($strip($site['site_url'])) : '',
			'abspath'      => isset($site['abspath']) ? $strip($site['abspath']) : '',
			'table_prefix' => isset($site['table_prefix']) ? preg_replace('/[^A-Za-z0-9_]/', '', (string) $site['table_prefix']) : '',
		);
	}

	private static function percent(array $state) {
		$has_dl = !empty($state['download_total']);
		switch ($state['phase']) {
			case 'download':
				$d = $state['download_total'] > 0 ? min(1, $state['download_offset'] / $state['download_total']) : 0;
				return (int) ($d * 55);
			case 'init':
				return $has_dl ? 57 : 3;
			case 'extract_files':
				$p = $state['total_extract'] > 0 ? min(1, $state['extracted'] / $state['total_extract']) : 1;
				return $has_dl ? (int) (58 + $p * 30) : (int) (3 + $p * 57);
			case 'database':
				return $has_dl ? 90 : 65;
			case 'done':
			case 'error':
				return 100;
		}
		return 0;
	}

	private static function message(array $state) {
		switch ($state['phase']) {
			case 'download':
				$done_mb  = (int) round((float) $state['download_offset'] / (1024 * 1024));
				$total_mb = $state['download_total'] > 0 ? (int) round((float) $state['download_total'] / (1024 * 1024)) : 0;
				$tot_str  = $total_mb > 0 ? number_format($total_mb) . ' MB' : '?';
				return 'Paket indiriliyor: ' . number_format($done_mb) . ' MB / ' . $tot_str;
			case 'init':
				return 'Hazırlanıyor...';
			case 'extract_files':
				return 'Dosyalar geri yükleniyor: ' . number_format_i18n($state['extracted']) . '/' . number_format_i18n($state['total_extract']);
			case 'database':
				return 'Veritabanı içe aktarılıyor ve URL\'ler güncelleniyor (bu işlem biraz sürebilir, lütfen bekleyin)...';
			case 'done':
				return 'Geri yükleme tamamlandı.';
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
		return array(
			'id'      => $state['id'],
			'phase'   => $state['phase'],
			'percent' => self::percent($state),
			'message' => self::message($state),
			'done'    => in_array($state['phase'], array('done', 'error'), true),
			'error'   => $state['error'],
			'result'  => $state['result'],
			'log'     => $state['log'],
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

	private static function option_key($id) {
		return 'wpcb_job_' . $id;
	}

	private static function save(array $state) {
		update_option(self::option_key($state['id']), $state, false);
	}

	private static function load($id) {
		$id    = preg_replace('/[^a-zA-Z0-9_]/', '', $id);
		$state = get_option(self::option_key($id));
		return is_array($state) ? $state : false;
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
}
