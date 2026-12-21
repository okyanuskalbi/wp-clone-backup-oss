<?php
/**
 * Main plugin orchestrator.
 *
 * @package WP_Clone_Backup
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}

class WPCB_Plugin {

	/** @var WPCB_Plugin */
	private static $instance = null;

	/** @var WPCB_Admin */
	public $admin;

	/** @var WPCB_Ajax */
	public $ajax;

	/**
	 * Singleton accessor.
	 *
	 * @return WPCB_Plugin
	 */
	public static function instance() {
		if (null === self::$instance) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter('cron_schedules', array(__CLASS__, 'cron_schedules'));
		add_action('wpcb_scheduled_backup', array(__CLASS__, 'run_scheduled_backup'));
		add_action('wpcb_scheduled_backup_step', array(__CLASS__, 'run_scheduled_backup_step'), 10, 1);
		add_action('init', array(__CLASS__, 'sync_schedule'));

		// Front-controller pieces.
		$this->ajax = new WPCB_Ajax();

		if (is_admin()) {
			$this->admin = new WPCB_Admin();
		}

		// Secure file download endpoint (used by clone "pull" and manual download).
		add_action('init', array('WPCB_Filesystem', 'maybe_serve_download'));
	}

	// -----------------------------------------------------------------------
	// Activation / deactivation
	// -----------------------------------------------------------------------

	public static function on_activate() {
		// Make sure the protected backup directory exists.
		WPCB_Filesystem::ensure_backup_dir();

		// Seed default settings if not present.
		if (false === get_option('wpcb_settings')) {
			add_option('wpcb_settings', self::default_settings());
		}

		// A site-unique secret used to sign secure download links.
		if (false === get_option('wpcb_download_secret')) {
			add_option('wpcb_download_secret', wp_generate_password(64, true, true));
		}

		add_filter('cron_schedules', array(__CLASS__, 'cron_schedules'));
		self::sync_schedule();
	}

	public static function on_deactivate() {
		// We intentionally keep backups on deactivation. Full cleanup happens
		// in uninstall.php only.
		wp_clear_scheduled_hook('wpcb_scheduled_backup');
		wp_clear_scheduled_hook('wpcb_scheduled_backup_step');
	}

	/**
	 * Default settings array.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'components'      => array('database', 'plugins', 'themes', 'uploads', 'others'),
			'exclude_dirs'    => 'node_modules,cache,wpcb-backups,backup,backups,.git',
			'max_backups'     => 10,
			'schedule_enabled'=> 0,
			'schedule_frequency' => 'daily',
			'delete_backups_on_uninstall' => 0,
		);
	}

	/**
	 * Get a setting value.
	 *
	 * @param string $key
	 * @param mixed  $default
	 * @return mixed
	 */
	public static function get_setting($key, $default = null) {
		$settings = wp_parse_args((array) get_option('wpcb_settings', array()), self::default_settings());
		return isset($settings[$key]) ? $settings[$key] : $default;
	}

	// -----------------------------------------------------------------------
	// Scheduled backups
	// -----------------------------------------------------------------------

	/**
	 * Add a portable weekly interval (older WordPress versions do not provide
	 * one). The callback is deterministic, so registering it more than once is
	 * harmless.
	 *
	 * @param array $schedules
	 * @return array
	 */
	public static function cron_schedules($schedules) {
		if (!isset($schedules['weekly'])) {
			$schedules['weekly'] = array(
				'interval' => WEEK_IN_SECONDS,
				'display'  => __('Haftada bir', 'wp-clone-backup'),
			);
		}
		return $schedules;
	}

	/**
	 * Keep the recurring event in sync with the saved settings.
	 */
	public static function sync_schedule() {
		$enabled   = (bool) self::get_setting('schedule_enabled', 0);
		$frequency = self::get_setting('schedule_frequency', 'daily');
		if (!in_array($frequency, array('daily', 'weekly'), true)) {
			$frequency = 'daily';
		}

		$current = function_exists('wp_get_scheduled_event') ? wp_get_scheduled_event('wpcb_scheduled_backup') : false;
		if (!$enabled) {
			if (wp_next_scheduled('wpcb_scheduled_backup')) {
				wp_clear_scheduled_hook('wpcb_scheduled_backup');
			}
			return;
		}

		if ($current && isset($current->schedule) && $current->schedule !== $frequency) {
			wp_clear_scheduled_hook('wpcb_scheduled_backup');
			$current = false;
		}
		if (!$current && !wp_next_scheduled('wpcb_scheduled_backup')) {
			wp_schedule_event(time() + 5 * MINUTE_IN_SECONDS, $frequency, 'wpcb_scheduled_backup');
		}
	}

	/**
	 * Start a background backup from WP-Cron. The normal backup engine remains
	 * the single source of truth; cron merely advances its resumable state
	 * machine without needing an open browser tab.
	 */
	public static function run_scheduled_backup() {
		if (!(bool) self::get_setting('schedule_enabled', 0)) {
			return;
		}
		if (self::is_busy()) {
			WPCB_Logger::write('ZAMANLI YEDEK: başka bir iş çalıştığı için bu tur atlandı.');
			return;
		}

		// Recover an interrupted cron-owned job before creating a new archive.
		// This covers a fatal/server restart that happened after a step completed
		// but before it could enqueue its successor.
		$resume = self::get_resume();
		if (is_array($resume) && isset($resume['kind']) && 'backup' === $resume['kind']) {
			$pending = WPCB_Backup::peek($resume['id']);
			if (is_array($pending) && empty($pending['done']) && isset($pending['origin']) && 'scheduled' === $pending['origin']) {
				self::schedule_backup_step($resume['id']);
				return;
			}
		}

		$components = (array) self::get_setting('components', self::default_settings()['components']);
		$exclude    = array_filter(array_map('trim', explode(',', (string) self::get_setting('exclude_dirs', ''))));
		$state      = WPCB_Backup::start($components, $exclude, 'scheduled');
		if (empty($state['id']) || !empty($state['error'])) {
			WPCB_Logger::write('ZAMANLI YEDEK başlatılamadı: ' . (isset($state['error']) ? $state['error'] : 'bilinmeyen hata'));
			return;
		}

		self::schedule_backup_step($state['id']);
	}

	/**
	 * Advance one background-backup step and queue the next one. Single events
	 * make the runner idempotent and keep every HTTP request short.
	 *
	 * @param string $id
	 */
	public static function run_scheduled_backup_step($id) {
		$id = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $id);
		if ('' === $id) {
			return;
		}
		$state = WPCB_Backup::step($id);
		if (empty($state['done'])) {
			self::schedule_backup_step($id);
		} elseif (!empty($state['error'])) {
			WPCB_Logger::write('ZAMANLI YEDEK başarısız: ' . $state['error']);
		}
	}

	/**
	 * Queue at most one successor step for a cron-owned backup.
	 *
	 * @param string $id
	 */
	private static function schedule_backup_step($id) {
		$args = array($id);
		if (!wp_next_scheduled('wpcb_scheduled_backup_step', $args)) {
			wp_schedule_single_event(time() + 10, 'wpcb_scheduled_backup_step', $args);
		}
	}

	// -----------------------------------------------------------------------
	// Concurrency lock
	//
	// A single advisory lock prevents two heavy jobs (backup/restore) from
	// running at once and corrupting each other's state or hammering the DB.
	// It is stored as a transient so it always auto-expires, and it is treated
	// as stale once it has not been refreshed for LOCK_STALE seconds (a job
	// refreshes it on every step), so a crashed job never blocks the UI for
	// long.
	// -----------------------------------------------------------------------

	const LOCK_KEY    = 'wpcb_active_job';
	const LOCK_TTL    = 900; // transient lifetime (15 min safety net)
	const LOCK_STALE  = 120; // seconds without a refresh before we consider it dead

	/**
	 * Persistent pointer to the latest resumable job. Unlike the lock (a 120 s
	 * transient that vanishes the moment stepping stops — e.g. when the browser
	 * session expires mid-download), this option survives indefinitely so the UI
	 * can offer "resume" after a re-login. Cleared only when a job reaches a
	 * terminal phase.
	 */
	const RESUME_KEY  = 'wpcb_resume_job';

	/**
	 * Currently held lock, or false. Shape: { id, type, time }.
	 *
	 * @return array|false
	 */
	public static function active_job() {
		$lock = get_transient(self::LOCK_KEY);
		return is_array($lock) ? $lock : false;
	}

	/**
	 * Acquire (or refresh) the lock for a job.
	 *
	 * @param string $id
	 * @param string $type 'backup' | 'restore'
	 */
	public static function lock_job($id, $type) {
		set_transient(self::LOCK_KEY, array('id' => $id, 'type' => $type, 'time' => time()), self::LOCK_TTL);
		self::mark_resume($id, $type);
	}

	/**
	 * Whether a *different* job is actively holding the lock right now (i.e. it
	 * was refreshed within the staleness window).
	 *
	 * @param string $self_id Job id to ignore (the caller's own job).
	 * @return array|false The blocking lock, or false if free.
	 */
	public static function is_busy($self_id = '') {
		$lock = self::active_job();
		if (!$lock || empty($lock['id'])) {
			return false;
		}
		if ($self_id !== '' && $lock['id'] === $self_id) {
			return false;
		}
		$age = time() - (isset($lock['time']) ? (int) $lock['time'] : 0);
		return ($age < self::LOCK_STALE) ? $lock : false;
	}

	/**
	 * Release the lock if it belongs to this job (or is already gone).
	 *
	 * @param string $id
	 */
	public static function unlock_job($id) {
		$lock = self::active_job();
		if (!$lock || empty($lock['id']) || $lock['id'] === $id) {
			delete_transient(self::LOCK_KEY);
		}
		self::clear_resume($id);
	}

	// -----------------------------------------------------------------------
	// Resumable-job pointer
	//
	// Lets the admin page recover a job that was interrupted by something the
	// retry/back-off machinery cannot fix on its own — most importantly a
	// WordPress auth session that expired mid-download (the AJAX endpoint then
	// stops firing and admin-ajax just returns "0"). The job state and the
	// partially-downloaded package both live on disk, so after a re-login the
	// user can continue exactly where they left off instead of starting a
	// multi-GB transfer over.
	// -----------------------------------------------------------------------

	/**
	 * Record (without churn) which job can currently be resumed.
	 *
	 * @param string $id
	 * @param string $kind 'backup' | 'restore'
	 */
	public static function mark_resume($id, $kind) {
		$cur = get_option(self::RESUME_KEY);
		if (is_array($cur) && isset($cur['id'], $cur['kind']) && $cur['id'] === $id && $cur['kind'] === $kind) {
			return; // unchanged — avoid a needless write every step
		}
		update_option(self::RESUME_KEY, array('id' => $id, 'kind' => $kind), false);
	}

	/**
	 * Forget the resume pointer when (and only when) it belongs to this job.
	 *
	 * @param string $id
	 */
	public static function clear_resume($id) {
		$cur = get_option(self::RESUME_KEY);
		if (!is_array($cur) || empty($cur['id']) || $cur['id'] === $id) {
			delete_option(self::RESUME_KEY);
		}
	}

	/**
	 * The job that can be resumed right now, as { id, kind }, or false.
	 *
	 * Falls back to scanning recent job options when no pointer is stored, so a
	 * job that was interrupted before this feature existed can still be picked
	 * up.
	 *
	 * @return array|false
	 */
	public static function get_resume() {
		$cur = get_option(self::RESUME_KEY);
		if (is_array($cur) && !empty($cur['id']) && !empty($cur['kind'])) {
			return $cur;
		}
		return self::discover_resume();
	}

	/**
	 * Find the most recent non-terminal job by scanning the stored job options.
	 *
	 * @return array|false
	 */
	private static function discover_resume() {
		global $wpdb;
		$like = $wpdb->esc_like('wpcb_job_') . '%';
		$names = $wpdb->get_col($wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id DESC LIMIT 20",
			$like
		));
		foreach ((array) $names as $name) {
			$state = get_option($name);
			if (!is_array($state) || empty($state['id']) || empty($state['phase'])) {
				continue;
			}
			if (in_array($state['phase'], array('done', 'error'), true)) {
				continue;
			}
			// Restore states carry restore-only keys; everything else is a backup.
			$kind = array_key_exists('restore_database', $state) ? 'restore' : 'backup';
			return array('id' => $state['id'], 'kind' => $kind);
		}
		return false;
	}
}
