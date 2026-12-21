<?php
/**
 * AJAX endpoints. Every handler verifies the nonce and the capability before
 * doing anything.
 *
 * @package WP_Clone_Backup
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}

class WPCB_Ajax {

	/** @var bool Whether the fatal-error shutdown handler is registered. */
	private static $fatal_armed = false;

	public function __construct() {
		$map = array(
			'wpcb_backup_start'   => 'backup_start',
			'wpcb_backup_step'    => 'backup_step',
			'wpcb_backup_cancel'  => 'backup_cancel',
			'wpcb_list_backups'   => 'list_backups',
			'wpcb_delete_backup'  => 'delete_backup',
			'wpcb_download_link'  => 'download_link',
			'wpcb_restore_start'  => 'restore_start',
			'wpcb_restore_upload' => 'restore_upload',
			'wpcb_clone_pull'     => 'clone_pull',
			'wpcb_restore_step'   => 'restore_step',
			'wpcb_get_log'        => 'get_log',
			'wpcb_clear_log'      => 'clear_log',
			'wpcb_ping'           => 'ping',
			'wpcb_active_job'     => 'active_job',
		);
		foreach ($map as $action => $method) {
			add_action('wp_ajax_' . $action, array($this, $method));
		}
	}

	/**
	 * Register a shutdown handler that captures uncatchable fatal errors
	 * (memory exhaustion, etc.), writes them to the debug log and returns them
	 * to the browser as JSON instead of an opaque HTTP 500. Output buffering
	 * lets us discard a half-written response and emit clean JSON.
	 */
	private function arm_fatal_handler() {
		if (self::$fatal_armed) {
			return;
		}
		self::$fatal_armed = true;
		@ob_start();
		register_shutdown_function(function () {
			$err = error_get_last();
			if (empty($err)) {
				return;
			}
			$fatal = array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR);
			if (!in_array($err['type'], $fatal, true)) {
				return;
			}
			$message = 'PHP hatası (' . (int) $err['type'] . '), ' . basename($err['file']) . ' #' . (int) $err['line'];
			WPCB_Logger::write($message);

			if (!headers_sent()) {
				while (ob_get_level() > 0) {
					@ob_end_clean();
				}
				status_header(200);
				header('Content-Type: application/json; charset=utf-8');
				echo wp_json_encode(array('success' => false, 'data' => array('message' => $message, 'fatal' => true)));
			}
		});
	}

	/**
	 * Prepare the request for a potentially long / memory heavy task and make
	 * sure the response can only ever be clean JSON.
	 *
	 * Crucially this turns OFF display_errors: on PHP 8.x a stray deprecation
	 * or warning printed into the response would corrupt the JSON and surface
	 * in the browser as a generic "unexpected error".
	 */
	private function prepare_long_task() {
		@ini_set('display_errors', '0');
		@set_time_limit(0);
		if (function_exists('ignore_user_abort')) {
			ignore_user_abort(true);
		}
		if (function_exists('wp_raise_memory_limit')) {
			wp_raise_memory_limit('admin');
		}
	}

	/**
	 * Shared gatekeeper: verify nonce + capability or die with JSON error.
	 */
	private function guard() {
		$this->prepare_long_task();
		$this->arm_fatal_handler();
		if (!check_ajax_referer('wpcb_ajax', 'nonce', false)) {
			wp_send_json_error(array('message' => 'Güvenlik doğrulaması başarısız (nonce). Sayfayı yenileyip tekrar deneyin.'), 403);
		}
		if (!current_user_can(WPCB_CAPABILITY)) {
			wp_send_json_error(array('message' => 'Bu işlem için yetkiniz yok.'), 403);
		}
	}

	// -----------------------------------------------------------------------
	// Backup
	// -----------------------------------------------------------------------

	public function backup_start() {
		$this->guard();

		$allowed    = array('database', 'plugins', 'themes', 'uploads', 'others');
		$components = isset($_POST['components']) ? (array) wp_unslash($_POST['components']) : array();
		$components = array_values(array_intersect($allowed, array_map('sanitize_text_field', $components)));
		if (empty($components)) {
			wp_send_json_error(array('message' => 'En az bir bileşen seçmelisiniz.'));
		}

		$exclude_raw = isset($_POST['exclude']) ? sanitize_text_field(wp_unslash($_POST['exclude'])) : WPCB_Plugin::get_setting('exclude_dirs', '');
		$exclude     = array_filter(array_map('trim', explode(',', $exclude_raw)));

		wp_send_json_success(WPCB_Backup::start($components, $exclude));
	}

	public function backup_step() {
		$this->guard();
		$id = isset($_POST['id']) ? sanitize_text_field(wp_unslash($_POST['id'])) : '';
		wp_send_json_success(WPCB_Backup::step($id));
	}

	/** Cancel a resumable backup and remove only its owned temporary files. */
	public function backup_cancel() {
		$this->guard();
		$id = isset($_POST['id']) ? sanitize_text_field(wp_unslash($_POST['id'])) : '';
		$result = WPCB_Backup::cancel($id);
		if (!empty($result['cancelled'])) {
			wp_send_json_success($result);
		}
		wp_send_json_error(array('message' => isset($result['error']) ? $result['error'] : 'Yedekleme iptal edilemedi.'));
	}

	public function list_backups() {
		$this->guard();
		wp_send_json_success(array('backups' => WPCB_Filesystem::list_backups()));
	}

	public function delete_backup() {
		$this->guard();
		$file = isset($_POST['file']) ? wp_unslash($_POST['file']) : '';
		$ok   = WPCB_Filesystem::delete_backup($file);
		if ($ok) {
			wp_send_json_success(array('backups' => WPCB_Filesystem::list_backups()));
		}
		wp_send_json_error(array('message' => 'Yedek silinemedi.'));
	}

	/**
	 * Return a fresh signed download URL for a stored backup. Used both for the
	 * "download" button and for the "pull on target" clone link.
	 */
	public function download_link() {
		$this->guard();
		$file = isset($_POST['file']) ? wp_unslash($_POST['file']) : '';
		$path = WPCB_Filesystem::safe_backup_path($file);
		if (!$path || !file_exists($path)) {
			wp_send_json_error(array('message' => 'Yedek bulunamadı.'));
		}
		// A signed link exposes a full backup (database + password hashes) to anyone
		// who holds the URL, and the URL lands in server/proxy access logs. Cap the
		// lifetime at the longest legitimate need — a cross-host migration pull,
		// WPCB_CLONE_LINK_TTL (3 days) — instead of a looser 7-day window. The
		// manual "download" button asks for just 1 hour.
		$max_ttl = defined('WPCB_CLONE_LINK_TTL') ? WPCB_CLONE_LINK_TTL : 3 * DAY_IN_SECONDS;
		$ttl = isset($_POST['ttl']) ? max(300, min($max_ttl, (int) $_POST['ttl'])) : 6 * HOUR_IN_SECONDS;
		wp_send_json_success(array(
			'url'     => WPCB_Filesystem::get_signed_download_url(basename($path), $ttl),
			'expires' => time() + $ttl,
		));
	}

	// -----------------------------------------------------------------------
	// Restore / clone
	// -----------------------------------------------------------------------

	/**
	 * Common option parsing for the three restore entry points.
	 *
	 * @return array{restore_database:bool,restore_files:bool}
	 */
	private function restore_options() {
		return array(
			'restore_database' => !isset($_POST['restore_database']) || '0' !== (string) $_POST['restore_database'],
			'restore_files'    => !isset($_POST['restore_files']) || '0' !== (string) $_POST['restore_files'],
			// Opt-in: keep THIS site's admin login instead of the source's users.
			'keep_admin'       => isset($_POST['keep_admin']) && '1' === (string) $_POST['keep_admin'],
		);
	}

	/** Restore from a backup already stored on this server. */
	public function restore_start() {
		$this->guard();
		$file = isset($_POST['file']) ? wp_unslash($_POST['file']) : '';
		$path = WPCB_Filesystem::safe_backup_path($file);
		if (!$path || !file_exists($path)) {
			wp_send_json_error(array('message' => 'Yedek bulunamadı.'));
		}
		$opts = $this->restore_options();
		wp_send_json_success(WPCB_Restore::start(array(
			'zip_path'         => $path,
			'restore_database' => $opts['restore_database'],
			'restore_files'    => $opts['restore_files'],
			'keep_admin'       => $opts['keep_admin'],
			'delete_after'     => false,
		)));
	}

	/** Restore from an uploaded .zip (multipart POST). */
	public function restore_upload() {
		$this->guard();
		if (empty($_FILES['backup']) || !isset($_FILES['backup']['tmp_name']) || !is_uploaded_file($_FILES['backup']['tmp_name'])) {
			wp_send_json_error(array('message' => 'Yükleme alınamadı.'));
		}
		$orig = isset($_FILES['backup']['name']) ? sanitize_file_name($_FILES['backup']['name']) : 'upload.zip';
		if (!preg_match('/\.zip$/i', $orig)) {
			wp_send_json_error(array('message' => 'Sadece .zip dosyaları kabul edilir.'));
		}
		if (!WPCB_Filesystem::ensure_backup_dir()) {
			wp_send_json_error(array('message' => 'Geçici klasör yazılabilir değil.'));
		}

		$dest = WPCB_Filesystem::get_backup_dir() . '.incoming-' . wp_generate_password(10, false, false) . '.zip';
		if (!move_uploaded_file($_FILES['backup']['tmp_name'], $dest)) {
			wp_send_json_error(array('message' => 'Yüklenen dosya taşınamadı.'));
		}

		$opts = $this->restore_options();
		wp_send_json_success(WPCB_Restore::start(array(
			'zip_path'         => $dest,
			'restore_database' => $opts['restore_database'],
			'restore_files'    => $opts['restore_files'],
			'keep_admin'       => $opts['keep_admin'],
			'delete_after'     => true,
		)));
	}

	/** Clone "pull": download a package from a URL, then restore it. */
	public function clone_pull() {
		$this->guard();
		$url = isset($_POST['url']) ? esc_url_raw(wp_unslash($_POST['url'])) : '';
		if (!$url || !preg_match('#^https://#i', $url)) {
			wp_send_json_error(array('message' => 'Geçerli bir HTTPS taşıma bağlantısı girin.'));
		}

		// The package is downloaded in chunks by the restore step machine, so
		// this call returns immediately (no multi-GB synchronous download).
		$opts = $this->restore_options();
		wp_send_json_success(WPCB_Restore::start_download($url, array(
			'restore_database' => $opts['restore_database'],
			'restore_files'    => $opts['restore_files'],
			'keep_admin'       => $opts['keep_admin'],
		)));
	}

	public function restore_step() {
		$this->guard();
		$id = isset($_POST['id']) ? sanitize_text_field(wp_unslash($_POST['id'])) : '';
		wp_send_json_success(WPCB_Restore::step($id));
	}

	// -----------------------------------------------------------------------
	// Session keep-alive & resume
	// -----------------------------------------------------------------------

	/**
	 * Hand back a fresh AJAX nonce so a long-running job never dies just because
	 * its page-load nonce aged out (WordPress nonces live ~12-24 h).
	 *
	 * Deliberately checks capability only and NOT the nonce: the whole point is
	 * to recover when the caller's nonce has already expired, and minting a new
	 * nonce for an already-authenticated administrator is exactly how nonce
	 * bootstrapping is meant to work. If the auth cookie itself is gone the
	 * logged-in-only hook never fires and admin-ajax returns "0", which the
	 * browser reads as "you must log in again".
	 */
	public function ping() {
		if (!current_user_can(WPCB_CAPABILITY)) {
			wp_send_json_error(array('message' => 'Bu işlem için yetkiniz yok.'), 403);
		}
		wp_send_json_success(array('nonce' => wp_create_nonce('wpcb_ajax')));
	}

	/**
	 * Report the job that can be resumed right now (if any) so the UI can offer
	 * to continue it after an interruption. Read-only and capability-gated; no
	 * nonce check for the same reason as ping().
	 */
	public function active_job() {
		if (!current_user_can(WPCB_CAPABILITY)) {
			wp_send_json_error(array('message' => 'Bu işlem için yetkiniz yok.'), 403);
		}
		$ptr = WPCB_Plugin::get_resume();
		if (!$ptr) {
			wp_send_json_success(array('none' => true));
		}
		if ('restore' === $ptr['kind']) {
			$state = WPCB_Restore::peek($ptr['id']);
			$step  = 'wpcb_restore_step';
		} else {
			$state = WPCB_Backup::peek($ptr['id']);
			$step  = 'wpcb_backup_step';
		}
		if (!$state || !empty($state['done'])) {
			wp_send_json_success(array('none' => true));
		}
		wp_send_json_success(array('kind' => $ptr['kind'], 'step' => $step, 'state' => $state));
	}

	// -----------------------------------------------------------------------
	// Debug log
	// -----------------------------------------------------------------------

	public function get_log() {
		$this->guard();
		wp_send_json_success(array('log' => WPCB_Logger::tail(300)));
	}

	public function clear_log() {
		$this->guard();
		WPCB_Logger::clear();
		wp_send_json_success(array('log' => ''));
	}
}
