<?php
/**
 * Which things on a site VitalLens can watch, and what to call them.
 *
 * Posts, pages and every other content type that has a public URL of its own,
 * plus the home page when it is not one of those. The rules live here so the
 * picker, the list column, auto-tracking and the reports cannot disagree.
 *
 * @package VitalLens
 */

defined( 'ABSPATH' ) || exit;

/**
 * Content types, URLs and titles.
 */
class VitalLens_Content {

	/**
	 * The post id that stands for the home page.
	 *
	 * Only needed when the front page lists posts: a static front page is an
	 * ordinary page with an id of its own.
	 */
	const HOME = 0;

	/**
	 * The two devices PageSpeed measures.
	 *
	 * @return string[]
	 */
	public static function devices() {
		return array( 'mobile', 'desktop' );
	}

	/**
	 * A device as a word.
	 *
	 * @param string $strategy 'mobile' or 'desktop'.
	 * @return string
	 */
	public static function device_label( $strategy ) {
		return 'desktop' === $strategy ? __( 'Desktop', 'vitallens' ) : __( 'Mobile', 'vitallens' );
	}

	/**
	 * Every content type whose entries have a public URL, keyed by slug.
	 *
	 * is_post_type_viewable() is the test, not the "public" flag: a type can
	 * be public in the admin and have nothing a visitor could open.
	 *
	 * @return array<string, string> Slug to singular label.
	 */
	public static function viewable_types() {
		// Page-builder building blocks. They are "viewable" so the builder can
		// preview them, but no visitor ever opens one.
		$skip = array( 'attachment', 'elementor_library', 'elementor-hf', 'fl-builder-template', 'et_pb_layout', 'ct_template', 'brizy_template' );
		$out  = array();

		foreach ( get_post_types( array(), 'objects' ) as $slug => $type ) {
			if ( in_array( $slug, $skip, true ) || ! is_post_type_viewable( $type ) ) {
				continue;
			}
			$out[ $slug ] = $type->labels->singular_name;
		}

		/**
		 * Filters the content types VitalLens offers to monitor.
		 *
		 * @param array<string, string> $out Slug to label.
		 */
		return (array) apply_filters( 'vitallens_post_types', $out );
	}

	/**
	 * The types the site owner has chosen to cover.
	 *
	 * Nothing chosen means everything, including types registered later.
	 *
	 * @return array<string, string>
	 */
	public static function monitored_types() {
		$all    = self::viewable_types();
		$chosen = (array) VitalLens_Settings::get( 'post_types', array() );
		if ( ! $chosen ) {
			return $all;
		}
		$picked = array_intersect_key( $all, array_flip( $chosen ) );
		return $picked ? $picked : $all;
	}

	/**
	 * Whether the home page is something separate from any post or page.
	 *
	 * @return bool
	 */
	public static function home_is_separate() {
		return 'posts' === get_option( 'show_on_front' );
	}

	/**
	 * The public URL of a tracked item.
	 *
	 * @param int $post_id Post id, or HOME.
	 * @return string Empty when there is none.
	 */
	public static function url_for( $post_id ) {
		if ( self::HOME === (int) $post_id ) {
			return home_url( '/' );
		}
		$url = get_permalink( (int) $post_id );
		return $url ? $url : '';
	}

	/**
	 * A plain-text name for a tracked item.
	 *
	 * Decoded here because it goes into email subjects and CSV cells as well
	 * as HTML; every HTML caller escapes it.
	 *
	 * @param int    $post_id Post id, or HOME.
	 * @param string $url     Stored URL, used when there is no title.
	 * @return string
	 */
	public static function title_for( $post_id, $url = '' ) {
		if ( self::HOME === (int) $post_id ) {
			return __( 'Home page', 'vitallens' );
		}
		$title = get_the_title( (int) $post_id );
		if ( '' !== $title ) {
			return html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES, 'UTF-8' );
		}
		$path = wp_parse_url( (string) $url, PHP_URL_PATH );
		return $path ? $path : (string) $url;
	}

	/**
	 * Whether something may be tracked right now.
	 *
	 * @param int $post_id Post id, or HOME.
	 * @return bool
	 */
	public static function is_trackable( $post_id ) {
		if ( self::HOME === (int) $post_id ) {
			return true;
		}
		$post = get_post( (int) $post_id );
		if ( ! $post || 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
			return false;
		}
		return array_key_exists( $post->post_type, self::viewable_types() );
	}
}
