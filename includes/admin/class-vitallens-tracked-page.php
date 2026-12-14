<?php
/**
 * Choosing what gets checked: one row per URL, one cell per device.
 *
 * @package VitalLens
 */

defined( 'ABSPATH' ) || exit;

/**
 * The tracked-pages picker.
 */
class VitalLens_Tracked_Page {

	const PER_PAGE = 20;

	/**
	 * Render.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( VitalLens_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'vitallens' ) );
		}
		VitalLens_Admin::open_screen( 'tracked' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		self::content( self::args( wp_unslash( $_GET ) ) );
		VitalLens_Admin::close_screen();
	}

	/**
	 * The list filters, cleaned.
	 *
	 * @param array $source Query arguments.
	 * @return array{view: string, type: string, search: string, paged: int}
	 */
	public static function args( $source ) {
		$source = array_filter( (array) $source, 'is_scalar' );
		$view = isset( $source['view'] ) ? sanitize_key( (string) $source['view'] ) : 'all';
		$type = isset( $source['vitallens_type'] ) ? sanitize_key( (string) $source['vitallens_type'] ) : 'any';

		return array(
			'view'   => in_array( $view, array( 'all', 'tracked', 'untracked', 'failing' ), true ) ? $view : 'all',
			'type'   => array_key_exists( $type, VitalLens_Content::monitored_types() ) ? $type : 'any',
			'search' => isset( $source['vitallens_s'] ) ? sanitize_text_field( (string) $source['vitallens_s'] ) : '',
			'paged'  => isset( $source['paged'] ) ? max( 1, (int) $source['paged'] ) : 1,
		);
	}

	/**
	 * A link to this screen with the given filters.
	 *
	 * Built explicitly rather than from the current request, which during an
	 * AJAX refresh is admin-ajax.php.
	 *
	 * @param array $args Filters.
	 * @return string
	 */
	private static function url( $args ) {
		$query = array( 'page' => VitalLens_Admin::SLUG . '-tracked' );
		if ( 'all' !== $args['view'] ) {
			$query['view'] = $args['view'];
		}
		if ( 'any' !== $args['type'] ) {
			$query['vitallens_type'] = $args['type'];
		}
		if ( '' !== $args['search'] ) {
			$query['vitallens_s'] = rawurlencode( $args['search'] );
		}
		if ( ! empty( $args['paged'] ) && $args['paged'] > 1 ) {
			$query['paged'] = $args['paged'];
		}
		return add_query_arg( $query, admin_url( 'admin.php' ) );
	}

	/**
	 * The screen body.
	 *
	 * @param array $args From args().
	 * @return void
	 */
	public static function content( $args ) {
		$rows    = VitalLens_Store::latest_for_all();
		$tracked = self::tracked_map( $rows );
		$failing = self::failing_ids( $rows );
		$query   = self::query( $args, $tracked, $failing );
		$home    = self::show_home( $args, $tracked, $failing );
		$ids     = array_values( array_unique( array_map( 'intval', wp_list_pluck( $query->posts, 'ID' ) ) ) );
		if ( $home ) {
			array_unshift( $ids, VitalLens_Content::HOME );
		}
		?>
		<h1 class="vl-title"><?php esc_html_e( 'Tracked pages', 'vitallens' ); ?></h1>
		<p class="vl-lede"><?php esc_html_e( 'Pick what gets checked, on mobile, desktop or both. Each costs one API call every time it is checked.', 'vitallens' ); ?></p>

		<?php
		if ( ! VitalLens_Settings::has_key() ) {
			printf(
				'<div class="vl-notice vl-notice--info" role="status"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html__( 'Nothing is measured until your API key is added. You can choose pages now.', 'vitallens' ),
				esc_url( admin_url( 'admin.php?page=' . VitalLens_Admin::SLUG ) ),
				esc_html__( 'Add the key', 'vitallens' )
			);
		}
		self::render_backlog( self::never_checked( $rows ) );
		self::render_capacity( count( $rows ) );
		self::render_cost( $rows, $tracked );
		self::render_views( $args, $tracked, $failing );
		self::render_filters( $args );
		?>

		<div class="vl-card vl-card--flush">
			<div class="vl-bulk" data-vl-bulk-bar>
				<span class="vl-muted" data-vl-bulk-count></span>
				<button type="button" class="vl-btn vl-btn--ghost vl-btn--sm" data-vl-bulk="mobile" data-on="1" disabled><?php esc_html_e( 'Track on mobile', 'vitallens' ); ?></button>
				<button type="button" class="vl-btn vl-btn--ghost vl-btn--sm" data-vl-bulk="desktop" data-on="1" disabled><?php esc_html_e( 'Track on desktop', 'vitallens' ); ?></button>
				<button type="button" class="vl-btn vl-btn--ghost vl-btn--sm" data-vl-bulk="all" data-on="0" disabled><?php esc_html_e( 'Stop tracking', 'vitallens' ); ?></button>
			</div>
			<div class="vl-scroll">
			<table class="vl-table vl-table--pages">
				<thead>
					<tr>
						<th scope="col" class="vl-table__check"><input type="checkbox" data-vl-check-all aria-label="<?php esc_attr_e( 'Select every page on this screen', 'vitallens' ); ?>"></th>
						<th scope="col"><?php esc_html_e( 'Page', 'vitallens' ); ?></th>
						<th scope="col" class="vl-table__device"><?php echo esc_html( VitalLens_Content::device_label( 'mobile' ) ); ?></th>
						<th scope="col" class="vl-table__device"><?php echo esc_html( VitalLens_Content::device_label( 'desktop' ) ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( ! $ids ) : ?>
					<tr><td colspan="4" class="vl-empty vl-empty--pad"><?php esc_html_e( 'Nothing matches that filter.', 'vitallens' ); ?></td></tr>
				<?php endif; ?>
				<?php
				foreach ( $ids as $post_id ) {
					self::render_row( $post_id, isset( $tracked[ $post_id ] ) ? $tracked[ $post_id ] : array() );
				}
				?>
				</tbody>
			</table>
			</div>
		</div>

		<div class="vl-table-foot">
			<span class="vl-muted">
				<?php
				printf(
					/* translators: 1: rows shown, 2: rows found, 3: pages tracked. */
					esc_html__( 'Showing %1$d of %2$d · %3$d tracked', 'vitallens' ),
					count( $ids ),
					(int) $query->found_posts + ( $home ? 1 : 0 ),
					count( $tracked )
				);
				?>
			</span>
			<?php self::render_pagination( $query, $args ); ?>
		</div>

		<p class="vl-help vl-help--wide">
			<strong><?php esc_html_e( 'Why some rows say “lab only”.', 'vitallens' ); ?></strong>
			<?php esc_html_e( 'Google publishes real-user measurements only for URLs with enough traffic. Those pages are still checked, but what comes back is a simulated load rather than what your visitors experienced — so VitalLens labels which is which instead of mixing them into one number.', 'vitallens' ); ?>
		</p>
		<?php
	}

	/**
	 * Tracked rows keyed by post id, then device.
	 *
	 * @param array $rows Rows from VitalLens_Store::latest_for_all().
	 * @return array<int, array<string, object>>
	 */
	private static function tracked_map( $rows ) {
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row->post_id ][ $row->strategy ] = $row;
		}
		return $out;
	}

	/**
	 * Posts failing on at least one device.
	 *
	 * @param array $rows Latest rows.
	 * @return int[]
	 */
	private static function failing_ids( $rows ) {
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! empty( $row->check_id ) && VitalLens_Thresholds::judge( $row )['failing'] ) {
				$out[ (int) $row->post_id ] = (int) $row->post_id;
			}
		}
		return array_values( $out );
	}

	/**
	 * Build the post list.
	 *
	 * @param array $args    Filters.
	 * @param array $tracked Tracked map.
	 * @param int[] $failing Failing post ids.
	 * @return WP_Query
	 */
	private static function query( $args, $tracked, $failing ) {
		$types = array_keys( VitalLens_Content::monitored_types() );
		$query = array(
			'post_type'           => ( 'any' === $args['type'] ) ? $types : $args['type'],
			'post_status'         => array( 'publish' ),
			'has_password'        => false,
			'posts_per_page'      => self::PER_PAGE,
			'paged'               => $args['paged'],
			// The id breaks ties: two posts with one title could otherwise
			// show up on two pages of the list and hide another.
			'orderby'             => array(
				'title' => 'ASC',
				'ID'    => 'ASC',
			),
			'ignore_sticky_posts' => true,
			'no_found_rows'       => false,
		);
		if ( '' !== $args['search'] ) {
			$query['s'] = $args['search'];
		}

		$ids = array_values( array_filter( array_keys( $tracked ) ) );
		if ( 'tracked' === $args['view'] ) {
			$query['post__in'] = $ids ? $ids : array( 0 );
		} elseif ( 'untracked' === $args['view'] && $ids ) {
			$query['post__not_in'] = $ids; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
		} elseif ( 'failing' === $args['view'] ) {
			$bad               = array_values( array_filter( $failing ) );
			$query['post__in'] = $bad ? $bad : array( 0 );
		}

		return new WP_Query( $query );
	}

	/**
	 * Whether the home page belongs on this view.
	 *
	 * @param array $args    Filters.
	 * @param array $tracked Tracked map.
	 * @param int[] $failing Failing ids.
	 * @return bool
	 */
	private static function show_home( $args, $tracked, $failing ) {
		$exists = VitalLens_Content::home_is_separate() || isset( $tracked[ VitalLens_Content::HOME ] );
		if ( ! $exists || $args['paged'] > 1 || 'any' !== $args['type'] || '' !== $args['search'] ) {
			return false;
		}
		$is_tracked = isset( $tracked[ VitalLens_Content::HOME ] );
		if ( 'tracked' === $args['view'] ) {
			return $is_tracked;
		}
		if ( 'untracked' === $args['view'] ) {
			return ! $is_tracked;
		}
		if ( 'failing' === $args['view'] ) {
			return in_array( VitalLens_Content::HOME, $failing, true );
		}
		return true;
	}

	/**
	 * One page, both devices.
	 *
	 * @param int   $post_id Post id, or 0 for the home page.
	 * @param array $devices Tracked rows keyed by device.
	 * @return void
	 */
	private static function render_row( $post_id, $devices ) {
		$url   = VitalLens_Content::url_for( $post_id );
		$title = VitalLens_Content::title_for( $post_id, $url );
		$types = VitalLens_Content::viewable_types();
		$type  = $post_id ? get_post_type( $post_id ) : '';
		?>
		<tr class="<?php echo $devices ? 'is-tracked' : ''; ?>">
			<td class="vl-table__check">
				<input type="checkbox" data-vl-check value="<?php echo esc_attr( $post_id ); ?>"
					aria-label="<?php echo esc_attr( sprintf(
						/* translators: %s: page title. */
						__( 'Select %s', 'vitallens' ),
						$title
					) ); ?>">
			</td>
			<td>
				<?php if ( $devices ) : ?>
					<a class="vl-table__title" href="<?php echo esc_url( VitalLens_View::detail_url( $post_id ) ); ?>"><?php echo esc_html( $title ); ?></a>
				<?php else : ?>
					<span class="vl-table__title"><?php echo esc_html( $title ); ?></span>
				<?php endif; ?>
				<span class="vl-table__sub">
					<?php
					echo esc_html( (string) wp_parse_url( $url, PHP_URL_PATH ) );
					if ( $type && 'post' !== $type && 'page' !== $type ) {
						echo ' · ' . esc_html( isset( $types[ $type ] ) ? $types[ $type ] : $type );
					}
					?>
				</span>
			</td>
			<?php foreach ( VitalLens_Content::devices() as $device ) : ?>
				<td class="vl-table__device" data-label="<?php echo esc_attr( VitalLens_Content::device_label( $device ) ); ?>">
					<?php self::render_device( $post_id, $device, isset( $devices[ $device ] ) ? $devices[ $device ] : null, $title ); ?>
				</td>
			<?php endforeach; ?>
		</tr>
		<?php
	}

	/**
	 * What one device cell says, and the one thing you can do to it.
	 *
	 * @param int         $post_id Post id.
	 * @param string      $device  Device.
	 * @param object|null $row     Tracked row with its newest check, if tracked.
	 * @param string      $title   Page title.
	 * @return void
	 */
	private static function render_device( $post_id, $device, $row, $title ) {
		$label = VitalLens_Content::device_label( $device );
		echo '<div class="vl-device">';

		if ( ! $row ) {
			echo '<span class="vl-muted">' . esc_html__( 'Not tracked', 'vitallens' ) . '</span>';
			printf(
				'<button type="button" class="vl-btn vl-btn--link" data-vl-track data-post="%1$d" data-device="%2$s" data-on="1" aria-label="%3$s">%4$s</button>',
				(int) $post_id,
				esc_attr( $device ),
				/* translators: 1: page title, 2: device. */
				esc_attr( sprintf( __( 'Track %1$s on %2$s', 'vitallens' ), $title, $label ) ),
				esc_html__( '+ Track', 'vitallens' )
			);
			echo '</div>';
			return;
		}

		if ( ! empty( $row->check_id ) ) {
			$judged = VitalLens_Thresholds::judge( $row );
			echo wp_kses_post( VitalLens_View::verdict_badge( $judged ) );
			if ( null !== $row->score ) {
				echo '<span class="vl-score" title="' . esc_attr__( 'Lighthouse score', 'vitallens' ) . '">' . esc_html( (int) $row->score ) . '</span>';
			}
			echo '<span class="vl-device__when">' . esc_html( self::ago( $row->checked_at ) );
			if ( $judged['lab'] ) {
				echo ' · ' . esc_html__( 'lab only', 'vitallens' );
			}
			echo '</span>';
		} elseif ( $row->last_checked_at ) {
			echo '<span class="vl-badge vl-badge--warn">' . esc_html__( 'Check failed', 'vitallens' ) . '</span>';
			echo '<span class="vl-device__when">' . esc_html( self::ago( $row->last_checked_at ) ) . '</span>';
		} else {
			echo '<span class="vl-badge vl-badge--muted">' . esc_html__( 'Waiting', 'vitallens' ) . '</span>';
		}

		printf(
			'<button type="button" class="vl-btn vl-btn--link vl-btn--quiet" data-vl-track data-post="%1$d" data-device="%2$s" data-on="0" aria-label="%3$s">%4$s</button>',
			(int) $post_id,
			esc_attr( $device ),
			/* translators: 1: page title, 2: device. */
			esc_attr( sprintf( __( 'Stop tracking %1$s on %2$s', 'vitallens' ), $title, $label ) ),
			esc_html__( 'Stop', 'vitallens' )
		);
		echo '</div>';
	}

	/**
	 * "5 minutes ago" for a stored UTC time.
	 *
	 * @param string $mysql_utc Datetime.
	 * @return string
	 */
	private static function ago( $mysql_utc ) {
		/* translators: %s: human-readable duration. */
		return sprintf( __( '%s ago', 'vitallens' ), human_time_diff( strtotime( $mysql_utc . ' UTC' ), time() ) );
	}

	/**
	 * All, tracked, not tracked, failing.
	 *
	 * @param array $args    Filters.
	 * @param array $tracked Tracked map.
	 * @param int[] $failing Failing ids.
	 * @return void
	 */
	private static function render_views( $args, $tracked, $failing ) {
		$views = array(
			'all'       => array( __( 'All content', 'vitallens' ), null ),
			'tracked'   => array( __( 'Tracked', 'vitallens' ), count( $tracked ) ),
			'untracked' => array( __( 'Not tracked', 'vitallens' ), null ),
			'failing'   => array( __( 'Failing', 'vitallens' ), count( $failing ) ),
		);
		echo '<nav class="vl-seg vl-seg--views" data-vl-nav-area aria-label="' . esc_attr__( 'Show', 'vitallens' ) . '">';
		foreach ( $views as $key => $view ) {
			$on  = $args['view'] === $key;
			$url = self::url( array_merge( $args, array( 'view' => $key, 'paged' => 1 ) ) );
			echo '<a class="vl-seg__item' . ( $on ? ' is-on' : '' ) . '" href="' . esc_url( $url ) . '"' . ( $on ? ' aria-current="true"' : '' ) . '>' . esc_html( $view[0] );
			if ( null !== $view[1] ) {
				echo ' <span class="vl-seg__count">' . esc_html( number_format_i18n( $view[1] ) ) . '</span>';
			}
			echo '</a>';
		}
		echo '</nav>';
	}

	/**
	 * Type and search.
	 *
	 * @param array $args Filters.
	 * @return void
	 */
	private static function render_filters( $args ) {
		?>
		<form method="get" class="vl-filters" data-vl-filter>
			<input type="hidden" name="page" value="<?php echo esc_attr( VitalLens_Admin::SLUG . '-tracked' ); ?>">
			<?php if ( 'all' !== $args['view'] ) : ?>
				<input type="hidden" name="view" value="<?php echo esc_attr( $args['view'] ); ?>">
			<?php endif; ?>
			<label class="vl-filters__item">
				<span><?php esc_html_e( 'Type', 'vitallens' ); ?></span>
				<select name="vitallens_type" class="vl-input" data-vl-autosubmit>
					<option value="any"><?php esc_html_e( 'All types', 'vitallens' ); ?></option>
					<?php foreach ( VitalLens_Content::monitored_types() as $slug => $label ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $slug, $args['type'] ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label class="vl-filters__item vl-filters__item--grow">
				<span><?php esc_html_e( 'Search', 'vitallens' ); ?></span>
				<input type="search" name="vitallens_s" class="vl-input" value="<?php echo esc_attr( $args['search'] ); ?>" placeholder="<?php esc_attr_e( 'Title', 'vitallens' ); ?>">
			</label>
			<button type="submit" class="vl-btn vl-btn--ghost"><?php esc_html_e( 'Filter', 'vitallens' ); ?></button>
		</form>
		<?php
	}

	/**
	 * Pages that are being watched but have no reading yet.
	 *
	 * @param array $rows Rows from VitalLens_Store::latest_for_all().
	 * @return int
	 */
	private static function never_checked( $rows ) {
		$pages   = array();
		$checked = array();

		foreach ( $rows as $row ) {
			$id            = (int) $row->post_id;
			$pages[ $id ]  = true;
			if ( ! empty( $row->check_id ) ) {
				$checked[ $id ] = true;
			}
		}

		return count( array_diff_key( $pages, $checked ) );
	}

	/**
	 * Say out loud that a backlog is a backlog.
	 *
	 * A sweep takes a few pages at a time on purpose -- PSI answers in ten to
	 * thirty seconds, so forty pages in one request is a timeout. The cost of
	 * that choice is that someone who tracks thirty pages and looks straight
	 * away sees five with data and twenty-five blank, which is indis-
	 * tinguishable from a plugin that only tracks five. So it is stated.
	 *
	 * @param int $never Pages with no check yet.
	 * @return void
	 */
	private static function render_backlog( $never ) {
		if ( $never < 1 || ! VitalLens_Settings::has_key() ) {
			return;
		}
		?>
		<div class="vl-notice vl-notice--info" role="status">
			<p>
				<?php
				printf(
					/* translators: 1: number of pages waiting, 2: checks per run. */
					esc_html( _n(
						'%1$d tracked page has not been checked yet. The schedule takes %2$d checks at a time; open the dashboard and use Run checks now to do them all straight away.',
						'%1$d tracked pages have not been checked yet. The schedule takes %2$d checks at a time; open the dashboard and use Run checks now to do them all straight away.',
						$never,
						'vitallens'
					) ),
					(int) $never,
					(int) VitalLens_Settings::get( 'batch_size', 5 )
				);
				?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . VitalLens_Admin::SLUG ) ); ?>"><?php esc_html_e( 'Go to the dashboard', 'vitallens' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Warn when the schedule cannot get round everything in one interval.
	 *
	 * @param int $calls Active rows, each one a check.
	 * @return void
	 */
	private static function render_capacity( $calls ) {
		$interval = max( 1, (int) VitalLens_Settings::get( 'interval_hours', 24 ) );
		$capacity = max( 1, (int) VitalLens_Settings::get( 'batch_size', 5 ) ) * 4 * $interval;
		if ( $calls <= $capacity ) {
			return;
		}
		?>
		<div class="vl-notice vl-notice--bad" role="status">
			<p>
				<?php
				printf(
					/* translators: 1: checks needed, 2: hours, 3: checks the schedule can do. */
					esc_html__( 'Your selection needs %1$d checks every %2$d hours, but the schedule can do at most %3$d in that time, so some results will be older than you asked. Raise Checks per run, or track less.', 'vitallens' ),
					(int) $calls,
					(int) $interval,
					(int) $capacity
				);
				?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . VitalLens_Admin::SLUG . '-settings#vl-schedule' ) ); ?>"><?php esc_html_e( 'Change the schedule', 'vitallens' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * What the current selection costs.
	 *
	 * @param array $rows    Latest rows, one per call.
	 * @param array $tracked Tracked map, one entry per page.
	 * @return void
	 */
	private static function render_cost( $rows, $tracked ) {
		$pages     = count( $tracked );
		$per_run   = count( $rows );
		$interval  = max( 1, (int) VitalLens_Settings::get( 'interval_hours', 24 ) );
		$per_day   = $per_run * ( 24 / $interval );
		$per_month = (int) round( $per_day * 30 );
		$share     = ( $per_day / VitalLens_Settings::DAILY_ALLOWANCE ) * 100;

		$cells = array(
			array( __( 'Pages tracked', 'vitallens' ), number_format_i18n( $pages ), '' ),
			array( __( 'Calls per full pass', 'vitallens' ), number_format_i18n( $per_run ), '' ),
			array( __( 'Per month', 'vitallens' ), number_format_i18n( $per_month ), '' ),
			array( __( 'Of your allowance', 'vitallens' ), number_format_i18n( $share, 1 ) . '%', 'vl-cost__v--good' ),
		);
		?>
		<div class="vl-cost">
			<?php foreach ( $cells as $cell ) : ?>
				<div>
					<span class="vl-cost__k"><?php echo esc_html( $cell[0] ); ?></span>
					<span class="vl-cost__v <?php echo esc_attr( $cell[2] ); ?>"><?php echo esc_html( $cell[1] ); ?></span>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Pager.
	 *
	 * @param WP_Query $query Query.
	 * @param array    $args  Filters.
	 * @return void
	 */
	private static function render_pagination( $query, $args ) {
		if ( $query->max_num_pages < 2 ) {
			return;
		}
		$base  = self::url( array_merge( $args, array( 'paged' => 1 ) ) );
		$links = paginate_links(
			array(
				'base'      => $base . '%_%',
				'format'    => '&paged=%#%',
				'current'   => $args['paged'],
				'total'     => $query->max_num_pages,
				'prev_text' => '&larr;',
				'next_text' => '&rarr;',
				'add_args'  => false,
			)
		);
		if ( $links ) {
			echo '<nav class="vl-pager tablenav-pages" data-vl-nav-area aria-label="' . esc_attr__( 'Pages of results', 'vitallens' ) . '">' . wp_kses_post( $links ) . '</nav>';
		}
	}
}
