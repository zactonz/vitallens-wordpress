<?php
/**
 * Every admin-ajax action, and the one that re-renders a screen.
 *
 * Screens are refreshed by rendering the same PHP again and swapping the
 * result in, so there is one template per screen and the browser never builds
 * a figure of its own.
 *
 * Each handler checks the nonce and the capability before doing anything.
 *
 * @package VitalLens
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin AJAX handlers.
 */
class VitalLens_Ajax {

	const NONCE = 'vitallens_admin';

	/**
	 * Register the actions, all for signed-in users only.
	 *
	 * @return void
	 */
	public static function boot() {
		$actions = array( 'view', 'track', 'bulk', 'save_settings', 'save_key', 'test_key', 'test_email', 'backup', 'run_queue', 'check_one', 'run_finish', 'dismiss' );
		foreach ( $actions as $action ) {
			add_action( 'wp_ajax_vitallens_' . $action, array( __CLASS__, $action ) );
		}
	}

	/**
	 * Refuse anyone who should not be here.
	 *
	 * @return void
	 */
	private static function guard() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( VitalLens_Admin::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do that.', 'vitallens' ) ), 403 );
		}
	}

	/**
	 * A posted scalar, unslashed and cleaned.
	 *
	 * @param string $key Field name.
	 * @return string
	 */
	private static function field( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verified it before any handler reads input.
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	/**
	 * Render one screen for the query it would have had as a full page load.
	 *
	 * @return void
	 */
	public static function view() {
		self::guard();

		$screens = array(
			'dashboard' => 'VitalLens_Dashboard_Page',
			'tracked'   => 'VitalLens_Tracked_Page',
			'page'      => 'VitalLens_Detail_Page',
			'settings'  => 'VitalLens_Settings_Page',
		);
		$screen = sanitize_key( self::field( 'screen' ) );
		if ( ! isset( $screens[ $screen ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown screen.', 'vitallens' ) ), 400 );
		}

		$query = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in guard(); each value is sanitised by the screen's args().
		parse_str( ltrim( (string) wp_unslash( isset( $_POST['query'] ) ? $_POST['query'] : '' ), '?' ), $query );

		$class = $screens[ $screen ];
		ob_start();
		call_user_func( array( $class, 'content' ), call_user_func( array( $class, 'args' ), $query ) );
		wp_send_json_success( array( 'html' => ob_get_clean() ) );
	}

	/**
	 * Start or stop tracking one page on one device.
	 *
	 * @return void
	 */
	public static function track() {
		self::guard();

		$post_id = absint( self::field( 'post' ) );
		$device  = self::field( 'device' );
		$on      = '1' === self::field( 'on' );
		$devices = 'all' === $device
			? (array) VitalLens_Settings::get( 'devices', array( 'mobile' ) )
			: array_intersect( VitalLens_Content::devices(), array( $device ) );

		if ( ! $devices ) {
			wp_send_json_error( array( 'message' => __( 'Choose mobile or desktop.', 'vitallens' ) ), 400 );
		}
		if ( $on && ! VitalLens_Content::is_trackable( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Only published, public pages can be tracked.', 'vitallens' ) ), 400 );
		}

		self::apply( array( $post_id ), $devices, $on );

		$title = VitalLens_Content::title_for( $post_id );
		$label = implode( ' + ', array_map( array( 'VitalLens_Content', 'device_label' ), $devices ) );
		wp_send_json_success(
			array(
				'message' => $on
					/* translators: 1: page title, 2: device names. */
					? sprintf( __( 'Now tracking %1$s on %2$s.', 'vitallens' ), $title, $label )
					/* translators: 1: page title, 2: device names. */
					: sprintf( __( 'Stopped tracking %1$s on %2$s. Its history is kept.', 'vitallens' ), $title, $label ),
				'tone'    => 'ok',
			)
		);
	}

	/**
	 * Start or stop tracking the ticked rows.
	 *
	 * @return void
	 */
	public static function bulk() {
		self::guard();

		$ids    = array_values( array_unique( array_map( 'absint', array_filter( explode( ',', self::field( 'posts' ) ), 'strlen' ) ) ) );
		$device = self::field( 'device' );
		$on     = '1' === self::field( 'on' );
		if ( 'both' === $device ) {
			$devices = VitalLens_Content::devices();
		} elseif ( 'all' === $device ) {
			$devices = $on ? (array) VitalLens_Settings::get( 'devices', array( 'mobile' ) ) : VitalLens_Content::devices();
		} else {
			$devices = array_values( array_intersect( VitalLens_Content::devices(), array( $device ) ) );
		}
		if ( ! $ids || ! $devices ) {
			wp_send_json_error( array( 'message' => __( 'Tick at least one page first.', 'vitallens' ) ), 400 );
		}
		if ( $on ) {
			$ids = array_values( array_filter( $ids, array( 'VitalLens_Content', 'is_trackable' ) ) );
		}

		self::apply( $ids, $devices, $on );

		$page_count = count( $ids );
		wp_send_json_success(
			array(
				'message' => $on
					/* translators: %d: number of pages. */
					? sprintf( _n( 'Now tracking %d page.', 'Now tracking %d pages.', $page_count, 'vitallens' ), $page_count )
					/* translators: %d: number of pages. */
					: sprintf( _n( 'Stopped tracking %d page. Its history is kept.', 'Stopped tracking %d pages. Their history is kept.', $page_count, 'vitallens' ), $page_count ),
				'tone'    => 'ok',
			)
		);
	}

	/**
	 * Track or untrack a set of pages on a set of devices.
	 *
	 * @param int[]    $ids     Post ids.
	 * @param string[] $devices Devices.
	 * @param bool     $on      Track or stop.
	 * @return void
	 */
	private static function apply( $ids, $devices, $on ) {
		foreach ( $ids as $post_id ) {
			foreach ( $devices as $device ) {
				if ( $on ) {
					VitalLens_Store::track( $post_id, $device );
				} else {
					VitalLens_Store::untrack( $post_id, $device );
				}
			}
		}
		if ( $on ) {
			VitalLens_Plugin::schedule();
		}
		VitalLens_History::record_today();
	}

	/**
	 * Save the settings form.
	 *
	 * @return void
	 */
	public static function save_settings() {
		self::guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard(); VitalLens_Settings::sanitize() cleans every field.
		$raw = wp_unslash( $_POST );
		VitalLens_Settings::save( is_array( $raw ) ? $raw : array() );
		VitalLens_Plugin::schedule();

		wp_send_json_success(
			array(
				'message' => __( 'Settings saved.', 'vitallens' ),
				'tone'    => 'ok',
			)
		);
	}

	/**
	 * Test a key, and keep it only if Google accepts it.
	 *
	 * Used by the setup card, where saving a key that does not work would
	 * leave the screen claiming setup was done.
	 *
	 * @return void
	 */
	public static function save_key() {
		self::guard();

		$key = self::field( 'api_key' );
		if ( '' === $key ) {
			wp_send_json_error( array( 'message' => __( 'Paste a key first.', 'vitallens' ) ) );
		}

		$client = new VitalLens_PSI_Client( $key );
		$result = $client->test( home_url( '/' ) );
		if ( is_wp_error( $result ) ) {
			/*
			 * A home page Google cannot load (a staging site, a login wall,
			 * localhost) says nothing about the key, so it is saved with the
			 * reason shown rather than refused.
			 */
			if ( 'vitallens_unreachable' !== $result->get_error_code() ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			}
		}

		VitalLens_Settings::save( array_merge( VitalLens_Settings::all(), array( 'api_key' => $key ) ) );
		VitalLens_Plugin::schedule();

		wp_send_json_success(
			array(
				'message' => is_wp_error( $result )
					/* translators: %s: why the home page could not be checked. */
					? sprintf( __( 'Key saved, but Google could not check your home page: %s', 'vitallens' ), $result->get_error_message() )
					: __( 'Key accepted and saved. Now choose the pages to watch.', 'vitallens' ),
				'tone'    => is_wp_error( $result ) ? 'bad' : 'ok',
			)
		);
	}

	/**
	 * Check that a key works, without saving it.
	 *
	 * Probes the site's own home page: it is guaranteed to exist, and a key
	 * that can read it can read anything else we will ask for.
	 *
	 * @return void
	 */
	public static function test_key() {
		self::guard();

		// Test what was typed if anything was, so the button answers for the
		// key in front of you rather than the one saved an hour ago.
		$typed = self::field( 'api_key' );
		$key   = ( '' !== $typed && false === strpos( $typed, '•' ) ) ? $typed : (string) VitalLens_Settings::get( 'api_key', '' );

		if ( '' === trim( $key ) ) {
			wp_send_json_error( array( 'message' => __( 'Paste a key first.', 'vitallens' ) ) );
		}

		$client = new VitalLens_PSI_Client( $key );
		$result = $client->test( home_url( '/' ) );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message' => __( 'Key accepted — Google answered for your home page.', 'vitallens' ),
				'tone'    => 'ok',
			)
		);
	}

	/**
	 * Send the current state to the alert address now.
	 *
	 * @return void
	 */
	public static function test_email() {
		self::guard();

		$sent = VitalLens_Alerts::send_test();
		$to   = VitalLens_Settings::alert_recipient();

		if ( is_wp_error( $sent ) ) {
			$reason = $sent->get_error_message();
			wp_send_json_error(
				array(
					'message' => '' !== $reason
						/* translators: 1: address, 2: the mail system's error. */
						? sprintf( __( 'WordPress could not send to %1$s: %2$s', 'vitallens' ), $to, $reason )
						/* translators: %s: address. */
						: sprintf( __( 'WordPress could not send to %s. Your host may block mail from PHP; an SMTP plugin usually fixes it.', 'vitallens' ), $to ),
				)
			);
		}

		wp_send_json_success(
			array(
				/* translators: %s: address. */
				'message' => sprintf( __( 'Sent to %s. If it has not arrived in a few minutes, check spam; many hosts need an SMTP plugin for mail to be delivered.', 'vitallens' ), $to ),
				'tone'    => 'ok',
			)
		);
	}

	/**
	 * Create, restore or delete a backup.
	 *
	 * @return void
	 */
	public static function backup() {
		self::guard();

		$do   = sanitize_key( self::field( 'do' ) );
		$file = sanitize_file_name( self::field( 'file' ) );

		if ( 'create' === $do ) {
			$result  = VitalLens_Backup::create();
			$message = __( 'Backup written to your uploads folder.', 'vitallens' );
		} elseif ( 'restore' === $do ) {
			$result  = VitalLens_Backup::restore( $file );
			$message = is_wp_error( $result ) ? '' : VitalLens_Settings_Page::restored_message( $result['tracked'], $result['checks'] );
		} elseif ( 'delete' === $do ) {
			$result  = VitalLens_Backup::delete( $file );
			$message = __( 'Backup deleted.', 'vitallens' );
		} else {
			wp_send_json_error( array( 'message' => __( 'Unknown action.', 'vitallens' ) ), 400 );
		}

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success(
			array(
				'message' => $message,
				'tone'    => 'ok',
			)
		);
	}

	/**
	 * What "Run checks now" is going to check.
	 *
	 * The browser then asks for one check at a time: a page takes 10 to 30
	 * seconds, so a single request for twenty of them would time out.
	 *
	 * @return void
	 */
	public static function run_queue() {
		self::guard();

		if ( ! VitalLens_Settings::has_key() ) {
			wp_send_json_error( array( 'message' => __( 'No API key saved yet — nothing can be checked until one is.', 'vitallens' ) ) );
		}

		$force = '1' === self::field( 'force' );
		$rows  = $force
			? VitalLens_Store::get_active()
			: VitalLens_Store::get_due( (int) VitalLens_Settings::get( 'interval_hours', 24 ), 500 );

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'tracked' => (int) $row->id,
				'label'   => VitalLens_Content::title_for( $row->post_id, $row->url ) . ' · ' . VitalLens_Content::device_label( $row->strategy ),
			);
		}

		wp_send_json_success(
			array(
				'items'  => $items,
				'active' => VitalLens_Store::count_active(),
			)
		);
	}

	/**
	 * Check one tracked row now, whether or not it is due.
	 *
	 * @return void
	 */
	public static function check_one() {
		self::guard();

		if ( ! VitalLens_Settings::has_key() ) {
			wp_send_json_error( array( 'message' => __( 'No API key saved yet — nothing can be checked until one is.', 'vitallens' ) ) );
		}

		$tracked_id = absint( self::field( 'tracked' ) );
		$tracked    = $tracked_id ? VitalLens_Store::get_tracked( $tracked_id ) : null;
		if ( ! $tracked || ! (int) $tracked->active ) {
			wp_send_json_error( array( 'message' => __( 'That page is not being tracked.', 'vitallens' ) ), 404 );
		}

		$result = VitalLens_Checker::run_one( $tracked );
		if ( is_wp_error( $result ) ) {
			VitalLens_Store::touch( $tracked_id );
			// Google's own reason: "that URL is not reachable" is what the
			// person needs to read, and "check failed" throws it away.
			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
					'code'    => $result->get_error_code(),
				)
			);
		}

		if ( '1' !== self::field( 'batch' ) ) {
			VitalLens_History::record_today();
		}

		wp_send_json_success(
			array(
				'message' => __( 'Checked.', 'vitallens' ),
				'tone'    => 'ok',
			)
		);
	}

	/**
	 * Wrap up a manual run.
	 *
	 * The schedule's "last run" stamp is deliberately not touched: it is the
	 * evidence that cron is alive, and a manual run must not hide a dead one.
	 *
	 * @return void
	 */
	public static function run_finish() {
		self::guard();
		VitalLens_History::record_today();
		VitalLens_Alerts::flush_digest();
		wp_send_json_success( array() );
	}

	/**
	 * Put away a one-off notice.
	 *
	 * @return void
	 */
	public static function dismiss() {
		self::guard();
		$which = sanitize_key( self::field( 'notice' ) );
		if ( 'upgrade' === $which ) {
			delete_option( 'vitallens_upgrade_notice' );
		} elseif ( 'limit' === $which ) {
			delete_option( 'vitallens_auto_limit_hit' );
		} elseif ( 'activated' === $which ) {
			delete_transient( 'vitallens_activated' );
		}
		wp_send_json_success( array() );
	}
}
