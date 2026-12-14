<?php
/**
 * The dashboard: what the schedule found, including when it found nothing.
 *
 * @package VitalLens
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the overview screen.
 */
class VitalLens_Dashboard_Page {

	/**
	 * Render.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( VitalLens_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'vitallens' ) );
		}

		VitalLens_Admin::open_screen( 'dashboard' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switches.
		self::content( self::args( wp_unslash( $_GET ) ) );
		VitalLens_Admin::close_screen();
	}

	/**
	 * The trend card's switches, cleaned.
	 *
	 * @param array $source Query arguments.
	 * @return array{metric: string, device: string, range: int}
	 */
	public static function args( $source ) {
		$source = array_filter( (array) $source, 'is_scalar' );
		$metric = isset( $source['metric'] ) ? sanitize_key( (string) $source['metric'] ) : 'passing';
		$device = isset( $source['device'] ) ? sanitize_key( (string) $source['device'] ) : 'mobile';
		$range  = isset( $source['range'] ) ? (int) $source['range'] : 90;

		return array(
			'metric' => array_key_exists( $metric, self::metrics() ) ? $metric : 'passing',
			'device' => in_array( $device, VitalLens_Content::devices(), true ) ? $device : 'mobile',
			'range'  => in_array( $range, array( 30, 90, 365 ), true ) ? $range : 90,
		);
	}

	/**
	 * The dashboard body.
	 *
	 * @param array $args From args().
	 * @return void
	 */
	public static function content( $args ) {
		$rows    = VitalLens_Store::latest_for_all();
		$state   = self::assess( $rows );
		$has_key = VitalLens_Settings::has_key();
		$results = VitalLens_Store::has_results();
		?>
		<div class="vl-head">
			<div>
				<div class="vl-eyebrow"><?php echo esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ); ?></div>
				<h1 class="vl-title"><?php esc_html_e( 'Core Web Vitals', 'vitallens' ); ?></h1>
			</div>
			<div class="vl-head__actions">
				<a class="vl-btn vl-btn--ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=' . VitalLens_Admin::SLUG . '-tracked' ) ); ?>">
					<?php esc_html_e( 'Tracked pages', 'vitallens' ); ?>
				</a>
				<?php self::render_export_menu( $results ); ?>
				<?php if ( $has_key && $state['tracked'] > 0 ) : ?>
					<button type="button" class="vl-btn vl-btn--primary" data-vl-run><?php esc_html_e( 'Run checks now', 'vitallens' ); ?></button>
				<?php else : ?>
					<button type="button" class="vl-btn vl-btn--primary" disabled
						title="<?php echo esc_attr( $has_key ? __( 'Choose pages to track first.', 'vitallens' ) : __( 'Add your API key first.', 'vitallens' ) ); ?>">
						<?php esc_html_e( 'Run checks now', 'vitallens' ); ?>
					</button>
				<?php endif; ?>
			</div>
		</div>

		<?php
		if ( ! $has_key ) {
			self::render_setup( $state );
			if ( ! $results ) {
				return;
			}
		}

		self::render_banner( $state );

		if ( $state['tracked'] > 0 ) {
			self::render_counts( $state );
			self::render_trend( $args );
			self::render_issues( $rows, $state );
			self::render_attention( $state['attention'] );
		}
	}

	/**
	 * The export menu, or a disabled button when there is nothing to export.
	 *
	 * @param bool $results Whether any check has completed.
	 * @return void
	 */
	private static function render_export_menu( $results ) {
		if ( ! $results ) {
			?>
			<button type="button" class="vl-btn vl-btn--ghost" disabled title="<?php esc_attr_e( 'Nothing to export until a check has completed.', 'vitallens' ); ?>">
				<?php esc_html_e( 'Export', 'vitallens' ); ?>
			</button>
			<?php
			return;
		}
		?>
		<details class="vl-menu">
			<summary class="vl-btn vl-btn--ghost"><?php esc_html_e( 'Export', 'vitallens' ); ?></summary>
			<div class="vl-menu__panel">
				<a href="<?php echo esc_url( VitalLens_Report_Page::url() ); ?>">
					<strong><?php esc_html_e( 'View report', 'vitallens' ); ?></strong>
					<span><?php esc_html_e( 'Every tracked page on one screen', 'vitallens' ); ?></span>
				</a>
				<a href="<?php echo esc_url( VitalLens_Report_Page::url( true ) ); ?>">
					<strong><?php esc_html_e( 'Save as PDF', 'vitallens' ); ?></strong>
					<span><?php esc_html_e( 'Opens the report and the print dialog', 'vitallens' ); ?></span>
				</a>
				<a href="<?php echo esc_url( VitalLens_Export::url( 'all' ) ); ?>">
					<strong><?php esc_html_e( 'Download CSV', 'vitallens' ); ?></strong>
					<span><?php esc_html_e( 'Raw numbers for a spreadsheet', 'vitallens' ); ?></span>
				</a>
			</div>
		</details>
		<?php
	}

	/**
	 * First run: the three things to do, with the first one doable here.
	 *
	 * @param array $state Assessment.
	 * @return void
	 */
	private static function render_setup( $state ) {
		?>
		<section class="vl-card vl-setup" aria-labelledby="vl-setup-title">
			<h2 class="vl-card__title" id="vl-setup-title"><?php esc_html_e( 'Three steps to your first results', 'vitallens' ); ?></h2>
			<ol class="vl-setup__steps">
				<li class="is-current">
					<strong><?php esc_html_e( 'Get a free Google API key', 'vitallens' ); ?></strong>
					<span>
						<?php
						printf(
							/* translators: %s: link to the Google Cloud console. */
							esc_html__( 'In the %s, create a project, enable the PageSpeed Insights API and create an API key. No billing account is needed.', 'vitallens' ),
							'<a href="https://console.cloud.google.com/apis/library/pagespeedonline.googleapis.com" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Google Cloud console', 'vitallens' ) . '</a>'
						);
						?>
					</span>
				</li>
				<li class="is-current">
					<strong><?php esc_html_e( 'Paste it here', 'vitallens' ); ?></strong>
					<form class="vl-field-row vl-setup__key" data-vl-form="save_key" data-vl-busy="testing">
						<label class="screen-reader-text" for="vl-setup-key"><?php esc_html_e( 'PageSpeed API key', 'vitallens' ); ?></label>
						<input type="text" id="vl-setup-key" name="api_key" class="vl-input vl-input--mono" autocomplete="off" spellcheck="false" required>
						<button type="submit" class="vl-btn vl-btn--primary"><?php esc_html_e( 'Test and save', 'vitallens' ); ?></button>
					</form>
					<p class="vl-result" data-vl-result role="status" aria-live="polite"></p>
				</li>
				<li>
					<strong><?php esc_html_e( 'Choose the pages to watch', 'vitallens' ); ?></strong>
					<span>
						<?php if ( $state['tracked'] > 0 ) : ?>
							<?php
							printf(
								/* translators: %d: number of pages. */
								esc_html( _n( '%d page is already chosen. Checks start once the key is saved.', '%d pages are already chosen. Checks start once the key is saved.', $state['tracked'], 'vitallens' ) ),
								(int) $state['tracked']
							);
							?>
						<?php else : ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . VitalLens_Admin::SLUG . '-tracked' ) ); ?>"><?php esc_html_e( 'Pick them on Tracked pages', 'vitallens' ); ?></a>
						<?php endif; ?>
					</span>
				</li>
			</ol>
		</section>
		<?php
	}

	/**
	 * Work out what the whole portfolio is doing.
	 *
	 * @param array $rows Rows from VitalLens_Store::latest_for_all().
	 * @return array
	 */
	public static function assess( $rows ) {
		$state = array(
			'tracked'     => 0,
			'passing'     => 0,
			'failing'     => 0,
			'unmeasured'  => 0,
			'lab_only'    => 0,
			'origin_only' => 0,
			'pending'     => 0,
			'tightest'    => null,
			'attention'   => array(),
		);

		/*
		 * One row per page PER DEVICE, so counting rows counts measurements and
		 * not pages. Reported as pages it read "1 of 76 pages is failing" on a
		 * site tracking 38. Everything shown is folded to pages: a page is
		 * failing if any of its devices is, and it appears once in the list
		 * below with each device's own reason.
		 */
		$pages     = array();
		$attention = array();

		foreach ( $rows as $row ) {
			$page_id = (int) $row->post_id;

			if ( ! isset( $pages[ $page_id ] ) ) {
				$pages[ $page_id ] = array(
					'checked'  => false,
					'measured' => false,
					'bad'      => false,
					'lab'      => false,
					'field'    => false,
					'origin'   => false,
					'page'     => false,
				);
			}

			if ( empty( $row->check_id ) ) {
				continue;
			}

			$pages[ $page_id ]['checked'] = true;
			$judged                       = VitalLens_Thresholds::judge( $row );

			if ( $judged['lab'] ) {
				$pages[ $page_id ]['lab'] = true;
			} else {
				$pages[ $page_id ]['field']                              = true;
				$pages[ $page_id ][ $judged['origin'] ? 'origin' : 'page' ] = true;
			}

			if ( ! $judged['values'] ) {
				continue;
			}
			$pages[ $page_id ]['measured'] = true;

			$reason = '';
			$rank   = 0;
			if ( $judged['failing'] ) {
				$pages[ $page_id ]['bad'] = true;
				$reason                   = sprintf(
					/* translators: %s: comma-separated metric names. */
					__( '%s outside the good range', 'vitallens' ),
					implode( ', ', $judged['failing'] )
				);
				$rank = 100 + count( $judged['failing'] );
			} elseif ( $judged['tightest'] && $judged['tightest']['headroom'] <= 0.33 ) {
				$tightest = $judged['tightest'];
				if ( null === $state['tightest'] || $tightest['headroom'] < $state['tightest']['headroom'] ) {
					$state['tightest']        = $tightest;
					$state['tightest']['row'] = $row;
				}
				$reason = sprintf(
					/* translators: 1: metric, 2: percentage of headroom left. */
					__( '%1$s has %2$d%% of its headroom left', 'vitallens' ),
					$tightest['metric'],
					(int) round( $tightest['headroom'] * 100 )
				);
				$rank = 50 + ( 1 - $tightest['headroom'] ) * 10;
			}

			if ( '' === $reason ) {
				continue;
			}
			if ( ! isset( $attention[ $page_id ] ) ) {
				$attention[ $page_id ] = array(
					'post_id' => $page_id,
					'url'     => $row->url,
					'rank'    => 0,
					'devices' => array(),
				);
			}
			$attention[ $page_id ]['rank']      = max( $attention[ $page_id ]['rank'], $rank );
			$attention[ $page_id ]['devices'][] = array(
				'row'    => $row,
				'reason' => $reason,
				'rank'   => $rank,
				'lab'    => $judged['lab'],
			);
		}

		// Fold the per-device rows back to pages for the headline counts.
		$state['tracked'] = count( $pages );

		foreach ( $pages as $page ) {
			/*
			 * Counted before the four states below rather than inside one of
			 * them, because where the figures came from is orthogonal to
			 * passing, failing or waiting.
			 *
			 * A page is lab-only only when EVERY device checked came back
			 * without field data, and origin-only when it has field data but
			 * none of it is for the page itself.
			 */
			if ( $page['lab'] && ! $page['field'] ) {
				++$state['lab_only'];
			}
			if ( $page['origin'] && ! $page['page'] ) {
				++$state['origin_only'];
			}

			if ( ! $page['checked'] ) {
				++$state['pending'];
				continue;
			}

			if ( ! $page['measured'] ) {
				++$state['unmeasured'];
				continue;
			}

			if ( $page['bad'] ) {
				++$state['failing'];
				continue;
			}

			++$state['passing'];
		}

		usort(
			$attention,
			static function ( $a, $b ) {
				return $b['rank'] <=> $a['rank'];
			}
		);
		$state['attention'] = array_slice( $attention, 0, 8 );

		return $state;
	}

	/**
	 * The verdict. Five states, in the order they matter.
	 *
	 * The "stopped" and "nothing tracked" states exist because an empty screen
	 * and a broken schedule look identical otherwise, and a user cannot tell
	 * which one they are looking at without reading the database.
	 *
	 * Returned rather than echoed because this screen, the dashboard widget and
	 * the report all say it.
	 *
	 * @param array $state Assessment.
	 * @return array{tone: string, pill: string, title: string, detail: string, meta: string[], cta: array|null}
	 */
	public static function verdict( $state ) {
		$since    = VitalLens_Plugin::seconds_since_sweep();
		$overdue  = VitalLens_Plugin::is_overdue();
		$cta      = null;
		$settings = admin_url( 'admin.php?page=' . VitalLens_Admin::SLUG . '-settings' );
		$tracked  = admin_url( 'admin.php?page=' . VitalLens_Admin::SLUG . '-tracked' );

		if ( ! VitalLens_Settings::has_key() && VitalLens_Store::has_results() ) {
			$tone   = 'warn';
			$pill   = __( 'Paused', 'vitallens' );
			$title  = __( 'Checks are paused until an API key is added', 'vitallens' );
			$detail = __( 'What you see below was measured before. Nothing new will be checked without a key.', 'vitallens' );
			$cta    = array( admin_url( 'admin.php?page=' . VitalLens_Admin::SLUG ), __( 'Add your key', 'vitallens' ) );
		} elseif ( ! VitalLens_Settings::has_key() ) {
			$tone   = 'info';
			$pill   = __( 'Not started', 'vitallens' );
			$title  = __( 'Add your PageSpeed API key to begin', 'vitallens' );
			$detail = __( 'VitalLens needs a free Google API key before it can measure anything.', 'vitallens' );
			$cta    = array( admin_url( 'admin.php?page=' . VitalLens_Admin::SLUG ), __( 'Add your key', 'vitallens' ) );
		} elseif ( 0 === $state['tracked'] ) {
			$tone   = 'info';
			$pill   = __( 'Not started', 'vitallens' );
			$title  = __( 'No pages are being tracked yet', 'vitallens' );
			$detail = __( 'Pick the pages worth watching and the first run starts within the hour.', 'vitallens' );
			$cta    = array( $tracked, __( 'Choose pages', 'vitallens' ) );
		} elseif ( $overdue ) {
			$tone   = 'bad';
			$pill   = __( 'Stopped', 'vitallens' );
			$title  = __( 'Checks have stopped running', 'vitallens' );
			$detail = __( 'Nothing has completed in twice the scheduled interval, so these numbers are stale. WP-Cron only fires when someone visits the site — a real cron entry fixes it for good.', 'vitallens' );
			$cta    = array( $settings . '#vl-schedule', __( 'Set up real cron', 'vitallens' ) );
		} elseif ( $state['failing'] > 0 ) {
			$tone   = 'bad';
			$pill   = __( 'Failing', 'vitallens' );
			$title  = sprintf(
				/* translators: 1: failing count, 2: total tracked. */
				_n( '%1$d of %2$d pages is failing Core Web Vitals', '%1$d of %2$d pages are failing Core Web Vitals', $state['failing'], 'vitallens' ),
				$state['failing'],
				$state['tracked']
			);
			$detail = __( 'Those pages are outside Google’s “good” range on at least one Core Web Vital.', 'vitallens' );
		} elseif ( $state['tightest'] ) {
			$t      = $state['tightest'];
			$tone   = 'warn';
			$pill   = __( 'Watch', 'vitallens' );
			$title  = sprintf(
				/* translators: %d: number of passing pages. */
				_n( '%d page passing — one is nearly out of room', 'All %d pages passing — one is nearly out of room', $state['passing'], 'vitallens' ),
				$state['passing']
			);
			$detail = sprintf(
				/* translators: 1: page title, 2: metric, 3: value, 4: limit, 5: percentage. */
				__( '%1$s has the least headroom: %2$s %3$s against a %4$s limit, %5$d%% left.', 'vitallens' ),
				VitalLens_Content::title_for( $t['row']->post_id, $t['row']->url ),
				$t['metric'],
				VitalLens_Thresholds::format( $t['metric'], $t['value'] ),
				VitalLens_Thresholds::format( $t['metric'], $t['limit'] ),
				(int) round( $t['headroom'] * 100 )
			);
		} elseif ( $state['passing'] > 0 ) {
			$tone   = 'good';
			$pill   = __( 'All clear', 'vitallens' );
			$title  = sprintf(
				/* translators: %d: number of pages. */
				_n( '%d tracked page is passing', 'All %d tracked pages are passing', $state['passing'], 'vitallens' ),
				$state['passing']
			);
			$detail = __( 'Nothing has crossed a threshold, and nothing is close. You will be emailed if that changes.', 'vitallens' );
		} else {
			$tone   = 'info';
			$pill   = __( 'Waiting', 'vitallens' );
			$title  = __( 'Waiting for the first results', 'vitallens' );
			$detail = __( 'Monitoring is scheduled but no page has been measured yet. Run checks now to get results straight away.', 'vitallens' );
		}

		$meta = array();
		if ( null !== $since ) {
			$meta[] = sprintf(
				/* translators: %s: human-readable duration. */
				__( 'Last scheduled run %s ago', 'vitallens' ),
				human_time_diff( time() - $since, time() )
			);
		}
		if ( $state['lab_only'] > 0 ) {
			$meta[] = sprintf(
				/* translators: %d: number of pages. */
				_n( '%d page has no real-user data', '%d pages have no real-user data', $state['lab_only'], 'vitallens' ),
				$state['lab_only']
			);
		}
		if ( $state['origin_only'] > 0 ) {
			$meta[] = sprintf(
				/* translators: %d: number of pages. */
				_n( '%d page is judged on whole-site data', '%d pages are judged on whole-site data', $state['origin_only'], 'vitallens' ),
				$state['origin_only']
			);
		}
		if ( $state['pending'] > 0 ) {
			$meta[] = sprintf(
				/* translators: %d: number of pages. */
				_n( '%d page not checked yet', '%d pages not checked yet', $state['pending'], 'vitallens' ),
				$state['pending']
			);
		}

		return array(
			'tone'   => $tone,
			'pill'   => $pill,
			'title'  => $title,
			'detail' => $detail,
			'meta'   => $meta,
			'cta'    => $cta,
		);
	}

	/**
	 * The verdict, as the banner at the top of the screen.
	 *
	 * @param array $state Assessment.
	 * @return void
	 */
	private static function render_banner( $state ) {
		$verdict = self::verdict( $state );
		$tone    = $verdict['tone'];
		?>
		<div class="vl-banner vl-banner--<?php echo esc_attr( $tone ); ?>">
			<div class="vl-banner__body">
				<span class="vl-pill vl-pill--<?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $verdict['pill'] ); ?></span>
				<h2 class="vl-banner__title"><?php echo esc_html( $verdict['title'] ); ?></h2>
				<p class="vl-banner__detail"><?php echo esc_html( $verdict['detail'] ); ?></p>
				<?php if ( $verdict['cta'] && VitalLens_Settings::has_key() ) : ?>
					<p class="vl-banner__cta"><a class="vl-btn vl-btn--ghost" href="<?php echo esc_url( $verdict['cta'][0] ); ?>"><?php echo esc_html( $verdict['cta'][1] ); ?></a></p>
				<?php endif; ?>
				<?php if ( $verdict['meta'] ) : ?>
					<div class="vl-banner__meta">
						<?php foreach ( $verdict['meta'] as $item ) : ?>
							<span><?php echo esc_html( $item ); ?></span>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>
			<?php if ( $state['tracked'] > 0 && ( $state['passing'] + $state['failing'] ) > 0 ) : ?>
				<?php self::render_ring( $state ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The passing ring.
	 *
	 * @param array $state Assessment.
	 * @return void
	 */
	private static function render_ring( $state ) {
		$measured = $state['passing'] + $state['failing'];
		$ratio    = $measured > 0 ? $state['passing'] / $measured : 0;
		$r        = 55;
		$circ     = 2 * M_PI * $r;
		$offset   = $circ * ( 1 - $ratio );
		?>
		<svg class="vl-ring" width="132" height="132" viewBox="0 0 132 132" role="img"
			aria-label="<?php echo esc_attr( sprintf(
				/* translators: 1: passing count, 2: measured count. */
				__( '%1$d of %2$d measured pages are passing', 'vitallens' ),
				$state['passing'],
				$measured
			) ); ?>">
			<circle cx="66" cy="66" r="<?php echo esc_attr( $r ); ?>" stroke="#f1f1f6" stroke-width="13" fill="none"/>
			<circle cx="66" cy="66" r="<?php echo esc_attr( $r ); ?>" stroke="#10b981" stroke-width="13" fill="none" stroke-linecap="round"
				stroke-dasharray="<?php echo esc_attr( round( $circ, 1 ) ); ?>"
				stroke-dashoffset="<?php echo esc_attr( round( $offset, 1 ) ); ?>"
				transform="rotate(-90 66 66)"/>
			<text x="66" y="62" text-anchor="middle" font-size="30" font-weight="600" fill="#14141c"><?php echo esc_html( $state['passing'] ); ?></text>
			<text x="66" y="82" text-anchor="middle" font-size="12" font-weight="500" fill="#8d90a1">
				<?php
				printf(
					/* translators: %d: number of measured pages. */
					esc_html__( 'of %d passing', 'vitallens' ),
					(int) $measured
				);
				?>
			</text>
		</svg>
		<?php
	}

	/**
	 * The counts strip.
	 *
	 * @param array $state Assessment.
	 * @return void
	 */
	private static function render_counts( $state ) {
		$cells = array(
			array( __( 'Tracked', 'vitallens' ), $state['tracked'], '' ),
			array( __( 'Passing', 'vitallens' ), $state['passing'], $state['passing'] > 0 ? 'good' : '' ),
			array( __( 'Failing', 'vitallens' ), $state['failing'], $state['failing'] > 0 ? 'bad' : '' ),
			array( __( 'Lab only', 'vitallens' ), $state['lab_only'], '' ),
		);
		?>
		<div class="vl-cost">
			<?php foreach ( $cells as $cell ) : ?>
				<div>
					<span class="vl-cost__k"><?php echo esc_html( $cell[0] ); ?></span>
					<span class="vl-cost__v <?php echo $cell[2] ? 'vl-cost__v--' . esc_attr( $cell[2] ) : ''; ?>">
						<?php echo esc_html( number_format_i18n( $cell[1] ) ); ?>
					</span>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * What the site-wide trend can plot.
	 *
	 * @return array<string, array{label: string, unit: string, metric: string}>
	 */
	private static function metrics() {
		return array(
			'passing' => array( 'label' => __( 'Pages passing', 'vitallens' ), 'unit' => 'percent', 'metric' => '' ),
			'score'   => array( 'label' => __( 'Lighthouse score', 'vitallens' ), 'unit' => 'score', 'metric' => '' ),
			'lcp'     => array( 'label' => __( 'Typical LCP', 'vitallens' ), 'unit' => 'ms', 'metric' => 'LCP' ),
			'inp'     => array( 'label' => __( 'Typical INP', 'vitallens' ), 'unit' => 'ms', 'metric' => 'INP' ),
			'cls'     => array( 'label' => __( 'Typical CLS', 'vitallens' ), 'unit' => 'cls', 'metric' => 'CLS' ),
		);
	}

	/**
	 * How the whole site has moved over time.
	 *
	 * @param array $args Metric, device and range.
	 * @return void
	 */
	private static function render_trend( $args ) {
		$devices = VitalLens_History::devices_with_data();
		$device  = in_array( $args['device'], $devices, true ) ? $args['device'] : ( $devices ? $devices[0] : 'mobile' );
		$series  = VitalLens_History::series( $device, $args['range'] );
		$metric  = $args['metric'];
		$meta    = self::metrics()[ $metric ];

		/*
		 * One source per line, never a mixture: real-visitor figures if the
		 * latest day has any, otherwise the lab run's.
		 */
		$source = '';
		$column = '';
		if ( 'lcp' === $metric || 'cls' === $metric ) {
			$last   = $series ? end( $series ) : null;
			$field  = $last && null !== $last->{'f_' . $metric};
			$column = ( $field ? 'f_' : 'l_' ) . $metric;
			$source = $field ? __( 'real visitors', 'vitallens' ) : __( 'lab test', 'vitallens' );
		} elseif ( 'inp' === $metric ) {
			$column = 'f_inp';
			$source = __( 'real visitors', 'vitallens' );
		}

		$points = array();
		foreach ( $series as $day ) {
			if ( 'passing' === $metric ) {
				$value = $day->measured ? 100 * $day->passing / $day->measured : null;
			} elseif ( 'score' === $metric ) {
				$value = $day->score;
			} else {
				$value = $day->$column;
			}
			if ( null !== $value ) {
				$points[] = array(
					'day'   => $day->snapshot_day,
					'value' => (float) $value,
				);
			}
		}

		$label = $meta['label'] . ( $source ? ' · ' . $source : '' );
		?>
		<section class="vl-card vl-trend" aria-labelledby="vl-trend-title">
			<div class="vl-card__head vl-card__head--plain">
				<div>
					<h2 class="vl-card__title" id="vl-trend-title"><?php esc_html_e( 'The whole site over time', 'vitallens' ); ?></h2>
					<?php self::render_change( $points, $metric, count( $devices ) > 1 ? VitalLens_Content::device_label( $device ) : '' ); ?>
				</div>
				<div class="vl-trend__switches">
					<?php
					if ( count( $devices ) > 1 ) {
						$options = array();
						foreach ( $devices as $d ) {
							$options[ $d ] = VitalLens_Content::device_label( $d );
						}
						self::render_switch( __( 'Device', 'vitallens' ), 'device', $options, $device, $args );
					}
					self::render_switch(
						__( 'Period', 'vitallens' ),
						'range',
						array(
							30  => __( '30 days', 'vitallens' ),
							90  => __( '90 days', 'vitallens' ),
							365 => __( '1 year', 'vitallens' ),
						),
						$args['range'],
						$args
					);
					?>
				</div>
			</div>
			<?php
			$labels = array();
			foreach ( self::metrics() as $key => $item ) {
				$labels[ $key ] = $item['label'];
			}
			self::render_switch( __( 'Measure', 'vitallens' ), 'metric', $labels, $metric, $args );

			echo wp_kses(
				VitalLens_View::trend(
					$points,
					array(
						'unit'  => $meta['unit'],
						'limit' => $meta['metric'] ? VitalLens_Thresholds::good_limit( $meta['metric'] ) : null,
						'label' => $label,
					)
				),
				VitalLens_View::svg_allowed()
			);
			?>
			<p class="vl-help">
				<?php
				if ( 'passing' === $metric ) {
					esc_html_e( 'The share of measured pages passing every Core Web Vital, as they stood on each day.', 'vitallens' );
				} elseif ( 'score' === $metric ) {
					esc_html_e( 'The average Lighthouse performance score across your pages, from the lab test.', 'vitallens' );
				} else {
					printf(
						/* translators: %s: "real visitors" or "lab test". */
						esc_html__( 'The middle value across your pages (%s). Below the dashed line is good.', 'vitallens' ),
						esc_html( $source )
					);
				}
				?>
			</p>
		</section>
		<?php
	}

	/**
	 * One sentence on which way the line is going.
	 *
	 * @param array  $points Points plotted.
	 * @param string $metric Metric key.
	 * @param string $device Device name, when the site is measured on both.
	 * @return void
	 */
	private static function render_change( $points, $metric, $device ) {
		if ( count( $points ) < 2 ) {
			return;
		}
		$now  = end( $points );
		$unit = self::metrics()[ $metric ]['unit'];

		// Compare with about a month ago, or with the start if it is shorter.
		$cutoff = gmdate( 'Y-m-d', strtotime( $now['day'] . ' UTC' ) - 30 * DAY_IN_SECONDS );
		$then   = $points[0];
		foreach ( $points as $point ) {
			if ( $point['day'] <= $cutoff ) {
				$then = $point;
			}
		}

		$diff = $now['value'] - $then['value'];
		if ( in_array( $unit, array( 'percent', 'score' ), true ) ) {
			$diff = round( $now['value'] ) - round( $then['value'] );
		}
		$higher_is_better = in_array( $unit, array( 'percent', 'score' ), true );
		$flat             = abs( $diff ) < ( 'cls' === $unit ? 0.005 : ( 'ms' === $unit ? 20 : 1 ) );
		$better           = $higher_is_better ? $diff > 0 : $diff < 0;

		if ( 'percent' === $unit ) {
			/* translators: %s: number of percentage points. */
			$amount = sprintf( __( '%s points', 'vitallens' ), number_format_i18n( abs( $diff ) ) );
		} else {
			$amount = VitalLens_View::trend_value( abs( $diff ), $unit );
		}
		$date = date_i18n( get_option( 'date_format' ), strtotime( $then['day'] . ' UTC' ), true );

		if ( $flat ) {
			$class = 'flat';
			/* translators: %s: date. */
			$text = sprintf( __( 'Holding steady since %s', 'vitallens' ), $date );
		} elseif ( $better ) {
			$class = 'better';
			/* translators: 1: amount of change, 2: date. */
			$text = sprintf( __( 'Improving: better by %1$s since %2$s', 'vitallens' ), $amount, $date );
		} else {
			$class = 'worse';
			/* translators: 1: amount of change, 2: date. */
			$text = sprintf( __( 'Degrading: worse by %1$s since %2$s', 'vitallens' ), $amount, $date );
		}
		?>
		<p class="vl-trend__change">
			<strong><?php echo esc_html( VitalLens_View::trend_value( $now['value'], $unit ) ); ?></strong>
			<?php if ( $device ) : ?>
				<span class="vl-muted">
					<?php
					/* translators: %s: device name. */
					printf( esc_html__( 'on %s', 'vitallens' ), esc_html( $device ) );
					?>
				</span>
			<?php endif; ?>
			<span class="vl-trend__delta vl-trend__delta--<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $text ); ?></span>
		</p>
		<?php
	}

	/**
	 * A row of choices for one of the trend's switches.
	 *
	 * @param string $name    What is being chosen.
	 * @param string $key     Query argument.
	 * @param array  $options Value to label.
	 * @param mixed  $current Chosen value.
	 * @param array  $args    Current arguments.
	 * @return void
	 */
	private static function render_switch( $name, $key, $options, $current, $args ) {
		echo '<div class="vl-seg" role="group" aria-label="' . esc_attr( $name ) . '">';
		foreach ( $options as $value => $label ) {
			$url = add_query_arg(
				array_merge( array( 'page' => VitalLens_Admin::SLUG ), $args, array( $key => $value ) ),
				admin_url( 'admin.php' )
			);
			$on = (string) $value === (string) $current;
			echo '<a class="vl-seg__item' . ( $on ? ' is-on' : '' ) . '" data-vl-nav data-vl-keep-scroll href="' . esc_url( $url ) . '"' . ( $on ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</div>';
	}

	/**
	 * The problems shared by the most pages.
	 *
	 * A site owner with forty pages does not want forty lists. A problem that
	 * appears on thirty of them is usually in the theme or one plugin, and
	 * fixing it once helps all thirty.
	 *
	 * @param array $rows  Latest rows.
	 * @param array $state Assessment.
	 * @return void
	 */
	private static function render_issues( $rows, $state ) {
		$check_pages = array();
		foreach ( $rows as $row ) {
			if ( ! empty( $row->check_id ) ) {
				$check_pages[ (int) $row->check_id ] = array( (int) $row->post_id, $row->url );
			}
		}
		if ( ! $check_pages ) {
			return;
		}

		$issues = array();
		foreach ( VitalLens_Store::findings_for_checks( array_keys( $check_pages ) ) as $finding ) {
			$title = trim( (string) $finding->title );
			if ( '' === $title ) {
				continue;
			}
			if ( ! isset( $issues[ $title ] ) ) {
				$issues[ $title ] = array(
					'metric'  => '',
					'pages'   => array(),
					'savings' => array(),
				);
			}
			$page = $check_pages[ (int) $finding->check_id ];
			$issues[ $title ]['pages'][ $page[0] ] = $page[1];
			if ( '' !== $finding->metric ) {
				$issues[ $title ]['metric'] = $finding->metric;
			}
			$ms = (int) $finding->saving_ms;
			if ( 0 === $ms && 'ms' === $finding->unit ) {
				$ms = (int) $finding->amount;
			}
			if ( $ms > 0 ) {
				// The largest figure per page: several elements can trip the
				// same audit and their times overlap.
				$issues[ $title ]['savings'][ $page[0] ] = max( $ms, isset( $issues[ $title ]['savings'][ $page[0] ] ) ? $issues[ $title ]['savings'][ $page[0] ] : 0 );
			}
		}
		if ( ! $issues ) {
			return;
		}

		uasort(
			$issues,
			static function ( $a, $b ) {
				return array( count( $b['pages'] ), array_sum( $b['savings'] ) ) <=> array( count( $a['pages'] ), array_sum( $a['savings'] ) );
			}
		);
		$issues = array_slice( $issues, 0, 5, true );
		?>
		<section class="vl-card vl-card--flush" aria-labelledby="vl-issues-title">
			<div class="vl-card__head">
				<h2 class="vl-card__title" id="vl-issues-title"><?php esc_html_e( 'Fix once, help many', 'vitallens' ); ?></h2>
				<span class="vl-muted"><?php esc_html_e( 'The causes the lab test finds on the most pages', 'vitallens' ); ?></span>
			</div>
			<?php foreach ( $issues as $title => $issue ) : ?>
				<div class="vl-issue">
					<div class="vl-issue__top">
						<?php if ( '' !== $issue['metric'] ) : ?>
							<span class="vl-cause__metric"><?php echo esc_html( $issue['metric'] ); ?></span>
						<?php endif; ?>
						<strong><?php echo esc_html( $title ); ?></strong>
						<span class="vl-issue__count">
							<?php
							printf(
								/* translators: 1: pages affected, 2: pages tracked. */
								esc_html( _n( '%1$d of %2$d pages', '%1$d of %2$d pages', $state['tracked'], 'vitallens' ) ),
								(int) count( $issue['pages'] ),
								(int) $state['tracked']
							);
							?>
						</span>
					</div>
					<div class="vl-issue__pages">
						<?php
						$shown = 0;
						foreach ( $issue['pages'] as $post_id => $url ) {
							if ( 3 === $shown ) {
								break;
							}
							echo '<a href="' . esc_url( VitalLens_View::detail_url( $post_id ) ) . '">' . esc_html( VitalLens_Content::title_for( $post_id, $url ) ) . '</a>';
							++$shown;
						}
						if ( $issue['savings'] ) {
							echo '<span class="vl-muted">' . esc_html(
								sprintf(
									/* translators: %s: a duration. */
									__( 'up to %s per page', 'vitallens' ),
									VitalLens_Thresholds::format( 'LCP', max( $issue['savings'] ) )
								)
							) . '</span>';
						}
						?>
					</div>
				</div>
			<?php endforeach; ?>
		</section>
		<?php
	}

	/**
	 * The pages worth looking at.
	 *
	 * @param array $attention Ranked pages.
	 * @return void
	 */
	private static function render_attention( $attention ) {
		?>
		<section class="vl-card vl-card--flush">
			<div class="vl-card__head">
				<h2 class="vl-card__title"><?php esc_html_e( 'Needs attention', 'vitallens' ); ?></h2>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . VitalLens_Admin::SLUG . '-tracked' ) ); ?>">
					<?php esc_html_e( 'All tracked pages', 'vitallens' ); ?> &rarr;
				</a>
			</div>

			<?php if ( empty( $attention ) ) : ?>
				<p class="vl-empty vl-empty--pad"><?php esc_html_e( 'Nothing is failing and nothing is close to a threshold.', 'vitallens' ); ?></p>
			<?php else : ?>
				<?php foreach ( $attention as $item ) : ?>
					<a class="vl-attn" href="<?php echo esc_url( VitalLens_View::detail_url( $item['post_id'], $item['devices'][0]['row']->strategy ) ); ?>">
						<span class="vl-attn__main">
							<span class="vl-attn__title"><?php echo esc_html( VitalLens_Content::title_for( $item['post_id'], $item['url'] ) ); ?></span>
							<?php foreach ( $item['devices'] as $device ) : ?>
								<span class="vl-attn__why"><?php echo esc_html( VitalLens_Content::device_label( $device['row']->strategy ) . ': ' . $device['reason'] ); ?></span>
							<?php endforeach; ?>
						</span>
						<span class="vl-attn__chips">
							<?php
							// The figures are the worse device's, so a desktop-only
							// problem is never shown with mobile's green numbers.
							$worst = $item['devices'][0];
							foreach ( $item['devices'] as $device ) {
								if ( $device['rank'] > $worst['rank'] ) {
									$worst = $device;
								}
							}
							$row   = $worst['row'];
							$judge = VitalLens_Thresholds::judge( $row );
							echo '<span class="vl-muted">' . esc_html( VitalLens_Content::device_label( $row->strategy ) ) . '</span>';
							foreach ( $judge['values'] as $metric => $value ) {
								echo wp_kses_post( VitalLens_View::chip( $metric, $value ) );
							}
							echo wp_kses_post( VitalLens_View::source_badge( $row->field_source ) );
							?>
						</span>
					</a>
				<?php endforeach; ?>
			<?php endif; ?>
		</section>
		<?php
	}
}
