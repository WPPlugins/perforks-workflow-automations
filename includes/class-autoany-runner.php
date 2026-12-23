<?php
/**
 * Executes recipes step by step.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs a recipe: conditions → steps (with delays) → result → notification.
 */
final class AutoAny_Runner {

	/**
	 * Nesting depth (a step can fire hooks that trigger other recipes).
	 *
	 * @var int
	 */
	public static $depth = 0;

	/**
	 * Recipes currently executing in this request (a recipe never re-triggers itself).
	 *
	 * @var int[]
	 */
	public static $running = array();

	const MAX_DEPTH = 3;

	/**
	 * How many recipes in a row led to the run that is executing now (carried from one background job to the next).
	 *
	 * @var int
	 */
	public static $chain = 0;

	/**
	 * A recipe may start another, which may start a third; a longer chain is a loop.
	 */
	const MAX_CHAIN = 3;

	/**
	 * The run this process is executing now (0 when none). Lets a crash report find the right run.
	 *
	 * @var int
	 */
	public static $current_run = 0;

	/**
	 * Index of the step whose action is executing now (-1 between steps).
	 *
	 * @var int
	 */
	private static $current_step = -1;

	/**
	 * Start a run of a recipe.
	 *
	 * @param int    $recipe_id Recipe.
	 * @param array  $trigger   Trigger data for the context.
	 * @param string $label     Label for the log.
	 * @param int    $run_id    Optional. A run that was queued earlier (see AutoAny_Plugin::queue_run()): its row is reused instead of a new one.
	 * @return int Run id, or 0 if not started.
	 */
	public static function start( $recipe_id, array $trigger, $label = '', $run_id = 0 ) {
		$run_id = (int) $run_id;
		if ( ! AutoAny_DB::ready() ) {
			return 0; // Nothing runs without the log tables; the admin screens say why.
		}
		$recipe = AutoAny_Recipes::get( $recipe_id );
		if ( ! $recipe || 'publish' !== $recipe['status'] ) {
			if ( $run_id > 0 ) {
				// The run was queued while the recipe was active: close its row, it is not a failure.
				self::finish( $run_id, 'cancelled', $recipe ? __( 'The recipe was paused before the run finished.', 'perforks-workflow-automations' ) : __( 'The recipe no longer exists.', 'perforks-workflow-automations' ) );
			}
			return 0;
		}

		$context = self::base_context( $recipe, $trigger );

		if ( $run_id > 0 ) {
			$fields = array(
				'status'  => 'running',
				'context' => $context,
			);
			if ( '' !== (string) $label ) {
				$fields['label'] = $label;
			}
			AutoAny_Log::update_run( $run_id, $fields );
		} else {
			$run_id = AutoAny_Log::create_run( $recipe['id'], $label ? $label : AutoAny_Recipes::describe_trigger( $recipe ), $context );
		}
		self::$current_run = (int) $run_id;

		if ( ! self::conditions_pass( $recipe['data']['conditions'], $context ) ) {
			self::$current_run = 0;
			AutoAny_Log::update_run(
				$run_id,
				array(
					'status'   => 'skipped',
					'error'    => __( 'Conditions not met.', 'perforks-workflow-automations' ),
					'finished' => true,
				)
			);
			return $run_id;
		}

		self::execute( $run_id, 0 );
		return $run_id;
	}

	/**
	 * The data every run starts with: trigger, recipe, site and date.
	 *
	 * @param array $recipe  Recipe (id, name).
	 * @param array $trigger Trigger data.
	 * @return array
	 */
	public static function base_context( array $recipe, array $trigger ) {
		return array(
			'trigger' => $trigger,
			'recipe'  => array(
				'id'   => isset( $recipe['id'] ) ? (int) $recipe['id'] : 0,
				'name' => isset( $recipe['name'] ) ? (string) $recipe['name'] : '',
			),
			'site'    => array(
				'name'        => get_bloginfo( 'name' ),
				'url'         => home_url( '/' ),
				'admin_url'   => admin_url(),
				'admin_email' => get_option( 'admin_email' ),
			),
			'date'    => array(
				'now'       => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
				'date'      => wp_date( 'Y-m-d' ),
				'time'      => wp_date( 'H:i' ),
				'timestamp' => time(),
			),
			'steps'   => array(),
		);
	}

	/**
	 * Execute steps of a run starting at $from (used for the first pass and after delays).
	 *
	 * @param int $run_id Run.
	 * @param int $from   First step index.
	 */
	public static function execute( $run_id, $from ) {
		$run = AutoAny_Log::get_run( $run_id );
		if ( ! $run || in_array( $run['status'], array( 'success', 'failed', 'skipped', 'cancelled' ), true ) ) {
			return;
		}
		$recipe = AutoAny_Recipes::get( (int) $run['recipe_id'] );
		if ( ! $recipe ) {
			self::finish( $run_id, 'cancelled', __( 'The recipe no longer exists.', 'perforks-workflow-automations' ) ); // Deleted on purpose: not a failure, so no failure email.
			return;
		}
		if ( 'publish' !== $recipe['status'] ) {
			self::finish( $run_id, 'cancelled', __( 'The recipe was paused before the run finished.', 'perforks-workflow-automations' ) );
			return;
		}
		// A resumed run continues by step number, which is only right while the steps up to the wait are the same.
		if ( (int) $from > 0 && isset( $run['context']['_prefix'] ) && self::prefix_fingerprint( (array) $recipe['data']['steps'], (int) $from ) !== $run['context']['_prefix'] ) {
			self::finish( $run_id, 'cancelled', __( 'The recipe was changed while this run was waiting.', 'perforks-workflow-automations' ) );
			return;
		}

		// Steps run with the rights of the administrator who owns the recipe; if they lost them, nothing runs.
		if ( ! $recipe['author'] || ! user_can( $recipe['author'], 'manage_options' ) ) {
			self::finish( $run_id, 'failed', __( 'The owner of this recipe is no longer an administrator, so it was not run.', 'perforks-workflow-automations' ) );
			return;
		}

		// While this process holds the lock, a time-out reported by Action Scheduler is known to be a false alarm.
		self::$current_run = (int) $run_id;
		$locked            = self::lock( 'GET_LOCK', $run_id );
		try {
			self::run_steps( $run_id, $run, $recipe, $from );
		} finally {
			if ( $locked ) {
				self::lock( 'RELEASE_LOCK', $run_id );
			}
			self::$current_run  = 0;
			self::$current_step = -1;
			remove_filter( 'map_meta_cap', array( __CLASS__, 'deny_unfiltered_html' ), 10 ); // Also when a step threw.
		}
	}

	/**
	 * The steps loop of execute().
	 *
	 * @param int   $run_id Run.
	 * @param array $run    Run row.
	 * @param array $recipe Recipe.
	 * @param int   $from   First step index.
	 */
	private static function run_steps( $run_id, array $run, array $recipe, $from ) {
		$previous_user = get_current_user_id();
		wp_set_current_user( $recipe['author'] );
		// Steps write text that visitors sent: even an administrator's run never gets unfiltered_html.
		add_filter( 'map_meta_cap', array( __CLASS__, 'deny_unfiltered_html' ), 10, 2 );
		kses_init();

		AutoAny_Log::update_run( $run_id, array( 'status' => 'running' ) );
		$context = $run['context'];
		$steps   = $recipe['data']['steps'];
		$failed  = array();
		// Failures before a wait were kept in the run's data; the run must still end as failed.
		if ( $from > 0 && ! empty( $context['steps'] ) && is_array( $context['steps'] ) ) {
			foreach ( $context['steps'] as $j => $done ) {
				if ( (int) $j >= (int) $from || ! is_array( $done ) || ! isset( $done['ok'] ) || false !== $done['ok'] ) {
					continue;
				}
				$old_action = isset( $steps[ $j ]['action'] ) ? $steps[ $j ]['action'] : '';
				$old_def    = '' !== $old_action ? AutoAny_Registry::get_action( $old_action ) : null;
				/* translators: 1: step number, 2: action label, 3: error. */
				$failed[] = sprintf( __( 'Step %1$d (%2$s): %3$s', 'perforks-workflow-automations' ), (int) $j + 1, $old_def ? $old_def['label'] : $old_action, isset( $done['error'] ) ? (string) $done['error'] : '' );
			}
		}

		++self::$depth;
		$previous_chain  = self::$chain;
		self::$chain     = isset( $context['trigger']['_chain'] ) ? (int) $context['trigger']['_chain'] : 0;
		self::$running[] = (int) $recipe['id'];
		$count = count( $steps );
		for ( $i = (int) $from; $i < $count; $i++ ) {
			$step = $steps[ $i ];
			$def  = AutoAny_Registry::get_action( $step['action'] );

			if ( 'core/delay' === $step['action'] ) {
				$seconds = self::delay_seconds( $step['args'] );
				AutoAny_Log::add_step(
					$run_id,
					$i,
					$step['action'],
					'success',
					/* translators: %s: human time difference. */
					sprintf( __( 'Waiting %s', 'perforks-workflow-automations' ), human_time_diff( time(), time() + $seconds ) )
				);
				// Remembers which steps led to this wait, so the resume can tell whether the recipe was changed meanwhile.
				$context['_prefix'] = self::prefix_fingerprint( $steps, $i + 1 );
				// The job is at least a minute in the future, so it cannot start before the status below is written.
				$job = as_schedule_single_action( time() + $seconds, 'autoany_resume', array( (int) $run_id, $i + 1 ), AUTOANY_GROUP );
				AutoAny_Log::update_run(
					$run_id,
					array(
						'status'  => $job ? 'waiting' : 'running',
						'context' => $context,
					)
				);
				--self::$depth;
				self::$chain = $previous_chain;
				array_pop( self::$running );
				self::restore_user( $previous_user );
				if ( ! $job ) {
					$failed[] = __( 'The wait could not be scheduled, so the run stopped here.', 'perforks-workflow-automations' );
					self::finish( $run_id, 'failed', implode( "\n", $failed ) );
				}
				return;
			}

			$t0                 = microtime( true );
			self::$current_step = $i;
			$result             = self::run_action( $def, $step, $context );
			self::$current_step = -1;
			$ms                 = (int) round( ( microtime( true ) - $t0 ) * 1000 );

			if ( is_wp_error( $result ) ) {
				AutoAny_Log::add_step( $run_id, $i, $step['action'], 'failed', $result->get_error_message(), $result->get_error_data(), $ms );
				/* translators: 1: step number, 2: action label, 3: error. */
				$failed[] = sprintf( __( 'Step %1$d (%2$s): %3$s', 'perforks-workflow-automations' ), $i + 1, $def ? $def['label'] : $step['action'], $result->get_error_message() );
				$context['steps'][ $i ] = array(
					'ok'    => false,
					'error' => $result->get_error_message(),
				);
				if ( empty( $step['continue_on_error'] ) ) {
					break;
				}
				continue;
			}

			$result                 = is_array( $result ) ? $result : array( 'result' => $result );
			$result['ok']           = true;
			$context['steps'][ $i ] = $result;
			AutoAny_Log::add_step( $run_id, $i, $step['action'], 'success', isset( $result['message'] ) ? (string) $result['message'] : '', $result, $ms );
		}
		--self::$depth;
		self::$chain = $previous_chain;
		array_pop( self::$running );
		self::restore_user( $previous_user );

		AutoAny_Log::update_run( $run_id, array( 'context' => $context ) );
		self::finish( $run_id, $failed ? 'failed' : 'success', implode( "\n", $failed ) );
	}

	/**
	 * Run one action safely.
	 *
	 * @param array|null $def     Action definition.
	 * @param array      $step    Step.
	 * @param array      $context Context.
	 * @return array|WP_Error
	 */
	private static function run_action( $def, array $step, array $context ) {
		if ( ! $def || ! is_callable( $def['run'] ) ) {
			/* translators: %s: action id. */
			return new WP_Error( 'autoany_unknown_action', sprintf( __( 'Unknown action "%s".', 'perforks-workflow-automations' ), $step['action'] ) );
		}
		if ( ! AutoAny_Registry::available( $def ) ) {
			/* translators: %s: plugin name. */
			return new WP_Error( 'autoany_requires', sprintf( __( '%s is not active.', 'perforks-workflow-automations' ), $def['requires_label'] ? $def['requires_label'] : __( 'A required plugin', 'perforks-workflow-automations' ) ) );
		}
		// On a network, steps that change the site on their own need a network administrator.
		if ( ! empty( $def['dangerous'] ) && is_multisite() && ! is_super_admin() ) {
			return new WP_Error( 'autoany_network', __( 'On a multisite network this step only runs for recipes owned by a network administrator.', 'perforks-workflow-automations' ) );
		}
		// Recipes saved before a field existed get its default, so actions can rely on every key.
		$args = (array) $step['args'];
		foreach ( (array) $def['fields'] as $key => $field ) {
			if ( ! array_key_exists( $key, $args ) ) {
				$args[ $key ] = isset( $field['default'] ) ? $field['default'] : ( isset( $field['type'] ) && 'bool' === $field['type'] ? false : ( isset( $field['type'] ) && 'list' === $field['type'] ? array() : '' ) );
			}
		}
		$args = AutoAny_Tokens::apply( $args, $def['fields'], $context );
		try {
			return call_user_func( $def['run'], $args, $context );
		} catch ( Throwable $e ) {
			return new WP_Error( 'autoany_exception', $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')' );
		}
	}

	/**
	 * Finish a run and send notifications.
	 *
	 * @param int    $run_id Run.
	 * @param string $status Status.
	 * @param string $error  Error text.
	 */
	public static function finish( $run_id, $status, $error = '' ) {
		AutoAny_Log::update_run( // If the database refuses the error text, update_run() still writes the status.
			$run_id,
			array(
				'status'   => $status,
				'error'    => $error,
				'finished' => true,
			)
		);
		AutoAny_Notifier::run_finished( $run_id );
	}

	/**
	 * map_meta_cap filter while a run executes: no unfiltered_html.
	 *
	 * @param string[] $caps Primitive capabilities.
	 * @param string   $cap  Capability asked for.
	 * @return string[]
	 */
	public static function deny_unfiltered_html( $caps, $cap ) {
		return 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps;
	}

	/**
	 * Undo what run_steps() changed for the steps: the user and the unfiltered_html filter.
	 *
	 * @param int $user_id User before the run.
	 */
	private static function restore_user( $user_id ) {
		remove_filter( 'map_meta_cap', array( __CLASS__, 'deny_unfiltered_html' ), 10 );
		wp_set_current_user( $user_id );
		kses_init();
	}

	/**
	 * Fingerprint of the actions of the first steps of a recipe (the ones a waiting run has already passed).
	 *
	 * @param array $steps Steps.
	 * @param int   $upto  Number of steps.
	 * @return string
	 */
	private static function prefix_fingerprint( array $steps, $upto ) {
		return md5( implode( "\n", wp_list_pluck( array_slice( $steps, 0, (int) $upto ), 'action' ) ) );
	}

	/**
	 * Take or release the database lock that marks a run as executing. The database frees it when the process ends.
	 *
	 * @param string $what   'GET_LOCK' or 'RELEASE_LOCK'.
	 * @param int    $run_id Run.
	 * @return bool True when the database confirmed it.
	 */
	private static function lock( $what, $run_id ) {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true ); // Databases without named locks simply give no protection.
		if ( 'GET_LOCK' === $what ) {
			$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', self::lock_name( $run_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock, not data.
		} else {
			$result = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name( $run_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock, not data.
		}
		$wpdb->suppress_errors( $quiet );
		return '1' === (string) $result;
	}

	/**
	 * Whether another process is executing this run right now (it holds the run's lock).
	 *
	 * @param int $run_id Run.
	 * @return bool False also when the database cannot tell.
	 */
	public static function is_alive( $run_id ) {
		global $wpdb;
		$quiet  = $wpdb->suppress_errors( true );
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK( %s )', self::lock_name( $run_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock, not data.
		$wpdb->suppress_errors( $quiet );
		return '0' === (string) $result;
	}

	/**
	 * Lock name of a run. Named locks are shared by every database on the server, so the name includes this site's tables.
	 *
	 * @param int $run_id Run.
	 * @return string At most 64 characters.
	 */
	private static function lock_name( $run_id ) {
		global $wpdb;
		return 'autoany_' . substr( md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix ), 0, 12 ) . '_' . (int) $run_id;
	}

	/**
	 * Shutdown: the code a step called ended PHP (exit, die, wp_die() or a redirect) without an error. Close the run
	 * now, naming the step, instead of leaving it 'running'. Fatal errors are left to Action Scheduler's own report.
	 */
	public static function on_shutdown() {
		$run_id = self::$current_run;
		$step   = self::$current_step;
		if ( $run_id <= 0 || $step < 0 ) {
			return;
		}
		$error = error_get_last();
		if ( $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true ) ) {
			return; // Action Scheduler reports the fatal error later in this shutdown and needs to know the run.
		}
		self::$current_run  = 0;
		self::$current_step = -1;
		$run = AutoAny_Log::get_run( $run_id );
		if ( ! $run || 'running' !== $run['status'] ) {
			return;
		}
		/* translators: %d: step number. */
		self::finish( $run_id, 'failed', sprintf( __( 'Step %d ended the PHP process (exit, die or a redirect in the code it called), so the run stopped there.', 'perforks-workflow-automations' ), $step + 1 ) );
		AutoAny_Plugin::settle_job();
	}

	/**
	 * Seconds for a delay step.
	 *
	 * @param array $args Args.
	 * @return int
	 */
	public static function delay_seconds( array $args ) {
		if ( isset( $args['mode'] ) && 'until' === $args['mode'] ) {
			// The next time the site's clock shows HH:MM: today if it is still ahead, otherwise tomorrow (DST-safe).
			$tz   = wp_timezone();
			$now  = new DateTimeImmutable( 'now', $tz );
			$hm   = preg_match( '/^(\d{1,2}):(\d{2})$/', trim( (string) ( isset( $args['time'] ) ? $args['time'] : '' ) ), $m ) ? array( min( 23, (int) $m[1] ), min( 59, (int) $m[2] ) ) : array( 7, 0 );
			$next = $now->setTime( $hm[0], $hm[1] );
			if ( $next <= $now ) {
				$next = $now->modify( '+1 day' )->setTime( $hm[0], $hm[1] );
			}
			return max( 60, $next->getTimestamp() - $now->getTimestamp() );
		}
		$units = AutoAny_Schedule::units();
		$unit  = isset( $args['unit'], $units[ $args['unit'] ] ) ? $units[ $args['unit'] ] : MINUTE_IN_SECONDS;
		return max( 60, (int) ( isset( $args['amount'] ) ? $args['amount'] : 1 ) * $unit );
	}

	/**
	 * Evaluate conditions.
	 *
	 * @param array $conditions Conditions.
	 * @param array $context    Context.
	 * @return bool
	 */
	public static function conditions_pass( array $conditions, array $context ) {
		$rules = isset( $conditions['rules'] ) ? $conditions['rules'] : array();
		if ( empty( $rules ) ) {
			return true;
		}
		$any = isset( $conditions['match'] ) && 'any' === $conditions['match'];
		foreach ( $rules as $rule ) {
			$left  = AutoAny_Tokens::replace( $rule['left'], $context );
			$right = AutoAny_Tokens::replace( $rule['right'], $context );
			$pass  = self::compare( (string) $left, $rule['op'], (string) $right );
			if ( $any && $pass ) {
				return true;
			}
			if ( ! $any && ! $pass ) {
				return false;
			}
		}
		return ! $any;
	}

	/**
	 * Compare two values.
	 *
	 * @param string $left  Left.
	 * @param string $op    Operator.
	 * @param string $right Right.
	 * @return bool
	 */
	private static function compare( $left, $op, $right ) {
		switch ( $op ) {
			case 'eq':
				return strtolower( $left ) === strtolower( $right );
			case 'neq':
				return strtolower( $left ) !== strtolower( $right );
			case 'contains':
				return '' !== $right && false !== stripos( $left, $right );
			case 'not_contains':
				return '' === $right || false === stripos( $left, $right );
			case 'gt':
				return is_numeric( $left ) && is_numeric( $right ) && (float) $left > (float) $right;
			case 'lt':
				return is_numeric( $left ) && is_numeric( $right ) && (float) $left < (float) $right;
			case 'empty':
				return '' === trim( $left );
			case 'not_empty':
				return '' !== trim( $left );
		}
		return false;
	}
}
