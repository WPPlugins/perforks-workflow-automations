<?php
/**
 * Run history.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the runs and run_steps tables.
 */
final class AutoAny_Log {

	/**
	 * Start a run.
	 *
	 * @param int    $recipe_id Recipe.
	 * @param string $label     Trigger label.
	 * @param array  $context   Context.
	 * @param string $status    Optional. First status: 'running', or 'queued' for a run that waits for its background job.
	 * @return int Run id.
	 */
	public static function create_run( $recipe_id, $label, array $context, $status = 'running' ) {
		global $wpdb;
		if ( ! AutoAny_DB::ready() ) {
			return 0; // The tables could not be created; the admin screens say why.
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
			AutoAny_DB::runs(),
			array(
				'recipe_id'     => (int) $recipe_id,
				'trigger_label' => self::text( mb_substr( (string) $label, 0, 190 ), AutoAny_DB::runs(), 'trigger_label', 191 ),
				'status'        => (string) $status,
				'context'       => wp_json_encode( $context ),
				'started_at'    => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update a run.
	 *
	 * @param int   $run_id Run.
	 * @param array $fields status, label, context (array), error, finished (bool).
	 * @return int|false Rows changed, or false when the database refused the write.
	 */
	public static function update_run( $run_id, array $fields ) {
		global $wpdb;
		$data = array();
		if ( isset( $fields['status'] ) ) {
			$data['status'] = $fields['status'];
		}
		if ( isset( $fields['label'] ) ) {
			$data['trigger_label'] = self::text( mb_substr( (string) $fields['label'], 0, 190 ), AutoAny_DB::runs(), 'trigger_label', 191 );
		}
		if ( isset( $fields['context'] ) ) {
			$data['context'] = wp_json_encode( $fields['context'] );
		}
		if ( array_key_exists( 'error', $fields ) ) {
			$data['error'] = self::text( $fields['error'], AutoAny_DB::runs(), 'error', 65535 );
		}
		if ( ! empty( $fields['finished'] ) ) {
			$data['finished_at'] = current_time( 'mysql', true );
		}
		if ( ! $data ) {
			return 0;
		}
		$result = $wpdb->update( AutoAny_DB::runs(), $data, array( 'id' => (int) $run_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		if ( false === $result && isset( $data['error'] ) && ( isset( $data['status'] ) || isset( $data['finished_at'] ) ) ) {
			// The error text was refused: the status must still change, or the run would show as running for ever.
			$result = $wpdb->update( AutoAny_DB::runs(), array_intersect_key( $data, array_flip( array( 'status', 'finished_at' ) ) ), array( 'id' => (int) $run_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		}
		return $result;
	}

	/**
	 * Text that the database accepts: valid UTF-8 and short enough for a text column. Error texts come from other
	 * plugins and servers, and one bad byte would make the database refuse the whole write.
	 *
	 * @param mixed  $value  Text.
	 * @param string $table  Table.
	 * @param string $column Column.
	 * @param int    $bytes  Maximum length in bytes (the column's size).
	 * @return string
	 */
	private static function text( $value, $table, $column, $bytes ) {
		global $wpdb;
		$value = (string) $value;
		// mb_scrub() first: before WordPress 6.9, wp_check_invalid_utf8() strips with iconv(), which fails on PHP 8.
		if ( function_exists( 'mb_scrub' ) ) {
			$value = mb_scrub( $value, 'UTF-8' );
		} else {
			$clean = wp_check_invalid_utf8( $value, true );
			$value = is_string( $clean ) && '' !== $clean ? $clean : (string) preg_replace( '/[^\x09\x0A\x0D\x20-\x7E]/', '?', $value );
		}
		$value = autoany_cut( $value, $bytes );
		// What the column's character set cannot hold (e.g. emoji in an old utf8 table) is removed as the database would.
		$fit = $wpdb->strip_invalid_text_for_column( $table, $column, $value );
		return is_string( $fit ) ? $fit : $value;
	}

	/**
	 * Take a queued run for its background job. The status changes only if it is still 'queued', so two jobs can
	 * never start the same run.
	 *
	 * @param int $run_id Run.
	 * @return bool True when this call changed the run from 'queued' to 'running'.
	 */
	public static function claim_run( $run_id ) {
		global $wpdb;
		$changed = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			AutoAny_DB::runs(),
			array( 'status' => 'running' ),
			array(
				'id'     => (int) $run_id,
				'status' => 'queued',
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
		return 1 === (int) $changed;
	}

	/**
	 * Get a run.
	 *
	 * @param int $run_id Run.
	 * @return array|null
	 */
	public static function get_run( $run_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', AutoAny_DB::runs(), (int) $run_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		if ( ! $row ) {
			return null;
		}
		$row['context'] = json_decode( (string) $row['context'], true );
		if ( ! is_array( $row['context'] ) ) {
			$row['context'] = array();
		}
		return $row;
	}

	/**
	 * Record a step.
	 *
	 * @param int    $run_id   Run.
	 * @param int    $index    Step index.
	 * @param string $action   Action id.
	 * @param string $status   success|failed|skipped.
	 * @param string $message  Message.
	 * @param mixed  $output   Output.
	 * @param int    $duration Milliseconds.
	 */
	public static function add_step( $run_id, $index, $action, $status, $message, $output = null, $duration = 0 ) {
		global $wpdb;
		if ( ! AutoAny_DB::ready() ) {
			return;
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
			AutoAny_DB::steps(),
			array(
				'run_id'      => (int) $run_id,
				'step_index'  => (int) $index,
				'action'      => (string) $action,
				'status'      => (string) $status,
				'message'     => self::text( $message, AutoAny_DB::steps(), 'message', 65535 ),
				'output'      => null === $output ? null : wp_json_encode( $output ),
				'duration_ms' => (int) $duration,
				'created_at'  => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
	}

	/**
	 * Steps of a run.
	 *
	 * @param int $run_id Run.
	 * @return array[]
	 */
	public static function steps( $run_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d ORDER BY id ASC', AutoAny_DB::steps(), (int) $run_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
	}

	/**
	 * Recent runs.
	 *
	 * @param int $limit     Limit.
	 * @param int $recipe_id Optional recipe filter.
	 * @return array[]
	 */
	public static function recent( $limit = 50, $recipe_id = 0 ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table.
		if ( $recipe_id ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, recipe_id, trigger_label, status, error, started_at, finished_at FROM %i WHERE recipe_id = %d ORDER BY id DESC LIMIT %d', AutoAny_DB::runs(), (int) $recipe_id, (int) $limit ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, recipe_id, trigger_label, status, error, started_at, finished_at FROM %i ORDER BY id DESC LIMIT %d', AutoAny_DB::runs(), (int) $limit ), ARRAY_A );
		}
		// phpcs:enable
		return (array) $rows;
	}

	/**
	 * Runs for the Logs screen, newest first, optionally for one recipe and/or one status.
	 *
	 * @param int    $recipe_id Recipe (0 = all).
	 * @param string $status    Status ('' = all).
	 * @param int    $limit     Rows.
	 * @param int    $offset    Offset.
	 * @return array[]
	 */
	public static function find( $recipe_id, $status, $limit, $offset ) {
		global $wpdb;
		// One fixed query: the "0 / ''" tests switch a filter off.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$wpdb->prepare(
				'SELECT id, recipe_id, trigger_label, status, error, started_at, finished_at FROM %i WHERE ( %d = 0 OR recipe_id = %d ) AND ( %s = \'\' OR status = %s ) ORDER BY id DESC LIMIT %d OFFSET %d',
				AutoAny_DB::runs(),
				(int) $recipe_id,
				(int) $recipe_id,
				(string) $status,
				(string) $status,
				max( 1, (int) $limit ),
				max( 0, (int) $offset )
			),
			ARRAY_A
		);
		return (array) $rows;
	}

	/**
	 * Number of runs for the Logs screen filters.
	 *
	 * @param int    $recipe_id Recipe (0 = all).
	 * @param string $status    Status ('' = all).
	 * @return int
	 */
	public static function count( $recipe_id, $status ) {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ( %d = 0 OR recipe_id = %d ) AND ( %s = \'\' OR status = %s )', AutoAny_DB::runs(), (int) $recipe_id, (int) $recipe_id, (string) $status, (string) $status )
		);
	}

	/**
	 * Per recipe: number of runs by status, the last run and the last failure.
	 *
	 * @return array recipe_id => array( counts => status => n, total, last => run row, last_failure => run row|null )
	 */
	public static function summary() {
		global $wpdb;
		$table = AutoAny_DB::runs();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table.
		$counts   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT recipe_id, status, COUNT(*) AS n FROM %i GROUP BY recipe_id, status', $table ), ARRAY_A );
		$last     = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT r.id, r.recipe_id, r.status, r.error, r.started_at FROM %i r INNER JOIN ( SELECT recipe_id, MAX(id) AS mid FROM %i GROUP BY recipe_id ) m ON r.id = m.mid', $table, $table ), ARRAY_A );
		$failures = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT r.id, r.recipe_id, r.status, r.error, r.started_at FROM %i r INNER JOIN ( SELECT recipe_id, MAX(id) AS mid FROM %i WHERE status = %s GROUP BY recipe_id ) m ON r.id = m.mid', $table, $table, 'failed' ), ARRAY_A );
		// phpcs:enable
		$out = array();
		foreach ( $counts as $row ) {
			$rid = (int) $row['recipe_id'];
			if ( ! isset( $out[ $rid ] ) ) {
				$out[ $rid ] = array(
					'counts'       => array(),
					'total'        => 0,
					'last'         => null,
					'last_failure' => null,
				);
			}
			$out[ $rid ]['counts'][ $row['status'] ] = (int) $row['n'];
			$out[ $rid ]['total']                   += (int) $row['n'];
		}
		foreach ( $last as $row ) {
			if ( isset( $out[ (int) $row['recipe_id'] ] ) ) {
				$out[ (int) $row['recipe_id'] ]['last'] = $row;
			}
		}
		foreach ( $failures as $row ) {
			if ( isset( $out[ (int) $row['recipe_id'] ] ) ) {
				$out[ (int) $row['recipe_id'] ]['last_failure'] = $row;
			}
		}
		return $out;
	}

	/**
	 * What a run's steps reported, for a one-line result: the number of steps and the last step's message.
	 *
	 * @param int $run_id Run.
	 * @return array count, message, status (of the last step)
	 */
	public static function step_summary( $run_id ) {
		global $wpdb;
		$table = AutoAny_DB::steps();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table.
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE run_id = %d', $table, (int) $run_id ) );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT status, message FROM %i WHERE run_id = %d ORDER BY step_index DESC, id DESC LIMIT 1', $table, (int) $run_id ), ARRAY_A );
		// phpcs:enable
		return array(
			'count'   => $count,
			'message' => $row ? (string) $row['message'] : '',
			'status'  => $row ? (string) $row['status'] : '',
		);
	}

	/**
	 * Last run of a recipe.
	 *
	 * @param int $recipe_id Recipe.
	 * @return array|null
	 */
	public static function last_for( $recipe_id ) {
		$rows = self::recent( 1, $recipe_id );
		return $rows ? $rows[0] : null;
	}

	/**
	 * Running/waiting runs of a recipe. Runs that are still 'queued' have not started, so they are never listed.
	 *
	 * @param int  $recipe_id    Recipe.
	 * @param bool $running_only Optional. Only the runs that are executing now, not those waiting in a delay.
	 * @return int[]
	 */
	public static function open_runs( $recipe_id, $running_only = false ) {
		global $wpdb;
		if ( $running_only ) {
			return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE recipe_id = %d AND status = 'running'", AutoAny_DB::runs(), (int) $recipe_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		}
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE recipe_id = %d AND status IN ('running','waiting')", AutoAny_DB::runs(), (int) $recipe_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
	}

	/**
	 * End every run that is still queued, running or waiting (used when the plugin is deactivated and its jobs are
	 * removed). No notification is sent.
	 *
	 * @param string $message Why the runs ended.
	 * @return int Number of runs changed.
	 */
	public static function cancel_open( $message ) {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'cancelled', error = %s, finished_at = %s WHERE status IN ('queued','running','waiting')", AutoAny_DB::runs(), (string) $message, current_time( 'mysql', true ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
	}

	/**
	 * Delete runs older than the retention period. Only runs that are executing or waiting in a delay are kept;
	 * old 'queued' runs whose job never came go like finished ones.
	 */
	public static function cleanup() {
		global $wpdb;
		self::close_orphans();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) AutoAny_Settings::get( 'log_days' ) * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom tables.
		$wpdb->query( $wpdb->prepare( "DELETE s FROM %i s INNER JOIN %i r ON r.id = s.run_id WHERE r.started_at < %s AND r.status NOT IN ('running','waiting')", AutoAny_DB::steps(), AutoAny_DB::runs(), $cutoff ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE started_at < %s AND status NOT IN ('running','waiting')", AutoAny_DB::runs(), $cutoff ) );
		// phpcs:enable
	}

	/**
	 * Close runs that nothing will continue: a waiting run whose resume job no longer exists (removed in Tools >
	 * Scheduled Actions, or never saved), and a running run whose process ended without closing it (a WP-CLI run that
	 * was killed). No email is sent: a backlog of such rows must not flood the inbox.
	 */
	private static function close_orphans() {
		global $wpdb;
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT r.id, r.status, r.started_at, MAX(s.step_index) AS last_step, MAX(s.created_at) AS last_at FROM %i r LEFT JOIN %i s ON s.run_id = r.id WHERE r.status IN ('running','waiting') GROUP BY r.id, r.status, r.started_at ORDER BY r.id ASC LIMIT %d", AutoAny_DB::runs(), AutoAny_DB::steps(), 200 ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom tables.
		foreach ( (array) $rows as $row ) {
			$last = strtotime( ( $row['last_at'] ? $row['last_at'] : $row['started_at'] ) . ' UTC' );
			$age  = $last ? time() - $last : 0;
			if ( 'waiting' === $row['status'] ) {
				// The wait step is the last one logged; its job continues at the next step. Young rows are left alone,
				// because the status is written while the job is being saved.
				if ( $age < HOUR_IN_SECONDS || null === $row['last_step'] || as_has_scheduled_action( 'autoany_resume', array( (int) $row['id'], (int) $row['last_step'] + 1 ), AUTOANY_GROUP ) ) {
					continue;
				}
				self::update_run(
					(int) $row['id'],
					array(
						'status'   => 'cancelled',
						'error'    => __( 'The background job of this run no longer exists.', 'perforks-workflow-automations' ),
						'finished' => true,
					)
				);
			} elseif ( $age >= DAY_IN_SECONDS && ! AutoAny_Runner::is_alive( (int) $row['id'] ) ) {
				self::update_run(
					(int) $row['id'],
					array(
						'status'   => 'failed',
						'error'    => __( 'The process that ran this run ended before the run finished.', 'perforks-workflow-automations' ),
						'finished' => true,
					)
				);
			}
		}
	}
}
