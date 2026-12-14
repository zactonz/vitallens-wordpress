<?php
/**
 * Tracking new content as it is published.
 *
 * Loaded on every request, not only in the admin: a scheduled post is
 * published by cron, and an import or the REST API publishes without any
 * admin screen either.
 *
 * @package VitalLens
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds newly published entries to the tracked list.
 */
class VitalLens_Auto {

	/**
	 * Hook publication.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
	}

	/**
	 * Track something the moment it first becomes public.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Previous status.
	 * @param WP_Post $post       The post.
	 * @return void
	 */
	public static function on_transition( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}
		// Until the upgrade has run, an existing install has not yet had
		// auto-tracking switched off, and cron can publish before it does.
		if ( (int) get_option( 'vitallens_db_version', 0 ) < 3 ) {
			return;
		}
		if ( ! VitalLens_Settings::get( 'auto_track' ) || ! $post instanceof WP_Post ) {
			return;
		}
		// An import can publish thousands at once; that is a decision for the
		// picker, not something to spend a quota on unasked.
		if ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) {
			return;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || '' !== (string) $post->post_password ) {
			return;
		}
		if ( ! array_key_exists( $post->post_type, VitalLens_Content::monitored_types() ) ) {
			return;
		}
		// Any row at all, including a removed one: someone who stopped tracking
		// a page and republishes it has already said what they want.
		if ( VitalLens_Store::rows_for_post( $post->ID ) ) {
			return;
		}
		$limit = (int) VitalLens_Settings::get( 'auto_limit', 200 );
		if ( VitalLens_Store::count_active_pages() >= $limit ) {
			update_option( 'vitallens_auto_limit_hit', time(), false );
			return;
		}

		foreach ( (array) VitalLens_Settings::get( 'devices', array( 'mobile' ) ) as $device ) {
			VitalLens_Store::track( $post->ID, $device );
		}
		VitalLens_Plugin::schedule();
	}
}
