<?php
/**
 * Next-run calculation for scheduled recipes, in the site's time zone.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Schedule maths. Modes: once, interval, weekly, monthly.
 */
final class AutoAny_Schedule {

	/**
	 * Seconds per interval unit.
	 *
	 * @return array
	 */
	public static function units() {
		return array(
			'minutes' => MINUTE_IN_SECONDS,
			'hours'   => HOUR_IN_SECONDS,
			'days'    => DAY_IN_SECONDS,
			'weeks'   => WEEK_IN_SECONDS,
		);
	}

	/**
	 * Parse "Y-m-d H:i" in the site time zone.
	 *
	 * @param string $value Date/time.
	 * @return int|null Timestamp.
	 */
	public static function parse_local( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		try {
			$dt = new DateTimeImmutable( $value, wp_timezone() );
		} catch ( Exception $e ) {
			return null;
		}
		return $dt->getTimestamp();
	}

	/**
	 * Next run strictly after $after, or null if the schedule has ended.
	 *
	 * @param array $a     Trigger args.
	 * @param int   $after Timestamp.
	 * @return int|null
	 */
	public static function next( array $a, $after ) {
		$mode  = isset( $a['mode'] ) ? $a['mode'] : 'interval';
		$tz    = wp_timezone();
		$wall  = 'once' === $mode ? null : self::start_wall( isset( $a['start'] ) ? $a['start'] : '' );
		$start = $wall ? self::local_timestamp( $wall[0], $wall[1], $wall[2], $tz, $wall[3] ) : self::parse_local( isset( $a['start'] ) ? $a['start'] : '' );
		$until = self::parse_local( isset( $a['until'] ) ? $a['until'] : '' );
		$next  = null;

		if ( $start && $start > $after && 'once' !== $mode && 'interval' !== $mode ) {
			$after = $start - 1; // Weekly/monthly: first occurrence on or after the start date.
		}

		switch ( $mode ) {
			case 'once':
				$next = ( $start && $start > $after ) ? $start : null;
				break;

			case 'interval':
				$units = self::units();
				$unit  = isset( $a['unit'], $units[ $a['unit'] ] ) ? $a['unit'] : 'days';
				$every = max( 1, min( 100000, (int) ( isset( $a['every'] ) ? $a['every'] : 1 ) ) ); // Keeps minutes/hours an int timestamp.
				$base  = $start ? $start : $after;
				if ( $base > $after ) {
					$next = $base;
				} elseif ( 'days' === $unit || 'weeks' === $unit ) {
					// Whole calendar days in the site time zone, so the time of day survives daylight-saving changes.
					$next = self::next_calendar( $base, $every * ( 'weeks' === $unit ? 7 : 1 ), $after, $tz, $start ? $wall : null );
				} else {
					$step = max( 5 * MINUTE_IN_SECONDS, $every * $units[ $unit ] );
					$n    = (int) floor( ( $after - $base ) / $step ) + 1;
					$next = $base + $n * $step;
				}
				break;

			case 'weekly':
				$days = isset( $a['days'] ) ? array_map( 'intval', (array) $a['days'] ) : array();
				if ( empty( $days ) ) {
					return null;
				}
				list( $h, $m ) = self::hm( isset( $a['time'] ) ? $a['time'] : '03:00' );
				$day           = self::calendar_date( $after, $tz );
				for ( $i = 0; $i <= 7; $i++ ) {
					$date = $day->modify( '+' . $i . ' days' );
					if ( ! in_array( (int) $date->format( 'w' ), $days, true ) ) {
						continue;
					}
					// The time of day is applied to each date in turn, so a clock change never carries over to later runs.
					$candidate = self::local_timestamp( $date, $h, $m, $tz );
					if ( $candidate > $after ) {
						$next = $candidate;
						break;
					}
				}
				break;

			case 'monthly':
				$dom           = max( 1, min( 31, (int) ( isset( $a['day_of_month'] ) ? $a['day_of_month'] : 1 ) ) );
				list( $h, $m ) = self::hm( isset( $a['time'] ) ? $a['time'] : '03:00' );
				$month         = self::calendar_date( $after, $tz )->modify( 'first day of this month' );
				for ( $i = 0; $i <= 12; $i++ ) {
					$first     = $month->modify( '+' . $i . ' months' );
					$day       = min( $dom, (int) $first->format( 't' ) ); // Day 29-31 in a shorter month: its last day.
					$candidate = self::local_timestamp( $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), $day ), $h, $m, $tz );
					if ( $candidate > $after ) {
						$next = $candidate;
						break;
					}
				}
				break;
		}

		if ( $next && $until && $next > $until ) {
			return null;
		}
		return $next;
	}

	/**
	 * Next run of an "every N days" schedule: whole calendar days from the first run, at the same time of day.
	 *
	 * @param int          $base  First run (timestamp).
	 * @param int|float    $days  Days between runs.
	 * @param int          $after Timestamp the result must be later than.
	 * @param DateTimeZone $tz    Site time zone.
	 * @return int|null
	 */
	private static function next_calendar( $base, $days, $after, DateTimeZone $tz, $wall = null ) {
		$days  = (int) min( 1000000, $days ); // Keeps the date arithmetic in range for absurd values.
		$first = ( new DateTimeImmutable( '@' . $base ) )->setTimezone( $tz );
		$date  = $wall ? $wall[0] : self::calendar_date( $base, $tz );
		$hms   = $wall ? array( $wall[1], $wall[2], $wall[3] ) : array( (int) $first->format( 'G' ), (int) $first->format( 'i' ), (int) $first->format( 's' ) );
		// A period is N x 24 hours give or take a clock change: estimate how many have passed, then step forward.
		$count = max( 0, (int) floor( ( $after - $base ) / ( $days * DAY_IN_SECONDS ) ) - 1 );
		for ( $i = 0; $i < 5; $i++ ) {
			$candidate = self::local_timestamp( $date->modify( '+' . ( ( $count + $i ) * $days ) . ' days' ), $hms[0], $hms[1], $tz, $hms[2] );
			if ( $candidate > $after ) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * Wall-clock reading of a plain "Y-m-d H:i[:s]" start: array( date, hour, minute, second ), or null for anything else.
	 *
	 * @param string $value Date/time.
	 * @return array|null
	 */
	private static function start_wall( $value ) {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})[ T](\d{1,2}):(\d{2})(?::(\d{2}))?$/', trim( (string) $value ), $p ) || ! checkdate( (int) $p[2], (int) $p[3], (int) $p[1] ) || (int) $p[4] > 23 || (int) $p[5] > 59 || ( isset( $p[6] ) && (int) $p[6] > 59 ) ) {
			return null;
		}
		return array( new DateTimeImmutable( $p[1] . '-' . $p[2] . '-' . $p[3], new DateTimeZone( 'UTC' ) ), (int) $p[4], (int) $p[5], isset( $p[6] ) ? (int) $p[6] : 0 );
	}

	/**
	 * The calendar date a timestamp falls on in a time zone, held as midnight UTC so date arithmetic never meets a clock change.
	 *
	 * @param int          $timestamp Timestamp.
	 * @param DateTimeZone $tz        Time zone.
	 * @return DateTimeImmutable
	 */
	private static function calendar_date( $timestamp, DateTimeZone $tz ) {
		return new DateTimeImmutable( ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $tz )->format( 'Y-m-d' ), new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Timestamp of a time of day on a calendar date in a time zone.
	 *
	 * A time the clocks skip (spring forward) gives the first valid moment after the gap;
	 * a time that happens twice (fall back) gives its first occurrence.
	 *
	 * @param DateTimeImmutable $date Calendar date, from calendar_date().
	 * @param int               $h    Hour.
	 * @param int               $m    Minute.
	 * @param DateTimeZone      $tz   Time zone.
	 * @param int               $s    Second.
	 * @return int
	 */
	private static function local_timestamp( DateTimeImmutable $date, $h, $m, DateTimeZone $tz, $s = 0 ) {
		$naive = gmmktime( $h, $m, $s, (int) $date->format( 'n' ), (int) $date->format( 'j' ), (int) $date->format( 'Y' ) );
		$early = $tz->getOffset( new DateTimeImmutable( '@' . ( $naive - DAY_IN_SECONDS ) ) );
		$late  = $tz->getOffset( new DateTimeImmutable( '@' . ( $naive + DAY_IN_SECONDS ) ) );
		$found = array();
		foreach ( array( $early, $late ) as $offset ) {
			if ( $tz->getOffset( new DateTimeImmutable( '@' . ( $naive - $offset ) ) ) === $offset ) {
				$found[] = $naive - $offset;
			}
		}
		if ( $found ) {
			return min( $found );
		}
		// The time does not exist on this date: find the moment the clocks change.
		$lo  = $naive - max( $early, $late );
		$hi  = $naive - min( $early, $late );
		$old = $tz->getOffset( new DateTimeImmutable( '@' . $lo ) );
		while ( $hi - $lo > 1 ) {
			$mid = $lo + intdiv( $hi - $lo, 2 );
			if ( $tz->getOffset( new DateTimeImmutable( '@' . $mid ) ) === $old ) {
				$lo = $mid;
			} else {
				$hi = $mid;
			}
		}
		return $hi;
	}

	/**
	 * Human summary, e.g. "Every 3 days" or "Sun, Wed at 03:00".
	 *
	 * @param array $a Trigger args.
	 * @return string
	 */
	public static function describe( array $a ) {
		$mode = isset( $a['mode'] ) ? $a['mode'] : 'interval';
		switch ( $mode ) {
			case 'once':
				/* translators: %s: date and time. */
				return sprintf( __( 'Once on %s', 'perforks-workflow-automations' ), isset( $a['start'] ) ? $a['start'] : '?' );
			case 'weekly':
				global $wp_locale;
				$names = array();
				foreach ( (array) ( isset( $a['days'] ) ? $a['days'] : array() ) as $d ) {
					$names[] = $wp_locale ? $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( (int) $d ) ) : (string) $d;
				}
				/* translators: 1: weekdays, 2: time. */
				return sprintf( __( 'Every %1$s at %2$s', 'perforks-workflow-automations' ), implode( ', ', $names ), isset( $a['time'] ) ? $a['time'] : '03:00' );
			case 'monthly':
				/* translators: 1: day of month, 2: time. */
				return sprintf( __( 'Monthly on day %1$d at %2$s', 'perforks-workflow-automations' ), (int) ( isset( $a['day_of_month'] ) ? $a['day_of_month'] : 1 ), isset( $a['time'] ) ? $a['time'] : '03:00' );
			default:
				$unit = isset( $a['unit'] ) ? $a['unit'] : 'days';
				$n    = max( 1, min( 100000, (int) ( isset( $a['every'] ) ? $a['every'] : 1 ) ) );
				switch ( $unit ) {
					case 'minutes':
						$n = max( 5, $n ); // The same floor next() applies.
						/* translators: %d: number of minutes. */
						$text = sprintf( _n( 'Every %d minute', 'Every %d minutes', $n, 'perforks-workflow-automations' ), $n );
						break;
					case 'hours':
						/* translators: %d: number of hours. */
						$text = sprintf( _n( 'Every %d hour', 'Every %d hours', $n, 'perforks-workflow-automations' ), $n );
						break;
					case 'weeks':
						/* translators: %d: number of weeks. */
						$text = sprintf( _n( 'Every %d week', 'Every %d weeks', $n, 'perforks-workflow-automations' ), $n );
						break;
					default:
						/* translators: %d: number of days. */
						$text = sprintf( _n( 'Every %d day', 'Every %d days', $n, 'perforks-workflow-automations' ), $n );
				}
				if ( ! empty( $a['start'] ) ) {
					/* translators: 1: interval such as "Every 3 days", 2: date and time of the first run. */
					$text = sprintf( __( '%1$s, from %2$s', 'perforks-workflow-automations' ), $text, $a['start'] );
				}
				return $text;
		}
	}

	/**
	 * Parse "HH:MM".
	 *
	 * @param string $time Time.
	 * @return int[]
	 */
	private static function hm( $time ) {
		if ( preg_match( '/^(\d{1,2}):(\d{2})$/', trim( (string) $time ), $m ) ) {
			return array( min( 23, (int) $m[1] ), min( 59, (int) $m[2] ) );
		}
		return array( 3, 0 );
	}
}
