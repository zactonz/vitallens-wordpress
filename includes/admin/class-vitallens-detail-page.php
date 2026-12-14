<?php
/**
 * One page's report: field, lab, history and what the lab run found.
 *
 * @package VitalLens
 */

defined( 'ABSPATH' ) || exit;

/**
 * The per-page detail screen.
 */
class VitalLens_Detail_Page {

	/**
	 * Render.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( VitalLens_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'vitallens' ) );
		}
		VitalLens_Admin::open_screen( 'page' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen selector.
		self::content( self::args( wp_unslash( $_GET ) ) );
		VitalLens_Admin::close_screen();
	}

	/**
	 * Which page and device, cleaned.
	 *
	 * Older links (and emails already sent) name a tracked row instead of a
	 * post, so that still resolves.
	 *
	 * @param array $source Query arguments.
	 * @return array{post: int|null, device: string}
	 */
	public static function args( $source ) {
		$source = array_filter( (array) $source, 'is_scalar' );
		$post   = isset( $source['post'] ) ? absint( $source['post'] ) : null;
		$device = isset( $source['device'] ) ? sanitize_key( (string) $source['device'] ) : '';

		if ( null === $post && ! empty( $source['tracked'] ) ) {
			$row = VitalLens_Store::get_tracked( absint( $source['tracked'] ) );
			if ( $row ) {
				$post   = (int) $row->post_id;
				$device = $device ? $device : $row->strategy;
			}
		}

		return array(
			'post'   => $post,
			'device' => in_array( $device, VitalLens_Content::devices(), true ) ? $device : '',
		);
	}

	/**
	 * The screen body.
	 *
	 * @param array $args From args().
	 * @return void
	 */
	public static function content( $args ) {
		$post_id = $args['post'];
		$rows    = null === $post_id ? array() : VitalLens_Store::rows_for_post( $post_id );
		$exists  = null !== $post_id && ( $rows || VitalLens_Content::is_trackable( $post_id ) );
		?>
		<a class="vl-back" href="<?php echo esc_url( admin_url( 'admin.php?page=' . VitalLens_Admin::SLUG . '-tracked' ) ); ?>">
			&larr; <?php esc_html_e( 'All tracked pages', 'vitallens' ); ?>
		</a>
		<?php
		if ( ! $exists ) {
			echo '<h1 class="vl-title">' . esc_html__( 'Page not found', 'vitallens' ) . '</h1>';
			echo '<p class="vl-empty">' . esc_html__( 'That page is not being tracked.', 'vitallens' ) . '</p>';
			return;
		}

		$url    = VitalLens_Content::url_for( $post_id );
		$url    = $url ? $url : ( $rows ? reset( $rows )->url : '' );
		$title  = VitalLens_Content::title_for( $post_id, $url );
		$latest = array();
		foreach ( VitalLens_Content::devices() as $device ) {
			$latest[ $device ] = isset( $rows[ $device ] ) ? VitalLens_Store::latest_check( (int) $rows[ $device ]->id ) : null;
		}

		// Open on the device asked for, else the first with results.
		$selected = $args['device'];
		if ( ! $selected ) {
			$selected = 'mobile';
			foreach ( VitalLens_Content::devices() as $device ) {
				if ( $latest[ $device ] && ! empty( $rows[ $device ]->active ) ) {
					$selected = $device;
					break;
				}
			}
		}
		$intervals = VitalLens_Settings::intervals();
		$interval  = (int) VitalLens_Settings::get( 'interval_hours', 24 );
		?>
		<div class="vl-head">
			<div>
				<h1 class="vl-title"><?php echo esc_html( $title ); ?></h1>
				<div class="vl-tags">
					<span class="vl-tag"><?php echo esc_html( (string) wp_parse_url( $url, PHP_URL_PATH ) ); ?></span>
					<?php if ( isset( $intervals[ $interval ] ) ) : ?>
						<span class="vl-tag"><?php echo esc_html( $intervals[ $interval ] ); ?></span>
					<?php endif; ?>
				</div>
			</div>
			<div class="vl-head__actions">
				<a class="vl-btn vl-btn--ghost" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'View page', 'vitallens' ); ?>
				</a>
			</div>
		</div>

		<div class="vl-groups">
			<?php
			foreach ( VitalLens_Content::devices() as $device ) {
				self::render_group( $post_id, $device, isset( $rows[ $device ] ) ? $rows[ $device ] : null, $latest[ $device ], $device === $selected, $title );
			}
			?>
		</div>

		<?php
		$label = VitalLens_Content::device_label( $selected );
		?>
		<h2 class="vl-section-title">
			<?php
			/* translators: %s: device name. */
			printf( esc_html__( '%s in detail', 'vitallens' ), esc_html( $label ) );
			?>
		</h2>
		<?php
		$check = $latest[ $selected ];
		if ( ! $check ) {
			$message = isset( $rows[ $selected ] ) && $rows[ $selected ]->active
				? __( 'No check has completed for this device yet. Use Check now above, or wait for the next scheduled run.', 'vitallens' )
				: __( 'This device is not tracked for this page. Track it above to start measuring.', 'vitallens' );
			echo '<p class="vl-empty vl-empty--pad">' . esc_html( $message ) . '</p>';
			return;
		}

		self::render_verdict( $check, $title );
		?>
		<div class="vl-split">
			<?php self::render_field( $check ); ?>
			<?php self::render_lab( $check ); ?>
		</div>
		<?php
		self::render_history( (int) $rows[ $selected ]->id, $check );
		self::render_findings( (int) $check->id );
	}

	/**
	 * One device's summary and actions.
	 *
	 * @param int         $post_id  Post id.
	 * @param string      $device   Device.
	 * @param object|null $row      Tracked row, possibly inactive.
	 * @param object|null $check    Newest check.
	 * @param bool        $selected Whether details below are for this device.
	 * @param string      $title    Page title.
	 * @return void
	 */
	private static function render_group( $post_id, $device, $row, $check, $selected, $title ) {
		$label  = VitalLens_Content::device_label( $device );
		$active = $row && (int) $row->active;
		$select = VitalLens_View::detail_url( $post_id, $device );
		?>
		<section class="vl-card vl-group<?php echo $selected ? ' is-selected' : ''; ?>" aria-label="<?php echo esc_attr( $label ); ?>">
			<div class="vl-group__head">
				<a class="vl-group__name" data-vl-nav data-vl-keep-scroll href="<?php echo esc_url( $select ); ?>"<?php echo $selected ? ' aria-current="true"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php
				if ( ! $active ) {
					echo '<span class="vl-badge vl-badge--muted">' . esc_html__( 'Not tracked', 'vitallens' ) . '</span>';
				} elseif ( $check ) {
					echo wp_kses_post( VitalLens_View::verdict_badge( VitalLens_Thresholds::judge( $check ) ) );
				} elseif ( $row->last_checked_at ) {
					echo '<span class="vl-badge vl-badge--warn">' . esc_html__( 'Check failed', 'vitallens' ) . '</span>';
				} else {
					echo '<span class="vl-badge vl-badge--muted">' . esc_html__( 'Waiting', 'vitallens' ) . '</span>';
				}
				?>
			</div>

			<?php if ( $check ) : ?>
				<?php $judged = VitalLens_Thresholds::judge( $check ); ?>
				<div class="vl-group__figures">
					<?php if ( null !== $check->score ) : ?>
						<span class="vl-group__score"><strong><?php echo esc_html( (int) $check->score ); ?></strong> <?php esc_html_e( 'Lighthouse', 'vitallens' ); ?></span>
					<?php endif; ?>
					<?php
					foreach ( $judged['values'] as $metric => $value ) {
						echo wp_kses_post( VitalLens_View::chip( $metric, $value ) );
					}
					echo wp_kses_post( VitalLens_View::source_badge( $check->field_source ) );
					?>
				</div>
				<p class="vl-group__when">
					<?php
					printf(
						/* translators: %s: human-readable duration. */
						esc_html__( 'Checked %s ago', 'vitallens' ),
						esc_html( human_time_diff( strtotime( $check->checked_at . ' UTC' ), time() ) )
					);
					if ( ! $active ) {
						echo ' · ' . esc_html__( 'history kept', 'vitallens' );
					}
					?>
				</p>
			<?php elseif ( ! $active ) : ?>
				<p class="vl-group__when">
					<?php
					printf(
						/* translators: %s: device name. */
						esc_html__( 'This page is not measured on %s.', 'vitallens' ),
						esc_html( $label )
					);
					?>
				</p>
			<?php endif; ?>

			<div class="vl-group__actions">
				<?php if ( $active ) : ?>
					<button type="button" class="vl-btn vl-btn--primary vl-btn--sm" data-vl-check-one data-tracked="<?php echo esc_attr( (int) $row->id ); ?>"<?php disabled( ! VitalLens_Settings::has_key() ); ?>>
						<?php esc_html_e( 'Check now', 'vitallens' ); ?>
					</button>
					<button type="button" class="vl-btn vl-btn--ghost vl-btn--sm" data-vl-track data-post="<?php echo esc_attr( $post_id ); ?>" data-device="<?php echo esc_attr( $device ); ?>" data-on="0">
						<?php esc_html_e( 'Stop tracking', 'vitallens' ); ?>
					</button>
				<?php else : ?>
					<button type="button" class="vl-btn vl-btn--primary vl-btn--sm" data-vl-track data-post="<?php echo esc_attr( $post_id ); ?>" data-device="<?php echo esc_attr( $device ); ?>" data-on="1"
						aria-label="<?php echo esc_attr( sprintf( /* translators: 1: page title, 2: device. */ __( 'Track %1$s on %2$s', 'vitallens' ), $title, $label ) ); ?>">
						<?php
						/* translators: %s: device name. */
						printf( esc_html__( 'Track on %s', 'vitallens' ), esc_html( $label ) );
						?>
					</button>
				<?php endif; ?>
				<?php if ( $row && $check ) : ?>
					<a class="vl-btn vl-btn--ghost vl-btn--sm" href="<?php echo esc_url( VitalLens_Export::url( 'page', (int) $row->id ) ); ?>">
						<?php esc_html_e( 'Export history', 'vitallens' ); ?>
					</a>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/**
	 * The one-line verdict, said once above the detail.
	 *
	 * @param object $latest Newest check.
	 * @param string $title  Page title.
	 * @return void
	 */
	private static function render_verdict( $latest, $title ) {
		$judged   = VitalLens_Thresholds::judge( $latest );
		$lab_only = $judged['lab'];
		$failing  = $judged['failing'];
		$tightest = $judged['tightest'];

		if ( $failing ) {
			$tone   = 'bad';
			$pill   = __( 'Failing', 'vitallens' );
			$head   = sprintf(
				/* translators: %s: comma-separated metric names. */
				__( '%s outside the “good” range', 'vitallens' ),
				implode( ', ', $failing )
			);
			$detail = $lab_only
				? __( 'Measured by the lab test — Google has no real-user data for this page, so this is one simulated load rather than what visitors felt.', 'vitallens' )
				: __( 'This is what real visitors measured over the last 28 days.', 'vitallens' );
		} elseif ( $tightest && $tightest['headroom'] <= 0.33 ) {
			$tone   = 'warn';
			$pill   = __( 'Watch', 'vitallens' );
			$head   = sprintf(
				/* translators: 1: metric, 2: percentage left. */
				__( 'Passing, but %1$s has only %2$d%% of its margin left', 'vitallens' ),
				$tightest['metric'],
				(int) round( $tightest['headroom'] * 100 )
			);
			$detail = sprintf(
				/* translators: 1: value, 2: limit. */
				__( '%1$s against a %2$s limit. You will be emailed before it crosses, not after.', 'vitallens' ),
				VitalLens_Thresholds::format( $tightest['metric'], $tightest['value'] ),
				VitalLens_Thresholds::format( $tightest['metric'], $tightest['limit'] )
			);
		} else {
			$tone   = 'good';
			$pill   = __( 'Passing', 'vitallens' );
			$head   = sprintf(
				/* translators: %s: page title. */
				__( '%s is passing on every Core Web Vital', 'vitallens' ),
				$title
			);
			$detail = __( 'Nothing is close to a threshold.', 'vitallens' );
		}
		?>
		<div class="vl-banner vl-banner--<?php echo esc_attr( $tone ); ?>">
			<div class="vl-banner__body">
				<span class="vl-pill vl-pill--<?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $pill ); ?></span>
				<h2 class="vl-banner__title"><?php echo esc_html( $head ); ?></h2>
				<p class="vl-banner__detail"><?php echo esc_html( $detail ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * What real visitors measured.
	 *
	 * @param object $latest Newest check.
	 * @return void
	 */
	private static function render_field( $latest ) {
		$none = ( VitalLens_PSI_Client::FIELD_NONE === $latest->field_source );
		?>
		<section class="vl-card vl-card--flush vl-split__main">
			<div class="vl-card__head">
				<h2 class="vl-card__title">
					<?php echo wp_kses_post( VitalLens_View::dot( VitalLens_Thresholds::GOOD, true, 11 ) ); ?>
					<?php esc_html_e( 'What real visitors measured', 'vitallens' ); ?>
				</h2>
				<span class="vl-muted"><?php esc_html_e( 'CrUX · 28-day p75', 'vitallens' ); ?></span>
			</div>

			<?php if ( $none ) : ?>
				<p class="vl-empty vl-empty--pad"><?php echo esc_html( VitalLens_View::source_help( $latest->field_source ) ); ?></p>
			<?php else : ?>
				<?php if ( VitalLens_PSI_Client::FIELD_ORIGIN === $latest->field_source ) : ?>
					<p class="vl-note"><?php echo esc_html( VitalLens_View::source_help( $latest->field_source ) ); ?></p>
				<?php endif; ?>
				<?php foreach ( VitalLens_Thresholds::core_metrics() as $metric ) : ?>
					<?php
					$column = 'f_' . strtolower( $metric );
					if ( ! isset( $latest->$column ) || null === $latest->$column ) {
						continue;
					}
					$value   = (float) $latest->$column;
					$verdict = VitalLens_Thresholds::verdict( $metric, $value );
					$colors  = VitalLens_Thresholds::verdict_colors( $verdict );
					$limit   = VitalLens_Thresholds::good_limit( $metric );
					?>
					<div class="vl-metric">
						<div class="vl-metric__top">
							<span class="vl-metric__name"><?php echo esc_html( VitalLens_Alerts::metric_name( $metric ) ); ?></span>
							<span class="vl-metric__value" style="color:<?php echo esc_attr( $colors['text'] ); ?>">
								<?php echo esc_html( VitalLens_Thresholds::format( $metric, $value ) ); ?>
							</span>
						</div>
						<?php
						echo wp_kses_post( VitalLens_View::track( $metric, $value ) );
						$dist = self::distribution( $latest, $metric );
						if ( $dist ) {
							echo wp_kses_post( VitalLens_View::distribution( $dist ) );
						}
						?>
						<div class="vl-metric__note">
							<?php
							if ( VitalLens_Thresholds::GOOD === $verdict && $limit ) {
								printf(
									/* translators: 1: percentage, 2: limit value. */
									esc_html__( '%1$d%% of the margin to %2$s left', 'vitallens' ),
									(int) round( ( ( $limit - $value ) / $limit ) * 100 ),
									esc_html( VitalLens_Thresholds::format( $metric, $limit ) )
								);
							} else {
								printf(
									/* translators: %s: limit value. */
									esc_html__( 'Over the %s limit', 'vitallens' ),
									esc_html( VitalLens_Thresholds::format( $metric, $limit ) )
								);
							}
							?>
						</div>
					</div>
				<?php endforeach; ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * The stored visitor split for one metric.
	 *
	 * @param object $latest Check.
	 * @param string $metric Metric key.
	 * @return array|null
	 */
	private static function distribution( $latest, $metric ) {
		if ( empty( $latest->dist ) ) {
			return null;
		}
		$dist = json_decode( (string) $latest->dist, true );
		return isset( $dist[ $metric ] ) && is_array( $dist[ $metric ] ) ? $dist[ $metric ] : null;
	}

	/**
	 * The lab run.
	 *
	 * @param object $latest Newest check.
	 * @return void
	 */
	private static function render_lab( $latest ) {
		$rows = array( 'TBT' => 'l_tbt', 'SI' => 'l_si', 'TTFB' => 'l_ttfb', 'FCP' => 'l_fcp' );
		?>
		<section class="vl-card vl-split__side">
			<div class="vl-card__head vl-card__head--plain">
				<h2 class="vl-card__title">
					<?php echo wp_kses_post( VitalLens_View::dot( VitalLens_Thresholds::NEEDS, false, 11 ) ); ?>
					<?php esc_html_e( 'Lab test', 'vitallens' ); ?>
				</h2>
			</div>
			<div class="vl-lab">
				<?php echo wp_kses( VitalLens_View::score_ring( isset( $latest->score ) ? $latest->score : null ), VitalLens_View::svg_allowed() ); ?>
				<p class="vl-lab__note"><?php esc_html_e( 'One simulated load, useful for finding causes — never a measure of what visitors felt.', 'vitallens' ); ?></p>
			</div>
			<?php foreach ( $rows as $metric => $column ) : ?>
				<?php
				if ( ! isset( $latest->$column ) || null === $latest->$column ) {
					continue;
				}
				$value  = (float) $latest->$column;
				$colors = VitalLens_Thresholds::verdict_colors( VitalLens_Thresholds::verdict( $metric, $value ) );
				?>
				<div class="vl-lab__row">
					<span><?php echo esc_html( VitalLens_Alerts::metric_name( $metric ) ); ?></span>
					<strong style="color:<?php echo esc_attr( $colors['text'] ); ?>"><?php echo esc_html( VitalLens_Thresholds::format( $metric, $value ) ); ?></strong>
				</div>
			<?php endforeach; ?>
		</section>
		<?php
	}

	/**
	 * The history chart, for whichever metric is most worth watching.
	 *
	 * @param int    $tracked_id Tracked row id.
	 * @param object $latest     Newest check.
	 * @return void
	 */
	private static function render_history( $tracked_id, $latest ) {
		$lab_only = ( VitalLens_PSI_Client::FIELD_NONE === $latest->field_source );
		$prefix   = $lab_only ? 'l_' : 'f_';
		$metrics  = $lab_only ? array( 'LCP', 'CLS' ) : VitalLens_Thresholds::core_metrics();

		// Chart the metric closest to failing: that is the one whose trend
		// actually decides something.
		$choice = null;
		foreach ( $metrics as $metric ) {
			$column = $prefix . strtolower( $metric );
			if ( ! isset( $latest->$column ) || null === $latest->$column ) {
				continue;
			}
			$limit = VitalLens_Thresholds::good_limit( $metric );
			if ( ! $limit ) {
				continue;
			}
			$ratio = (float) $latest->$column / $limit;
			if ( null === $choice || $ratio > $choice['ratio'] ) {
				$choice = array(
					'metric' => $metric,
					'column' => $column,
					'ratio'  => $ratio,
				);
			}
		}
		if ( ! $choice ) {
			return;
		}

		$rows = VitalLens_Store::history( $tracked_id, $choice['column'], 90 );
		?>
		<section class="vl-card">
			<div class="vl-card__head vl-card__head--plain">
				<h2 class="vl-card__title">
					<?php
					printf(
						/* translators: %s: metric name. */
						esc_html__( '%s, 90 days', 'vitallens' ),
						esc_html( VitalLens_Alerts::metric_name( $choice['metric'] ) )
					);
					?>
				</h2>
				<span class="vl-legend-line">
					<span class="vl-legend-line__dash"></span><?php esc_html_e( 'Fails above here', 'vitallens' ); ?>
				</span>
			</div>
			<p class="vl-card__sub"><?php esc_html_e( 'Built from your own stored checks, so it reaches further back the longer the plugin runs.', 'vitallens' ); ?></p>
			<?php echo wp_kses( VitalLens_View::chart( $rows, $choice['metric'] ), VitalLens_View::svg_allowed() ); ?>
			<?php if ( count( $rows ) > 1 ) : ?>
				<div class="vl-chart-foot">
					<span><?php echo esc_html( self::when( $rows[0]->checked_at ) ); ?></span>
					<span>
						<?php
						$last = end( $rows );
						printf(
							/* translators: 1: "now", 2: value. */
							esc_html__( 'Now · %s', 'vitallens' ),
							esc_html( VitalLens_Thresholds::format( $choice['metric'], $last->value ) )
						);
						?>
					</span>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * What the lab run found.
	 *
	 * @param int $check_id Check id.
	 * @return void
	 */
	private static function render_findings( $check_id ) {
		self::render_diagnoses( $check_id );

		$findings = VitalLens_Store::findings_for( $check_id );
		if ( ! $findings ) {
			return;
		}
		?>
		<section class="vl-card vl-card--flush">
			<div class="vl-card__head">
				<h2 class="vl-card__title"><?php esc_html_e( 'Opportunities', 'vitallens' ); ?></h2>
				<span class="vl-muted"><?php esc_html_e( 'Estimated savings on a lab run', 'vitallens' ); ?></span>
			</div>
			<?php foreach ( $findings as $finding ) : ?>
				<div class="vl-finding">
					<div class="vl-finding__top">
						<strong><?php echo esc_html( $finding->title ); ?></strong>
						<?php if ( $finding->saving_ms > 0 ) : ?>
							<span class="vl-chip" style="color:#92620a;background:#fffbeb;">
								<?php
								printf(
									/* translators: %s: milliseconds. */
									esc_html__( '%s savings', 'vitallens' ),
									esc_html( number_format_i18n( (int) $finding->saving_ms ) . 'ms' )
								);
								?>
							</span>
						<?php endif; ?>
					</div>
					<?php if ( $finding->evidence ) : ?>
						<code class="vl-finding__evidence"><?php echo esc_html( $finding->evidence ); ?></code>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</section>
		<?php
	}

	/**
	 * What is actually causing each metric to be what it is.
	 *
	 * The point of the whole screen. "CLS outside the good range" names the
	 * metric; this names the element that moved, what moved it, and how much
	 * of the score it accounts for -- which is the difference between a
	 * number and something a person can go and fix.
	 *
	 * @param int $check_id Check id.
	 * @return void
	 */
	private static function render_diagnoses( $check_id ) {
		$rows = VitalLens_Store::diagnoses_for( $check_id );
		if ( ! $rows ) {
			return;
		}

		// Grouped by metric, in the order the metrics themselves are read.
		$groups = array();
		foreach ( $rows as $row ) {
			$metric = $row->metric ? $row->metric : '—';
			if ( ! isset( $groups[ $metric ] ) ) {
				$groups[ $metric ] = array();
			}
			$groups[ $metric ][] = $row;
		}

		$order = array( 'CLS', 'LCP', 'INP', 'TBT', 'TTFB' );
		uksort(
			$groups,
			static function ( $a, $b ) use ( $order ) {
				$ai = array_search( $a, $order, true );
				$bi = array_search( $b, $order, true );
				return ( false === $ai ? 99 : $ai ) <=> ( false === $bi ? 99 : $bi );
			}
		);
		?>
		<section class="vl-card vl-card--flush">
			<div class="vl-card__head">
				<h2 class="vl-card__title"><?php esc_html_e( 'What is causing this', 'vitallens' ); ?></h2>
				<span class="vl-muted"><?php esc_html_e( 'From the lab run', 'vitallens' ); ?></span>
			</div>

			<?php foreach ( $groups as $metric => $items ) : ?>
				<?php foreach ( $items as $row ) : ?>
					<div class="vl-cause">
						<div class="vl-cause__head">
							<span class="vl-cause__metric vl-cause__metric--<?php echo esc_attr( strtolower( $metric ) ); ?>"><?php echo esc_html( $metric ); ?></span>
							<span class="vl-cause__what">
								<?php echo esc_html( $row->cause ? $row->cause : $row->title ); ?>
							</span>
							<?php if ( null !== $row->amount && '' !== $row->unit ) : ?>
								<span class="vl-cause__amount"><?php echo esc_html( self::amount( $row->amount, $row->unit ) ); ?></span>
							<?php endif; ?>
						</div>

						<?php if ( $row->label ) : ?>
							<div class="vl-cause__label"><?php echo esc_html( $row->label ); ?></div>
						<?php endif; ?>

						<?php
						/*
						 * Two selectors with no labels read as a repeat. They
						 * are not: the first is the thing that moved, the
						 * second is what pushed it.
						 */
						?>
						<?php if ( $row->selector ) : ?>
							<div class="vl-cause__key">
								<?php
								echo esc_html(
									'CLS' === $row->metric
										? __( 'Element that moved', 'vitallens' )
										: __( 'Element', 'vitallens' )
								);
								?>
							</div>
							<code class="vl-finding__evidence vl-cause__selector"><?php echo esc_html( $row->selector ); ?></code>
						<?php endif; ?>

						<?php if ( $row->evidence && $row->evidence !== $row->selector ) : ?>
							<div class="vl-cause__key">
								<?php
								echo esc_html(
									preg_match( '#^https?://#i', $row->evidence )
										? __( 'Request involved', 'vitallens' )
										: __( 'Blamed on', 'vitallens' )
								);
								?>
							</div>
							<code class="vl-finding__evidence"><?php echo esc_html( $row->evidence ); ?></code>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			<?php endforeach; ?>

			<p class="vl-note vl-note--foot">
				<?php esc_html_e( 'Selectors come from one simulated load, so a page that renders differently for logged-in visitors may shift somewhere else for them.', 'vitallens' ); ?>
			</p>
		</section>
		<?php
	}

	/**
	 * A diagnosis amount in the unit it was measured in.
	 *
	 * @param float  $amount Raw value.
	 * @param string $unit   'cls', 'ms' or 'bytes'.
	 * @return string
	 */
	private static function amount( $amount, $unit ) {
		$amount = (float) $amount;

		if ( 'cls' === $unit ) {
			return number_format_i18n( $amount, 3 ) . ' ' . __( 'CLS', 'vitallens' );
		}
		if ( 'bytes' === $unit ) {
			return size_format( $amount );
		}
		if ( $amount >= 1000 ) {
			return number_format_i18n( $amount / 1000, 2 ) . 's';
		}
		return number_format_i18n( round( $amount ) ) . 'ms';
	}

	/**
	 * A stored UTC timestamp as a readable date.
	 *
	 * @param string $mysql_utc Datetime string.
	 * @return string
	 */
	private static function when( $mysql_utc ) {
		$ts = strtotime( $mysql_utc . ' UTC' );
		return $ts ? date_i18n( get_option( 'date_format' ), $ts ) : '';
	}
}
