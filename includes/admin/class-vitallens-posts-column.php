<?php
/**
 * The column on the Posts and Pages lists.
 *
 * Two linked circles and nothing else: a filled disc for what real visitors
 * measured, a ring for the lab test. Shape as well as colour, so the pair
 * survives a narrow column and reads for anyone who finds green and amber
 * hard to tell apart. Hovering either shows the latest numbers.
 *
 * @package VitalLens
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds and renders the Core Web Vitals column.
 */
class VitalLens_Posts_Column {

	/**
	 * Cached rows for the posts on screen, so the column never queries per row.
	 *
	 * @var array<int, array<string, object>>|null
	 */
	private static $cache = null;

	/**
	 * Register the column on every public post type.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Hook the column onto each list table.
	 *
	 * @return void
	 */
	public static function register() {
		if ( ! current_user_can( VitalLens_Admin::CAPABILITY ) ) {
			return;
		}
		foreach ( array_keys( VitalLens_Content::monitored_types() ) as $type ) {
			add_filter( "manage_{$type}_posts_columns", array( __CLASS__, 'add_column' ) );
			add_action( "manage_{$type}_posts_custom_column", array( __CLASS__, 'render' ), 10, 2 );
		}
		add_action( 'pre_get_posts', array( __CLASS__, 'prime' ) );
	}

	/**
	 * Add the header.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public static function add_column( $columns ) {
		// Before Date, which is conventionally last and the least urgent.
		$out = array();
		foreach ( $columns as $key => $label ) {
			if ( 'date' === $key ) {
				$out['vitallens'] = __( 'Vitals', 'vitallens' );
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out['vitallens'] ) ) {
			$out['vitallens'] = __( 'Vitals', 'vitallens' );
		}
		return $out;
	}

	/**
	 * Load every row's data in one query before the table renders.
	 *
	 * @param WP_Query $query The main admin query.
	 * @return void
	 */
	public static function prime( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}
		// Reset so a second list table on the same request does not reuse
		// the first one's rows.
		self::$cache = null;
	}

	/**
	 * Render one cell.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post id.
	 * @return void
	 */
	public static function render( $column, $post_id ) {
		if ( 'vitallens' !== $column ) {
			return;
		}

		$rows = self::rows_for_screen();
		$post = isset( $rows[ (int) $post_id ] ) ? $rows[ (int) $post_id ] : null;

		if ( ! $post ) {
			// Real text rather than a title attribute: screen readers treat
			// title on a span as optional, so "not tracked" would simply not
			// be announced and the cell would read as empty.
			echo '<span class="vl-col vl-col--off">';
			echo wp_kses_post( VitalLens_View::dot( VitalLens_Thresholds::UNKNOWN, true, 13 ) );
			echo wp_kses_post( VitalLens_View::dot( VitalLens_Thresholds::UNKNOWN, false, 13 ) );
			echo '<span class="screen-reader-text">' . esc_html__( 'Not tracked', 'vitallens' ) . '</span>';
			echo '</span>';
			if ( VitalLens_Content::is_trackable( $post_id ) ) {
				printf(
					'<button type="button" class="button-link vl-col__track" data-vl-track data-post="%1$d" data-device="all" data-on="1" data-vl-column aria-label="%2$s">%3$s</button>',
					(int) $post_id,
					/* translators: %s: post title. */
					esc_attr( sprintf( __( 'Track %s', 'vitallens' ), VitalLens_Content::title_for( $post_id ) ) ),
					esc_html__( 'Track', 'vitallens' )
				);
			}
			return;
		}

		echo '<span class="vl-col">';
		self::dot_link( $post_id, $post, true );
		self::dot_link( $post_id, $post, false );
		echo '</span>';
	}

	/**
	 * One circle: a link to the report, with each device's numbers on hover.
	 *
	 * The colour is the worst of the devices tracked. Showing mobile alone
	 * meant a page failing only on desktop wore a green dot.
	 *
	 * @param int   $post_id Post id.
	 * @param array $devices Tracked rows keyed by device.
	 * @param bool  $field   True for the field disc, false for the lab ring.
	 * @return void
	 */
	private static function dot_link( $post_id, $devices, $field ) {
		$rank    = array(
			VitalLens_Thresholds::UNKNOWN => 0,
			VitalLens_Thresholds::GOOD    => 1,
			VitalLens_Thresholds::NEEDS   => 2,
			VitalLens_Thresholds::POOR    => 3,
		);
		$worst   = VitalLens_Thresholds::UNKNOWN;
		$spoken  = array();
		$card    = '';
		$open    = '';
		$checked = false;

		foreach ( VitalLens_Content::devices() as $device ) {
			if ( empty( $devices[ $device ] ) ) {
				continue;
			}
			$row     = $devices[ $device ];
			$label   = VitalLens_Content::device_label( $device );
			$has     = ! empty( $row->field_source );
			$checked = $checked || $has;

			if ( $field ) {
				$none    = ( ! $has || VitalLens_PSI_Client::FIELD_NONE === $row->field_source );
				$metrics = array(
					'LCP' => isset( $row->f_lcp ) ? $row->f_lcp : null,
					'INP' => isset( $row->f_inp ) ? $row->f_inp : null,
					'CLS' => isset( $row->f_cls ) ? $row->f_cls : null,
				);
				$note    = $none
					? __( 'No real-user data', 'vitallens' )
					: ( VitalLens_PSI_Client::FIELD_ORIGIN === $row->field_source ? __( 'whole site', 'vitallens' ) : '' );
			} else {
				$none    = ! $has;
				$metrics = array(
					'LCP' => isset( $row->l_lcp ) ? $row->l_lcp : null,
					'TBT' => isset( $row->l_tbt ) ? $row->l_tbt : null,
					'CLS' => isset( $row->l_cls ) ? $row->l_cls : null,
				);
				$note    = $none ? __( 'Not checked yet', 'vitallens' ) : '';
			}

			$verdict = $none ? VitalLens_Thresholds::UNKNOWN : self::worst( $metrics );
			if ( $rank[ $verdict ] >= $rank[ $worst ] && ! $none ) {
				$worst = $verdict;
				$open  = $device;
			}

			$card .= '<span class="vl-tip__device">' . esc_html( $label . ( $note ? ' · ' . $note : '' ) ) . '</span>';
			$parts = array();
			if ( ! $none ) {
				if ( ! $field && null !== $row->score ) {
					$card .= '<span class="vl-tip__row"><span>' . esc_html__( 'Score', 'vitallens' ) . '</span><strong>' . esc_html( (int) $row->score ) . '</strong></span>';
				}
				foreach ( $metrics as $metric => $value ) {
					$colors = VitalLens_Thresholds::verdict_colors( VitalLens_Thresholds::verdict( $metric, $value ) );
					$card  .= '<span class="vl-tip__row"><span>' . esc_html( $metric ) . '</span>';
					$card  .= '<strong style="color:' . esc_attr( null === $value ? '#8d90a1' : $colors['fill'] ) . '">';
					$card  .= esc_html( VitalLens_Thresholds::format( $metric, $value ) );
					$card  .= '</strong></span>';
					if ( null !== $value ) {
						$parts[] = $metric . ' ' . VitalLens_Thresholds::format( $metric, $value );
					}
				}
			}
			$spoken[] = $label . ': ' . ( $none ? $note : VitalLens_Thresholds::verdict_label( $verdict ) . ', ' . implode( ', ', $parts ) );
		}

		$source = $field ? __( 'Real-user data', 'vitallens' ) : __( 'Lab test', 'vitallens' );
		$aria   = sprintf(
			/* translators: 1: data source, 2: per-device results. */
			__( '%1$s. %2$s. Open the report.', 'vitallens' ),
			$source,
			implode( '. ', $spoken )
		);

		echo '<a class="vl-dot" href="' . esc_url( VitalLens_View::detail_url( $post_id, $open ) ) . '" aria-label="' . esc_attr( $aria ) . '">';
		echo wp_kses_post( VitalLens_View::dot( $worst, $field, 13 ) );
		echo '<span class="vl-tip" role="tooltip"><span class="vl-tip__card">';
		echo '<span class="vl-tip__head">' . esc_html( $field ? __( 'Real visitors · 28 days', 'vitallens' ) : __( 'Lab · Lighthouse', 'vitallens' ) ) . '</span>';
		echo wp_kses_post( $card );
		echo '<span class="vl-tip__foot">' . esc_html( $checked ? __( 'Open report & history', 'vitallens' ) : __( 'Not checked yet', 'vitallens' ) ) . '</span>';
		echo '</span></span></a>';
	}

	/**
	 * The worst verdict across a set of metrics.
	 *
	 * @param array<string, float|null> $metrics Values keyed by metric.
	 * @return string
	 */
	private static function worst( $metrics ) {
		$rank  = array(
			VitalLens_Thresholds::UNKNOWN => 0,
			VitalLens_Thresholds::GOOD    => 1,
			VitalLens_Thresholds::NEEDS   => 2,
			VitalLens_Thresholds::POOR    => 3,
		);
		$worst = VitalLens_Thresholds::UNKNOWN;
		foreach ( $metrics as $metric => $value ) {
			if ( null === $value ) {
				continue;
			}
			$verdict = VitalLens_Thresholds::verdict( $metric, $value );
			if ( $rank[ $verdict ] > $rank[ $worst ] ) {
				$worst = $verdict;
			}
		}
		return $worst;
	}

	/**
	 * Every tracked row for the posts currently listed, fetched once.
	 *
	 * @return array<int, array<string, object>>
	 */
	private static function rows_for_screen() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}

		global $wp_query;
		$ids = array();
		if ( isset( $wp_query->posts ) && is_array( $wp_query->posts ) ) {
			foreach ( $wp_query->posts as $post ) {
				$ids[] = is_object( $post ) ? (int) $post->ID : (int) $post;
			}
		}

		self::$cache = $ids ? VitalLens_Store::latest_for_posts( $ids ) : array();
		return self::$cache;
	}
}
