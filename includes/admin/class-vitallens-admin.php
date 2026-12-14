<?php
/**
 * Admin menu, assets, the screen shell and the one-off notices.
 *
 * @package VitalLens
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin bootstrap.
 */
class VitalLens_Admin {

	const CAPABILITY = 'manage_options';
	const SLUG       = 'vitallens';

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'parent_file', array( __CLASS__, 'highlight_menu' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( VITALLENS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * A Settings link on the plugins list.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-settings' ) ) . '">' . esc_html__( 'Settings', 'vitallens' ) . '</a>'
		);
		return $links;
	}

	/**
	 * Keep the VitalLens menu open on the screens that have no entry of their
	 * own, with the entry they were reached from marked.
	 *
	 * @param string $parent_file Parent menu being marked.
	 * @return string
	 */
	public static function highlight_menu( $parent_file ) {
		global $plugin_page, $submenu_file;
		if ( self::SLUG . '-page' === $plugin_page ) {
			$submenu_file = self::SLUG . '-tracked'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			return self::SLUG;
		}
		if ( self::SLUG . '-report' === $plugin_page ) {
			$submenu_file = self::SLUG; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			return self::SLUG;
		}
		return $parent_file;
	}

	/**
	 * Open one of our screens.
	 *
	 * Everything inside #vl-screen is re-rendered and swapped in place, so the
	 * progress bar and messages sit outside it and survive a refresh.
	 *
	 * @param string $screen Screen name, as VitalLens_Ajax::view() knows it.
	 * @return void
	 */
	public static function open_screen( $screen ) {
		?>
		<div class="wrap vl-wrap">
			<hr class="wp-header-end">
			<noscript><div class="vl-notice vl-notice--bad"><p><?php esc_html_e( 'VitalLens needs JavaScript for its buttons and filters.', 'vitallens' ); ?></p></div></noscript>
			<div id="vl-progress" class="vl-progress" role="status" aria-live="polite" hidden></div>
			<div id="vl-screen" data-vl-screen="<?php echo esc_attr( $screen ); ?>">
		<?php
	}

	/**
	 * Close a screen opened with open_screen().
	 *
	 * @return void
	 */
	public static function close_screen() {
		?>
			</div>
			<div id="vl-toast" class="vl-toast" role="status" aria-live="polite"></div>
		</div>
		<?php
	}

	/**
	 * The one-off messages: after activation, after an upgrade, and when
	 * auto-tracking has reached its limit.
	 *
	 * @return void
	 */
	public static function notices() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return;
		}
		$ours     = false !== strpos( $screen->id, self::SLUG );
		$settings = admin_url( 'admin.php?page=' . self::SLUG . '-settings' );

		if ( in_array( $screen->id, array( 'plugins', 'dashboard' ), true ) && get_transient( 'vitallens_activated' ) && ! VitalLens_Settings::has_key() ) {
			self::notice(
				'activated',
				'info',
				__( 'VitalLens is ready. Add your free PageSpeed API key to start measuring.', 'vitallens' ),
				admin_url( 'admin.php?page=' . self::SLUG ),
				__( 'Set it up', 'vitallens' )
			);
		}

		if ( $ours && get_option( 'vitallens_upgrade_notice' ) ) {
			self::notice(
				'upgrade',
				'info',
				__( 'New in VitalLens: newly published pages can be tracked automatically. It is off on your site because each tracked page uses your API quota.', 'vitallens' ),
				$settings . '#vl-content',
				__( 'Choose in Settings', 'vitallens' )
			);
		}

		if ( $ours && get_option( 'vitallens_auto_limit_hit' ) ) {
			$auto_limit = (int) VitalLens_Settings::get( 'auto_limit', 200 );
			self::notice(
				'limit',
				'warning',
				sprintf(
					/* translators: %d: the limit. */
					__( 'New content is no longer being added automatically: %d pages are already tracked, the limit you set.', 'vitallens' ),
					$auto_limit
				),
				$settings . '#vl-content',
				__( 'Change the limit', 'vitallens' )
			);
		}
	}

	/**
	 * One dismissible core-style notice.
	 *
	 * @param string $key   Which one, for dismissal.
	 * @param string $type  'info' or 'warning'.
	 * @param string $text  Message.
	 * @param string $url   Button target.
	 * @param string $label Button text.
	 * @return void
	 */
	private static function notice( $key, $type, $text, $url, $label ) {
		?>
		<div class="notice notice-<?php echo esc_attr( $type ); ?> is-dismissible" data-vl-notice="<?php echo esc_attr( $key ); ?>">
			<p><?php echo esc_html( $text ); ?> <a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * Add the menu.
	 *
	 * @return void
	 */
	public static function menu() {
		add_menu_page(
			__( 'VitalLens', 'vitallens' ),
			__( 'VitalLens', 'vitallens' ),
			self::CAPABILITY,
			self::SLUG,
			array( 'VitalLens_Dashboard_Page', 'render' ),
			self::menu_icon(),
			58
		);

		$pages = array(
			array( self::SLUG, __( 'Dashboard', 'vitallens' ), array( 'VitalLens_Dashboard_Page', 'render' ) ),
			array( self::SLUG . '-tracked', __( 'Tracked pages', 'vitallens' ), array( 'VitalLens_Tracked_Page', 'render' ) ),
			array( self::SLUG . '-settings', __( 'Settings', 'vitallens' ), array( 'VitalLens_Settings_Page', 'render' ) ),
		);
		foreach ( $pages as $page ) {
			add_submenu_page( self::SLUG, $page[1], $page[1], self::CAPABILITY, $page[0], $page[2] );
		}

		/*
		 * Routable but not listed: both are reached from a link, and a menu
		 * entry for "whichever page you last clicked" is noise. Registered
		 * under our menu, then taken off it just before it is drawn -- which
		 * is what gives them a title and keeps the VitalLens menu open.
		 */
		add_submenu_page( self::SLUG, __( 'Page report', 'vitallens' ), __( 'Page report', 'vitallens' ), self::CAPABILITY, self::SLUG . '-page', array( 'VitalLens_Detail_Page', 'render' ) );
		add_submenu_page( self::SLUG, __( 'Core Web Vitals report', 'vitallens' ), __( 'Core Web Vitals report', 'vitallens' ), self::CAPABILITY, self::SLUG . '-report', array( 'VitalLens_Report_Page', 'render' ) );
		add_action( 'admin_head', array( __CLASS__, 'hide_screens' ) );
	}

	/**
	 * Take the two link-only screens off the menu.
	 *
	 * @return void
	 */
	public static function hide_screens() {
		remove_submenu_page( self::SLUG, self::SLUG . '-page' );
		remove_submenu_page( self::SLUG, self::SLUG . '-report' );
	}

	/**
	 * The brand mark, inline so it inherits the admin menu's colour scheme.
	 *
	 * @return string A data URI.
	 */
	public static function menu_icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40">'
			. '<rect x="6" y="21" width="5" height="12" rx="2" fill="black"/>'
			. '<rect x="13" y="11" width="5" height="22" rx="2" fill="black"/>'
			. '<rect x="20" y="16" width="5" height="17" rx="2" fill="black"/>'
			. '<rect x="27" y="24" width="5" height="9" rx="2" fill="black"/>'
			. '</svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- required form for a menu icon data URI.
	}

	/**
	 * Load our stylesheet and script only where we draw something.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public static function assets( $hook ) {
		/*
		 * Our own screens; the post lists, where the column and its Track
		 * button live; the dashboard, for the widget; and the plugins list,
		 * for dismissing the setup notice.
		 */
		$shared = in_array( $hook, array( 'edit.php', 'index.php', 'plugins.php' ), true );
		if ( false === strpos( (string) $hook, self::SLUG ) && ! $shared ) {
			return;
		}
		if ( 'plugins.php' !== $hook ) {
			wp_enqueue_style( 'vitallens-admin', VITALLENS_URL . 'assets/admin.css', array(), VITALLENS_VERSION );
		}

		wp_enqueue_script( 'vitallens-admin', VITALLENS_URL . 'assets/admin.js', array(), VITALLENS_VERSION, true );
		wp_localize_script(
			'vitallens-admin',
			'vitallensAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( VitalLens_Ajax::NONCE ),
				'i18n'    => array(
					'loading'       => __( 'Loading…', 'vitallens' ),
					'saving'        => __( 'Saving…', 'vitallens' ),
					'testing'       => __( 'Asking Google to score your home page…', 'vitallens' ),
					'sending'       => __( 'Sending…', 'vitallens' ),
					'checking'      => __( 'Asking Google to measure this page. It usually takes 10–30 seconds.', 'vitallens' ),
					/* translators: 1: position, 2: total, 3: page and device. */
					'progress'      => __( 'Checking %1$s of %2$s: %3$s', 'vitallens' ),
					'stop'          => __( 'Stop', 'vitallens' ),
					'stopping'      => __( 'Stopping after this page…', 'vitallens' ),
					/* translators: 1: number checked, 2: number that failed. */
					'finished'      => __( 'Finished: %1$s checked, %2$s failed.', 'vitallens' ),
					'nothingDue'    => __( 'Everything has been checked within its interval.', 'vitallens' ),
					/* translators: %s: number of checks. */
					'checkAll'      => __( 'Check all %s again', 'vitallens' ),
					'noneTracked'   => __( 'No pages are being tracked yet.', 'vitallens' ),
					'copied'        => __( 'Copied', 'vitallens' ),
					'copy'          => __( 'Copy', 'vitallens' ),
					'failed'        => __( 'Something went wrong. Try again.', 'vitallens' ),
					'expired'       => __( 'This page has been open too long. Reload it and try again.', 'vitallens' ),
					'leave'         => __( 'Checks are still running. Leave anyway?', 'vitallens' ),
				),
			)
		);
	}

	/**
	 * The PHP binary a cron entry on this host should use.
	 *
	 * PHP_BINARY is what is actually running, which on cPanel is the
	 * EasyApache build rather than whatever `which php` reports — a real trap
	 * that silently produces a cron job doing nothing.
	 *
	 * @return string
	 */
	public static function php_binary() {
		if ( defined( 'PHP_BINARY' ) && PHP_BINARY && is_string( PHP_BINARY ) ) {
			return PHP_BINARY;
		}
		return '/usr/local/bin/php';
	}

	/**
	 * The cron command for this install, ready to paste.
	 *
	 * @return string
	 */
	public static function cron_command() {
		return sprintf(
			'*/15 * * * * %s %swp-cron.php >/dev/null 2>&1',
			self::php_binary(),
			trailingslashit( ABSPATH )
		);
	}

	/**
	 * The WP-CLI form, for hosts that have it.
	 *
	 * @return string
	 */
	public static function cron_command_cli() {
		return sprintf(
			'*/15 * * * * cd %s && wp cron event run --due-now >/dev/null 2>&1',
			untrailingslashit( ABSPATH )
		);
	}
}
