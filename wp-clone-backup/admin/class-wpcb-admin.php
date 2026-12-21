<?php
/**
 * Admin UI: menu, asset loading and page rendering.
 *
 * @package WP_Clone_Backup
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}

class WPCB_Admin {

	const SLUG = 'wp-clone-backup';

	public function __construct() {
		add_action('admin_init', array($this, 'privacy_notice'));
		add_action('admin_menu', array($this, 'menu'));
		add_action('admin_enqueue_scripts', array($this, 'assets'));
		add_action('admin_init', array($this, 'maybe_save_settings'));
		add_action('admin_init', array($this, 'maybe_release_safe_mode'));
	}

	/** Suggested privacy text for the site operator to adapt. */
	public function privacy_notice() {
		if (!function_exists('wp_add_privacy_policy_content')) {
			return;
		}
		$notice = __('Bu sitede oluşturulan yedekler kullanıcı verilerini, hesap bilgilerini ve yüklenen dosyaları içerebilir. Arşivler yapılandırılan yerel klasörde saklanır. Yönetici bir taşıma başlattığında seçilen hedef site arşivi kaynaktan indirir. Yedeklerin saklama süresini ve varsa harici depolama konumunu kendi politikanızda belirtin.', 'wp-clone-backup');
		wp_add_privacy_policy_content('WP Clone & Backup', '<p>' . esc_html($notice) . '</p>');
	}

	public function menu() {
		add_menu_page(
			__('WP Clone & Backup', 'wp-clone-backup'),
			__('Clone & Backup', 'wp-clone-backup'),
			WPCB_CAPABILITY,
			self::SLUG,
			array($this, 'render'),
			'dashicons-migrate',
			81
		);
	}

	public function assets($hook) {
		if ('toplevel_page_' . self::SLUG !== $hook) {
			return;
		}
		wp_enqueue_style('wpcb-admin', WPCB_URL . 'assets/css/admin.css', array(), WPCB_VERSION);
		wp_enqueue_script('wpcb-admin', WPCB_URL . 'assets/js/admin.js', array('jquery'), WPCB_VERSION, true);

		wp_localize_script('wpcb-admin', 'wpcbData', array(
			'ajaxUrl'  => admin_url('admin-ajax.php'),
			'nonce'    => wp_create_nonce('wpcb_ajax'),
			'homeUrl'  => home_url(),
			'siteUrl'  => site_url(),
			'i18n'     => array(
				'confirmDelete'  => __('Bu yedeği silmek istediğinize emin misiniz?', 'wp-clone-backup'),
				'confirmRestore' => __('DİKKAT: Geri yükleme mevcut veritabanının ve dosyaların üzerine yazar. Devam etmeden önce mevcut sitenin yedeğini aldığınızdan emin olun. Devam edilsin mi?', 'wp-clone-backup'),
				'working'        => __('İşleniyor...', 'wp-clone-backup'),
				'genericError'   => __('Beklenmeyen bir hata oluştu.', 'wp-clone-backup'),
				'copied'         => __('Kopyalandı!', 'wp-clone-backup'),
				'confirmCancel'  => __('Bu devam eden yedeklemeyi iptal edip geçici dosyaları silmek istediğinize emin misiniz?', 'wp-clone-backup'),
			),
		));
	}

	/**
	 * Persist the settings form.
	 */
	public function maybe_save_settings() {
		if (!isset($_POST['wpcb_settings_submit'])) {
			return;
		}
		if (!current_user_can(WPCB_CAPABILITY) || !check_admin_referer('wpcb_save_settings')) {
			return;
		}

		$allowed    = array('database', 'plugins', 'themes', 'uploads', 'others');
		$components = isset($_POST['components']) ? (array) wp_unslash($_POST['components']) : array();
		$components = array_values(array_intersect($allowed, array_map('sanitize_text_field', $components)));

		$settings = array(
			'components'      => empty($components) ? array('database') : $components,
			'exclude_dirs'    => isset($_POST['exclude_dirs']) ? sanitize_text_field(wp_unslash($_POST['exclude_dirs'])) : '',
			'max_backups'     => isset($_POST['max_backups']) ? max(0, (int) $_POST['max_backups']) : 10,
			'schedule_enabled'=> isset($_POST['schedule_enabled']) ? 1 : 0,
			'schedule_frequency' => isset($_POST['schedule_frequency']) && 'weekly' === sanitize_key(wp_unslash($_POST['schedule_frequency'])) ? 'weekly' : 'daily',
			'delete_backups_on_uninstall' => isset($_POST['delete_backups_on_uninstall']) ? 1 : 0,
		);
		update_option('wpcb_settings', $settings);
		WPCB_Plugin::sync_schedule();

		add_settings_error('wpcb', 'saved', __('Ayarlar kaydedildi.', 'wp-clone-backup'), 'updated');
	}

	/**
	 * Emergency escape hatch for a failed restore. Safe mode intentionally
	 * remains active after a destructive error; an administrator can release it
	 * here after inspecting the site or starting a fresh restore.
	 */
	public function maybe_release_safe_mode() {
		if (!isset($_POST['wpcb_release_safe_mode'])) {
			return;
		}
		if (!current_user_can(WPCB_CAPABILITY) || !check_admin_referer('wpcb_release_safe_mode')) {
			return;
		}
		if (WPCB_Restore::release_safe_mode()) {
			add_settings_error('wpcb', 'safe-mode-released', __('Geri yükleme güvenli modu kapatıldı. Siteyi hemen kontrol edin.', 'wp-clone-backup'), 'warning');
		} else {
			add_settings_error('wpcb', 'safe-mode-not-active', __('Güvenli mod zaten kapalı.', 'wp-clone-backup'), 'info');
		}
	}

	public function render() {
		if (!current_user_can(WPCB_CAPABILITY)) {
			wp_die(esc_html__('Yetkiniz yok.', 'wp-clone-backup'));
		}

		$tabs = array(
			'backup'  => __('Yedekle', 'wp-clone-backup'),
			'restore' => __('Geri Yükle', 'wp-clone-backup'),
			'clone'   => __('Klonla / Taşı', 'wp-clone-backup'),
			'settings'=> __('Ayarlar', 'wp-clone-backup'),
		);
		$active = isset($_GET['tab']) && isset($tabs[$_GET['tab']]) ? sanitize_key($_GET['tab']) : 'backup';

		echo '<div class="wrap wpcb-wrap">';
		echo '<h1><span class="dashicons dashicons-migrate"></span> ' . esc_html__('WP Clone & Backup', 'wp-clone-backup') . '</h1>';
		settings_errors('wpcb');

		// Multisite is only partially supported: we back up the tables for the
		// current site (those matching $wpdb->prefix), not every subsite. Warn
		// explicitly so a network admin never assumes the whole network is saved.
		if (is_multisite()) {
			echo '<div class="notice notice-warning"><p><strong>' .
				esc_html__('Multisite (ağ) tespit edildi.', 'wp-clone-backup') . '</strong> ' .
				esc_html__('Bu sürüm yalnızca geçerli sitenin tablolarını yedekler; tüm ağ (tüm alt siteler) tek pakette yedeklenmez. Tam ağ yedeği bu sürümde desteklenmemektedir.', 'wp-clone-backup') .
				'</p></div>';
		}

		echo '<h2 class="nav-tab-wrapper">';
		foreach ($tabs as $key => $label) {
			printf(
				'<a href="%s" class="nav-tab %s">%s</a>',
				esc_url(admin_url('admin.php?page=' . self::SLUG . '&tab=' . $key)),
				$active === $key ? 'nav-tab-active' : '',
				esc_html($label)
			);
		}
		echo '</h2>';

		echo '<div class="wpcb-tab-content">';
		$view = WPCB_DIR . 'admin/views/page-' . $active . '.php';
		if (file_exists($view)) {
			$settings = wp_parse_args((array) get_option('wpcb_settings', array()), WPCB_Plugin::default_settings());
			include $view;
		}
		echo '</div>';
		echo '</div>';
	}
}
