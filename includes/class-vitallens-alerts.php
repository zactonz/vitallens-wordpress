<?php
/**
 * Deciding what is worth an email, and sending it.
 *
 * The rule, learned the expensive way in the product this was ported from:
 * judge a change by how much of the remaining margin it consumed, not by
 * which band it happens to sit in. A band check only speaks once visitors are
 * already feeling it; by then the useful moment has passed.
 *
 * Every send goes through deliver(), which records the outcome, so "did it
 * send?" has an answer on the Settings screen.
 *
 * @package VitalLens
 */

defined( 'ABSPATH' ) || exit;

/**
 * Alert detection and delivery.
 */
class VitalLens_Alerts {

	/**
	 * Hook the detector onto stored checks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'vitallens_check_recorded', array( __CLASS__, 'evaluate' ), 10, 3 );
	}

	/**
	 * Alert types, and which setting switches each one on.
	 *
	 * @return array<string, array{setting: string, kind: string}>
	 */
	public static function types() {
		return array(
			'failing'    => array(
				'setting' => 'alert_failing',
				'kind'    => 'problem',
			),
			'regression' => array(
				'setting' => 'alert_failing',
				'kind'    => 'problem',
			),
			'headroom'   => array(
				'setting' => 'alert_headroom',
				'kind'    => 'problem',
			),
			'recovered'  => array(
				'setting' => 'alert_recovered',
				'kind'    => 'improvement',
			),
			'stalled'    => array(
				'setting' => 'alert_stalled',
				'kind'    => 'problem',
			),
		);
	}

	/**
	 * Option holding when a summary that failed to send may be tried again.
	 */
	const RETRY_OPTION = 'vitallens_digest_retry';

	/**
	 * Option holding the last few emails and how each one went.
	 */
	const LOG_OPTION = 'vitallens_mail_log';

	/**
	 * Compare a stored check against the one before it.
	 *
	 * @param int    $check_id Stored check id.
	 * @param object $tracked  Tracked row.
	 * @param array  $result   Normalised PSI result.
	 * @return void
	 */
	public static function evaluate( $check_id, $tracked, $result ) {
		$current = VitalLens_Store::get_check( $check_id );
		if ( ! $current ) {
			return;
		}

		$previous = VitalLens_Store::check_before( $current );
		if ( ! $previous ) {
			/*
			 * Nothing to compare with, so this is not a change -- but it is
			 * still news to someone who has just started monitoring. These are
			 * collected and sent as one summary, not one email per page.
			 */
			if ( VitalLens_Thresholds::judge( $current )['failing'] ) {
				self::queue_first_failure( $tracked );
			}
			return;
		}

		// Field data is the only thing worth an alert about real visitors. A
		// page Google has no CrUX for falls back to the lab run, and the email
		// says so rather than borrowing language it has not earned.
		$use_lab = ( VitalLens_PSI_Client::FIELD_NONE === $current->field_source );
		$prefix  = $use_lab ? 'l_' : 'f_';
		$metrics = $use_lab ? array( 'LCP', 'CLS', 'TBT' ) : VitalLens_Thresholds::core_metrics();

		$changes = array();
		$before  = VitalLens_Thresholds::judge( $previous );
		foreach ( $metrics as $metric ) {
			$column = $prefix . strtolower( $metric );
			if ( ! isset( $current->$column ) ) {
				continue;
			}
			$now = (float) $current->$column;

			if ( ! isset( $previous->$column ) ) {
				// No figure last time to compare with, typically because Google
				// had no visitor data yet. It is still news if this fails and
				// the last check did not already say so.
				if ( VitalLens_Thresholds::GOOD !== VitalLens_Thresholds::verdict( $metric, $now ) && ! in_array( $metric, $before['failing'], true ) ) {
					$changes[] = array(
						'type'   => 'failing',
						'metric' => $metric,
						'was'    => null,
						'now'    => $now,
					);
				}
				continue;
			}
			$was = (float) $previous->$column;

			if ( ! VitalLens_Thresholds::is_material( $metric, $was, $now ) ) {
				continue;
			}

			$type = self::classify( $metric, $was, $now, $use_lab );
			if ( $type ) {
				$changes[] = array(
					'type'     => $type,
					'metric'   => $metric,
					'was'      => $was,
					'now'      => $now,
					'consumed' => VitalLens_Thresholds::margin_consumed( $metric, $was, $now ),
				);
			}
		}

		if ( $changes ) {
			self::send_page_alert( $tracked, $changes, $current );
		}
	}

	/**
	 * Which kind of event a move is, if any.
	 *
	 * The four cases, and why each is drawn where it is:
	 *
	 *   good -> failing      the crossing. Always worth saying.
	 *   failing -> worse     already failing and getting worse. This was the
	 *                        one case the original gate missed entirely.
	 *   good -> good         only when the move ate a third of the margin
	 *                        left, which is what catches a steady drift
	 *                        towards a threshold before it arrives.
	 *   failing -> good      recovered. Opt-in, because good news nobody
	 *                        asked for should start quiet.
	 *
	 * @param string $metric  Metric key.
	 * @param float  $was     Earlier value.
	 * @param float  $now     Later value.
	 * @param bool   $use_lab Whether this is a lab comparison.
	 * @return string|null Alert type, or null when nothing is worth saying.
	 */
	private static function classify( $metric, $was, $now, $use_lab ) {
		$was_verdict = VitalLens_Thresholds::verdict( $metric, $was );
		$now_verdict = VitalLens_Thresholds::verdict( $metric, $now );
		$failing     = array( VitalLens_Thresholds::NEEDS, VitalLens_Thresholds::POOR );

		$was_bad = in_array( $was_verdict, $failing, true );
		$now_bad = in_array( $now_verdict, $failing, true );

		if ( ! $was_bad && $now_bad ) {
			return 'failing';
		}
		if ( $was_bad && $now_bad && $now > $was ) {
			return 'regression';
		}
		if ( $was_bad && ! $now_bad ) {
			return 'recovered';
		}
		if ( ! $was_bad && ! $now_bad ) {
			// A lab number moving inside "good" is one machine's opinion on
			// one load. Not worth an interruption.
			if ( $use_lab ) {
				return null;
			}
			$consumed = VitalLens_Thresholds::margin_consumed( $metric, $was, $now );
			if ( null !== $consumed && $consumed >= 0.33 ) {
				return 'headroom';
			}
		}
		return null;
	}

	/**
	 * One email for everything that moved on one page.
	 *
	 * One per check, not one per metric: a page whose LCP, INP and CLS all
	 * cross at once is one problem, and sending only the first metric found
	 * hid the other two.
	 *
	 * @param object $tracked Tracked row.
	 * @param array  $changes Changes found, each with type, metric, was, now.
	 * @param object $current Newest check.
	 * @return bool Whether mail was sent.
	 */
	private static function send_page_alert( $tracked, $changes, $current ) {
		$types = self::types();
		$keep  = array();
		foreach ( $changes as $change ) {
			$type = $change['type'];
			if ( empty( VitalLens_Settings::get( $types[ $type ]['setting'] ) ) ) {
				continue;
			}
			// Per page, per metric, per kind, per day: a flapping metric cannot
			// turn into a stream of mail, and cannot silence another metric.
			if ( get_transient( self::sent_key( $type, $change['metric'], $tracked->id ) ) ) {
				continue;
			}
			$keep[] = $change;
		}
		if ( ! $keep ) {
			return false;
		}

		$order = array( 'failing', 'regression', 'headroom', 'recovered' );
		usort(
			$keep,
			static function ( $a, $b ) use ( $order ) {
				return array_search( $a['type'], $order, true ) <=> array_search( $b['type'], $order, true );
			}
		);

		$lead_type = $keep[0]['type'];
		$title     = VitalLens_Content::title_for( $tracked->post_id, $tracked->url );
		$device    = VitalLens_Content::device_label( $tracked->strategy );
		$names     = implode(
			', ',
			array_column(
				array_filter(
					$keep,
					static function ( $c ) use ( $lead_type ) {
						return $c['type'] === $lead_type;
					}
				),
				'metric'
			)
		);

		switch ( $lead_type ) {
			case 'failing':
				/* translators: 1: metric abbreviations, 2: page title, 3: device. */
				$subject = sprintf( __( '%1$s now failing on %2$s (%3$s)', 'vitallens' ), $names, $title, $device );
				$heading = __( 'Now failing', 'vitallens' );
				break;
			case 'regression':
				/* translators: 1: metric abbreviations, 2: page title, 3: device. */
				$subject = sprintf( __( '%1$s getting worse on %2$s (%3$s)', 'vitallens' ), $names, $title, $device );
				$heading = __( 'Already failing, and getting worse', 'vitallens' );
				break;
			case 'headroom':
				/* translators: 1: metric abbreviations, 2: page title, 3: device. */
				$subject = sprintf( __( '%1$s using up its margin on %2$s (%3$s)', 'vitallens' ), $names, $title, $device );
				$heading = __( 'Running out of headroom', 'vitallens' );
				break;
			default:
				/* translators: 1: metric abbreviations, 2: page title, 3: device. */
				$subject = sprintf( __( '%1$s passing again on %2$s (%3$s)', 'vitallens' ), $names, $title, $device );
				$heading = __( 'Passing again', 'vitallens' );
		}

		$rows = array();
		foreach ( $keep as $change ) {
			$metric = $change['metric'];
			$limit  = VitalLens_Thresholds::format( $metric, VitalLens_Thresholds::good_limit( $metric ) );
			$now    = VitalLens_Thresholds::format( $metric, $change['now'] );
			if ( null === $change['was'] ) {
				/* translators: 1: value, 2: the limit. */
				$value = sprintf( __( '%1$s (good up to %2$s)', 'vitallens' ), $now, $limit );
			} else {
				/* translators: 1: earlier value, 2: later value, 3: the limit. */
				$value = sprintf( __( '%1$s → %2$s (good up to %3$s)', 'vitallens' ), VitalLens_Thresholds::format( $metric, $change['was'] ), $now, $limit );
			}
			$rows[] = array( self::metric_name( $metric ), $value );
		}

		$lead = sprintf(
			/* translators: 1: page title, 2: device. */
			__( 'Something changed on %1$s, measured on %2$s.', 'vitallens' ),
			$title,
			$device
		);
		if ( 'failing' === $lead_type ) {
			$lead .= ' ' . sprintf(
				/* translators: %s: what failing means for a visitor. */
				__( 'In practice, %s', 'vitallens' ),
				self::metric_meaning( $keep[0]['metric'] )
			);
		}

		$sent = self::deliver(
			VitalLens_Settings::alert_recipient(),
			$subject,
			self::wrap( $heading, $lead, $rows, self::source_note( $current ), VitalLens_View::detail_url( $tracked->post_id, $tracked->strategy ) )
		);

		if ( $sent ) {
			foreach ( $keep as $change ) {
				set_transient( self::sent_key( $change['type'], $change['metric'], $tracked->id ), 1, DAY_IN_SECONDS );
			}
		}

		/**
		 * Fires after an alert was attempted.
		 *
		 * @param string $type    The most serious kind in the email.
		 * @param object $tracked Tracked row.
		 * @param bool   $sent    Whether wp_mail accepted it.
		 */
		do_action( 'vitallens_alert_sent', $lead_type, $tracked, $sent );

		return $sent;
	}

	/**
	 * Cooldown key for one kind of alert on one metric of one row today.
	 *
	 * "Today" is the site's day, not UTC's.
	 *
	 * @param string $type       Alert type.
	 * @param string $metric     Metric key.
	 * @param int    $tracked_id Row id.
	 * @return string
	 */
	private static function sent_key( $type, $metric, $tracked_id ) {
		return 'vitallens_sent_' . md5( $type . ':' . $metric . ':' . (int) $tracked_id . ':' . wp_date( 'Y-m-d' ) );
	}

	/**
	 * Where the numbers in an email came from, in words.
	 *
	 * @param object $check Check row.
	 * @return string
	 */
	private static function source_note( $check ) {
		switch ( $check->field_source ) {
			case VitalLens_PSI_Client::FIELD_PAGE:
				return __( 'Measured against real visitors to this page over the last 28 days.', 'vitallens' );
			case VitalLens_PSI_Client::FIELD_ORIGIN:
				return __( 'Google has no data for this page on its own, so these figures describe your whole site over the last 28 days.', 'vitallens' );
			default:
				return __( 'Measured by a lab test — Google has no real-user data for this page.', 'vitallens' );
		}
	}

	/**
	 * Remember a page that was failing the first time it was checked.
	 *
	 * @param object $tracked Tracked row.
	 * @return void
	 */
	private static function queue_first_failure( $tracked ) {
		if ( ! empty( VitalLens_Settings::get( 'alert_failing' ) ) ) {
			VitalLens_Store::queue_first_failure( (int) $tracked->id );
		}
	}

	/**
	 * Send the collected first-check failures, when the time is right.
	 *
	 * Waits for the first full pass over everything tracked (two hours at
	 * most), so a new install gets one email listing the problems rather than
	 * one per batch.
	 *
	 * @param bool $force Send now.
	 * @return void
	 */
	public static function flush_digest( $force = false ) {
		if ( ! VitalLens_Store::queued_first_failures() ) {
			return;
		}
		// A scheduled sweep and a manual run can finish at the same moment, and
		// only one of them may send.
		if ( ! VitalLens_Store::lock( 'digest', 10 * MINUTE_IN_SECONDS ) ) {
			return;
		}
		self::send_digest( $force );
		VitalLens_Store::unlock( 'digest' );
	}

	/**
	 * Send the summary. Only ever called while holding the lock.
	 *
	 * @param bool $force Send now.
	 * @return void
	 */
	private static function send_digest( $force ) {
		$queued = VitalLens_Store::queued_first_failures();
		if ( ! $queued ) {
			return;
		}
		$ids = array_keys( $queued );
		if ( empty( VitalLens_Settings::get( 'alert_failing' ) ) ) {
			VitalLens_Store::unqueue_first_failures( $ids );
			return;
		}
		if ( ! $force ) {
			if ( VitalLens_Store::count_unattempted() > 0 && min( $queued ) > time() - 2 * HOUR_IN_SECONDS ) {
				return;
			}
			if ( (int) self::read_fresh( 'vitallens_last_digest' ) > time() - 6 * HOUR_IN_SECONDS ) {
				return;
			}
			if ( (int) self::read_fresh( self::RETRY_OPTION ) > time() ) {
				return;
			}
		}

		// Read again at send time: a page fixed or removed while waiting is
		// not news.
		$failing = self::failing_rows( $ids );
		if ( ! $failing ) {
			VitalLens_Store::unqueue_first_failures( $ids );
			return;
		}

		$failing_pages = count( array_unique( array_column( $failing, 'post_id' ) ) );
		$sent  = self::deliver(
			VitalLens_Settings::alert_recipient(),
			sprintf(
				/* translators: 1: number of pages, 2: site name. */
				_n( '%1$d page is failing Core Web Vitals on %2$s', '%1$d pages are failing Core Web Vitals on %2$s', $failing_pages, 'vitallens' ),
				$failing_pages,
				wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
			),
			self::wrap(
				__( 'Found on the first check', 'vitallens' ),
				__( 'These pages were already outside Google’s “good” range when VitalLens first measured them. From here on you will be told about changes.', 'vitallens' ),
				self::failing_table( $failing ),
				'',
				admin_url( 'admin.php?page=' . VitalLens_Admin::SLUG )
			)
		);

		if ( ! $sent ) {
			// Kept, and tried again in an hour. The six-hour quiet period is for
			// mail that was actually sent.
			update_option( self::RETRY_OPTION, time() + HOUR_IN_SECONDS, false );
			return;
		}
		delete_option( self::RETRY_OPTION );
		update_option( 'vitallens_last_digest', time(), false );
		// Only the pages just reported: one noted while the email was going out
		// has not been.
		VitalLens_Store::unqueue_first_failures( $ids );
	}

	/**
	 * An option as the database has it now, not as this request first saw it.
	 *
	 * @param string $option Option name.
	 * @return mixed
	 */
	private static function read_fresh( $option ) {
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return get_option( $option );
	}

	/**
	 * Tracked rows whose latest check is failing.
	 *
	 * @param int[]|null $only Restrict to these row ids, or null for all.
	 * @return array<int, array{post_id: int, title: string, strategy: string, text: string}>
	 */
	private static function failing_rows( $only = null ) {
		$out = array();
		foreach ( VitalLens_Store::latest_for_all() as $row ) {
			if ( empty( $row->check_id ) || ( null !== $only && ! in_array( (int) $row->tracked_id, $only, true ) ) ) {
				continue;
			}
			$judged = VitalLens_Thresholds::judge( $row );
			if ( ! $judged['failing'] ) {
				continue;
			}
			$parts = array();
			foreach ( $judged['failing'] as $metric ) {
				$parts[] = $metric . ' ' . VitalLens_Thresholds::format( $metric, $judged['values'][ $metric ] );
			}
			$out[] = array(
				'post_id'  => (int) $row->post_id,
				'title'    => VitalLens_Content::title_for( $row->post_id, $row->url ),
				'strategy' => $row->strategy,
				'text'     => implode( ', ', $parts ),
			);
		}
		return $out;
	}

	/**
	 * Failing pages as email table rows.
	 *
	 * @param array $failing From failing_rows().
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function failing_table( $failing ) {
		$rows = array();
		foreach ( array_slice( $failing, 0, 20 ) as $item ) {
			$rows[] = array(
				$item['title'],
				$item['text'] . ' · ' . VitalLens_Content::device_label( $item['strategy'] ),
			);
		}
		if ( count( $failing ) > 20 ) {
			$rows[] = array(
				__( 'And more', 'vitallens' ),
				sprintf(
					/* translators: %d: number of further results not listed. */
					_n( '%d further result on the dashboard', '%d further results on the dashboard', count( $failing ) - 20, 'vitallens' ),
					count( $failing ) - 20
				),
			);
		}
		return $rows;
	}

	/**
	 * Send the current state now, so delivery can be checked.
	 *
	 * @return true|WP_Error
	 */
	public static function send_test() {
		$failing = self::failing_rows();
		$rows    = $failing
			? self::failing_table( $failing )
			: array( array( __( 'Failing pages', 'vitallens' ), __( 'None right now', 'vitallens' ) ) );

		$to   = VitalLens_Settings::alert_recipient();
		$sent = self::deliver(
			$to,
			sprintf(
				/* translators: %s: site name. */
				__( 'VitalLens test email from %s', 'vitallens' ),
				wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
			),
			self::wrap(
				__( 'Test email', 'vitallens' ),
				__( 'If you can read this, alerts from VitalLens reach you. This is where your pages stand at the moment.', 'vitallens' ),
				$rows,
				'',
				admin_url( 'admin.php?page=' . VitalLens_Admin::SLUG )
			)
		);

		if ( $sent ) {
			return true;
		}
		$log = self::recent();
		return new WP_Error( 'vitallens_mail', isset( $log[0]['error'] ) && '' !== $log[0]['error'] ? $log[0]['error'] : '' );
	}

	/**
	 * Hand a message to wp_mail() and record what happened.
	 *
	 * @param string $to      Recipient.
	 * @param string $subject Subject.
	 * @param string $html    Body.
	 * @return bool
	 */
	private static function deliver( $to, $subject, $html ) {
		$error   = '';
		$capture = static function ( $failure ) use ( &$error ) {
			if ( is_wp_error( $failure ) ) {
				$error = $failure->get_error_message();
			}
		};
		add_action( 'wp_mail_failed', $capture );
		$sent = (bool) wp_mail( $to, $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
		remove_action( 'wp_mail_failed', $capture );

		self::remember(
			array(
				'time'    => time(),
				'to'      => (string) $to,
				'subject' => (string) $subject,
				'sent'    => $sent,
				'error'   => $error,
			)
		);

		return $sent;
	}

	/**
	 * Add one line to the log of recent emails.
	 *
	 * Two sends can finish together, and this log is how the owner finds out
	 * whether either one left, so writers take turns.
	 *
	 * @param array $entry Line to add.
	 * @return void
	 */
	private static function remember( $entry ) {
		$held = VitalLens_Store::lock( 'log', MINUTE_IN_SECONDS );
		for ( $tries = 0; ! $held && $tries < 100; ++$tries ) {
			usleep( 20000 );
			$held = VitalLens_Store::lock( 'log', MINUTE_IN_SECONDS );
		}

		$log = self::read_fresh( self::LOG_OPTION );
		$log = is_array( $log ) ? $log : array();
		array_unshift( $log, $entry );
		update_option( self::LOG_OPTION, array_slice( $log, 0, 20 ), false );

		if ( $held ) {
			VitalLens_Store::unlock( 'log' );
		}
	}

	/**
	 * The last emails, newest first.
	 *
	 * @return array<int, array{time: int, to: string, subject: string, sent: bool, error: string}>
	 */
	public static function recent() {
		$log = get_option( self::LOG_OPTION, array() );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Put the copy into an email that survives a mail client.
	 *
	 * Tables and inline styles on purpose: this is the only layout that holds
	 * up across Outlook, Gmail and Apple Mail without a build step.
	 *
	 * @param string $heading Small heading.
	 * @param string $lead    One or two sentences.
	 * @param array  $rows    Label and value pairs.
	 * @param string $note    Where the figures came from.
	 * @param string $link    Where the button goes.
	 * @return string
	 */
	private static function wrap( $heading, $lead, $rows, $note, $link ) {
		$table = '';
		foreach ( $rows as $row ) {
			$table .= '<tr>'
				. '<td style="padding:8px 16px 8px 0;font-size:14px;color:#5c5f72;vertical-align:top;">' . esc_html( $row[0] ) . '</td>'
				. '<td style="padding:8px 0;font-size:14px;color:#14141c;font-weight:600;">' . esc_html( $row[1] ) . '</td>'
				. '</tr>';
		}

		return '<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;max-width:560px;margin:0 auto;padding:28px 24px;color:#14141c;">'
			. '<div style="font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#8d90a1;margin-bottom:10px;">'
			. esc_html( $heading ) . '</div>'
			. '<p style="font-size:15px;line-height:1.6;color:#5c5f72;margin:0 0 18px;">' . esc_html( $lead ) . '</p>'
			. '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;margin:0 0 18px;">' . $table . '</table>'
			. ( $note ? '<p style="font-size:12px;color:#8d90a1;margin:0 0 20px;line-height:1.6;">' . esc_html( $note ) . '</p>' : '' )
			. '<a href="' . esc_url( $link ) . '" style="display:inline-block;background:#4f46e5;color:#fff;font-size:14px;font-weight:600;text-decoration:none;padding:12px 20px;border-radius:10px;">'
			. esc_html__( 'Open VitalLens', 'vitallens' ) . '</a>'
			. '<p style="font-size:11px;color:#8d90a1;margin:22px 0 0;line-height:1.6;">'
			. esc_html__( 'You are getting this because alerts are switched on in VitalLens settings.', 'vitallens' )
			. '</p></div>';
	}

	/**
	 * Check whether the schedule has stopped, and say so once a week.
	 *
	 * Every other alert fires on a change. This one fires on the absence of
	 * one. It runs after a sweep and also when wp-admin is loaded: a schedule
	 * that has died runs no sweep, so a check made only there could never
	 * report the thing it exists for.
	 *
	 * @return void
	 */
	public static function check_stalled() {
		if ( empty( VitalLens_Settings::get( 'alert_stalled' ) ) || ! VitalLens_Settings::has_key() ) {
			return;
		}
		if ( ! VitalLens_Plugin::is_overdue() ) {
			return;
		}

		$since = VitalLens_Plugin::seconds_since_sweep();
		$last  = null === $since
			? __( 'never', 'vitallens' )
			: sprintf(
				/* translators: %s: human-readable duration. */
				__( '%s ago', 'vitallens' ),
				human_time_diff( time() - $since, time() )
			);

		// Claimed before sending, and held for a week: this exists to break a
		// silence once, not to nag, a failing mail server must not be retried on
		// every admin page, and admin requests arriving together must not each
		// send it.
		if ( ! VitalLens_Store::lock( 'stalled', WEEK_IN_SECONDS ) ) {
			return;
		}

		self::deliver(
			VitalLens_Settings::alert_recipient(),
			sprintf(
				/* translators: %s: site name. */
				__( 'VitalLens has stopped checking %s', 'vitallens' ),
				wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
			),
			self::wrap(
				__( 'Monitoring needs attention', 'vitallens' ),
				__( 'No scheduled check has completed in twice the interval you chose. No news is not good news here: nothing is being watched, so a regression could pass unnoticed.', 'vitallens' ),
				array(
					array( __( 'Last scheduled run', 'vitallens' ), $last ),
					array( __( 'Most likely cause', 'vitallens' ), __( 'WP-Cron has not fired — the site may be too quiet for it', 'vitallens' ) ),
				),
				'',
				admin_url( 'admin.php?page=' . VitalLens_Admin::SLUG . '-settings' )
			)
		);
	}

	/**
	 * A metric's full name.
	 *
	 * @param string $metric Metric key.
	 * @return string
	 */
	public static function metric_name( $metric ) {
		$names = array(
			'LCP'  => __( 'Largest Contentful Paint', 'vitallens' ),
			'INP'  => __( 'Interaction to Next Paint', 'vitallens' ),
			'CLS'  => __( 'Cumulative Layout Shift', 'vitallens' ),
			'TBT'  => __( 'Total Blocking Time', 'vitallens' ),
			'FCP'  => __( 'First Contentful Paint', 'vitallens' ),
			'TTFB' => __( 'Time to First Byte', 'vitallens' ),
			'SI'   => __( 'Speed Index', 'vitallens' ),
		);
		return isset( $names[ $metric ] ) ? $names[ $metric ] : $metric;
	}

	/**
	 * What a failing metric means for a visitor, in plain words.
	 *
	 * @param string $metric Metric key.
	 * @return string
	 */
	public static function metric_meaning( $metric ) {
		$meanings = array(
			'LCP'  => __( 'the main content takes too long to appear.', 'vitallens' ),
			'INP'  => __( 'the page feels slow to respond when tapped or clicked.', 'vitallens' ),
			'CLS'  => __( 'the layout moves around while the page loads.', 'vitallens' ),
			'TBT'  => __( 'the page cannot respond while scripts are running.', 'vitallens' ),
			'FCP'  => __( 'the page stays blank longer than it should.', 'vitallens' ),
			'TTFB' => __( 'the server is slow to start responding.', 'vitallens' ),
		);
		return isset( $meanings[ $metric ] ) ? $meanings[ $metric ] : __( 'visitors experience slower performance.', 'vitallens' );
	}
}
