<?php
/**
 * How the whole site is doing, one summary per day.
 *
 * Each summary is the state of every tracked page as of that day: its latest
 * check, not just the pages that happened to be checked that day. Without the
 * carry-forward a weekly schedule would draw a different handful of pages on
 * each day and call the difference a trend.
 *
 * @package VitalLens
 */

defined( 'ABSPATH' ) || exit;

/**
 * Writing and reading the daily summaries.
 */
class VitalLens_History {

	/**
	 * How long a reading stands for its page when nothing newer exists.
	 *
	 * Long enough to bridge a weekly schedule with a couple of missed runs,
	 * short enough that a page removed a month ago stops being counted.
	 */
	const CARRY_DAYS = 30;

	/**
	 * Recompute today's summary from the current state.
	 *
	 * @return void
	 */
	public static function record_today() {
		$by_device = array();
		foreach ( VitalLens_Store::latest_for_all() as $row ) {
			if ( ! empty( $row->check_id ) ) {
				$by_device[ $row->strategy ][] = $row;
			}
		}
		$day = gmdate( 'Y-m-d' );
		foreach ( $by_device as $strategy => $rows ) {
			self::store( $day, $strategy, $rows );
		}
	}

	/**
	 * Build summaries for the days already covered by stored checks.
	 *
	 * Run once, when an existing install gains the table: otherwise the trend
	 * starts empty on a site that has been measuring for months.
	 *
	 * @return bool False when the history could not be read.
	 */
	public static function backfill() {
		global $wpdb;
		$tracked = VitalLens_Store::tracked_table();
		$checks  = VitalLens_Store::checks_table();

		$state  = array();
		$day    = '';
		$offset = 0;

		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from $wpdb->prefix.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT c.tracked_id, c.checked_at, c.field_source, c.score, c.f_lcp, c.f_inp, c.f_cls, c.l_lcp, c.l_cls, t.strategy
					   FROM {$checks} c
					   INNER JOIN {$tracked} t ON t.id = c.tracked_id
					  ORDER BY c.checked_at ASC, c.id ASC
					  LIMIT %d OFFSET %d",
					2000,
					$offset
				)
			);
			if ( '' !== $wpdb->last_error ) {
				return false;
			}
			foreach ( (array) $rows as $row ) {
				$row_day = substr( $row->checked_at, 0, 10 );
				if ( '' !== $day && $row_day !== $day ) {
					self::snapshot_state( $day, $state );
				}
				$day                        = $row_day;
				$state[ $row->tracked_id ] = $row;
			}
			$offset += 2000;
		} while ( is_array( $rows ) && 2000 === count( $rows ) );

		if ( '' !== $day ) {
			self::snapshot_state( $day, $state );
		}
		return true;
	}

	/**
	 * Store the summaries for one day of a backfill.
	 *
	 * @param string $day   Y-m-d.
	 * @param array  $state Latest check per tracked row so far.
	 * @return void
	 */
	private static function snapshot_state( $day, $state ) {
		$oldest    = gmdate( 'Y-m-d H:i:s', strtotime( $day . ' 23:59:59 UTC' ) - self::CARRY_DAYS * DAY_IN_SECONDS );
		$by_device = array();
		foreach ( $state as $row ) {
			if ( $row->checked_at >= $oldest ) {
				$by_device[ $row->strategy ][] = $row;
			}
		}
		foreach ( $by_device as $strategy => $rows ) {
			self::store( $day, $strategy, $rows );
		}
	}

	/**
	 * Summarise a set of latest checks and write it for one day and device.
	 *
	 * Field and lab figures are kept apart. A median that mixed them would
	 * move whenever Google gained or lost data for a page, which looks like a
	 * change in speed and is not one.
	 *
	 * @param string $day      Y-m-d.
	 * @param string $strategy Device.
	 * @param array  $rows     Check rows.
	 * @return void
	 */
	private static function store( $day, $strategy, $rows ) {
		global $wpdb;

		$measured = 0;
		$passing  = 0;
		$series   = array(
			'score' => array(),
			'f_lcp' => array(),
			'f_inp' => array(),
			'f_cls' => array(),
			'l_lcp' => array(),
			'l_cls' => array(),
		);

		foreach ( $rows as $row ) {
			$judged = VitalLens_Thresholds::judge( $row );
			if ( $judged['values'] ) {
				++$measured;
				if ( ! $judged['failing'] ) {
					++$passing;
				}
			}
			foreach ( $series as $column => $values ) {
				$is_field = ( 0 === strpos( $column, 'f_' ) );
				if ( $is_field && $judged['lab'] ) {
					continue;
				}
				if ( isset( $row->$column ) && null !== $row->$column ) {
					$series[ $column ][] = (float) $row->$column;
				}
			}
		}

		$values = array(
			'snapshot_day' => $day,
			'strategy'     => $strategy,
			'measured'     => $measured,
			'passing'      => $passing,
			'score'        => $series['score'] ? round( array_sum( $series['score'] ) / count( $series['score'] ), 1 ) : null,
			'f_lcp'        => self::median( $series['f_lcp'] ),
			'f_inp'        => self::median( $series['f_inp'] ),
			'f_cls'        => self::median( $series['f_cls'] ),
			'l_lcp'        => self::median( $series['l_lcp'] ),
			'l_cls'        => self::median( $series['l_cls'] ),
		);

		$table = VitalLens_Store::daily_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE snapshot_day = %s AND strategy = %s", $day, $strategy ) );
		if ( $id ) {
			$wpdb->update( $table, $values, array( 'id' => (int) $id ) );
		} else {
			$wpdb->insert( $table, $values );
		}
	}

	/**
	 * The middle value.
	 *
	 * @param float[] $values Readings.
	 * @return float|null
	 */
	public static function median( $values ) {
		$count = count( $values );
		if ( ! $count ) {
			return null;
		}
		sort( $values, SORT_NUMERIC );
		$mid = intdiv( $count, 2 );
		return $count % 2 ? (float) $values[ $mid ] : ( $values[ $mid - 1 ] + $values[ $mid ] ) / 2;
	}

	/**
	 * Summaries for one device, oldest first.
	 *
	 * @param string $strategy Device.
	 * @param int    $days     Window.
	 * @return array<int, object>
	 */
	public static function series( $strategy, $days = 90 ) {
		global $wpdb;
		$table = VitalLens_Store::daily_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE strategy = %s AND snapshot_day >= %s AND measured > 0 ORDER BY snapshot_day ASC",
				$strategy,
				gmdate( 'Y-m-d', time() - (int) $days * DAY_IN_SECONDS )
			)
		);
	}

	/**
	 * Devices that have any summary at all.
	 *
	 * @return string[]
	 */
	public static function devices_with_data() {
		global $wpdb;
		$table = VitalLens_Store::daily_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix, no input.
		$found = (array) $wpdb->get_col( "SELECT DISTINCT strategy FROM {$table} WHERE measured > 0" );
		return array_values( array_intersect( VitalLens_Content::devices(), $found ) );
	}
}
