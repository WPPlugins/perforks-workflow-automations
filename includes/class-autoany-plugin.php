<?php
/**
 * Bootstrap: hooks everything together.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class.
 */
final class AutoAny_Plugin {

	/**
	 * Recipes cache for this request.
	 *
	 * @var array
	 */
	private static $recipe_cache = array();

	/**
	 * Runs queued in this request, per hook and recipe.
	 *
	 * @var int[]
	 */
	private static $queued = array();

	/**
	 * Per hook and recipe: the drop at the per-request limit was already noted in the run log.
	 *
	 * @var bool[]
	 */
	private static $burst_noted = array();

	/**
	 * True while on_event() works: hooks fired by its own reads and writes never start a run.
	 *
	 * @var bool
	 */
	private static $in_event = false;

	/**
	 * Action Scheduler action executing in this process (0 when none).
	 *
	 * @var int
	 */
	private static $job_action = 0;

	/**
	 * Wire up hooks.
	 */
	public static function boot() {
		add_action( 'plugins_loaded', array( __CLASS__, 'plugins_loaded' ), 5 );
		add_action( 'init', array( __CLASS__, 'register' ), 1 );
		add_action( 'init', array( __CLASS__, 'attach_events' ), 20 );
		add_action( 'init', array( __CLASS__, 'maybe_resync' ), 30 );

		add_action( 'autoany_scheduled', array( __CLASS__, 'on_scheduled' ), 10, 1 );
		add_action( 'autoany_event', array( __CLASS__, 'on_event_job' ), 10, 2 );
		add_action( 'autoany_resume', array( __CLASS__, 'on_resume' ), 10, 2 );
		add_action( 'autoany_cleanup', array( 'AutoAny_Log', 'cleanup' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'ensure_cleanup' ) );
		AutoAny_Hooks::init();

		// Background job crashes (fatal error, time limit) still reach the notification emails.
		add_action( 'action_scheduler_failed_execution', array( __CLASS__, 'on_job_exception' ), 10, 2 );
		add_action( 'action_scheduler_unexpected_shutdown', array( __CLASS__, 'on_job_shutdown' ), 10, 2 );
		add_action( 'action_scheduler_failed_action', array( __CLASS__, 'on_job_timeout' ), 10, 2 );
		add_action( 'autoany_check_run', array( __CLASS__, 'on_check_run' ), 10, 2 );
		add_action( 'shutdown', array( 'AutoAny_Runner', 'on_shutdown' ), 1 );
		// Each background job counts as its own page load for the per-request limits.
		add_action( 'action_scheduler_before_execute', array( __CLASS__, 'before_job' ), 1, 1 );
		add_action( 'action_scheduler_after_execute', array( __CLASS__, 'after_job' ), 1, 0 );
		add_action( 'action_scheduler_failed_execution', array( __CLASS__, 'after_job' ), 20, 0 );

		if ( is_admin() ) {
			require_once AUTOANY_DIR . 'includes/class-autoany-admin.php';
			AutoAny_Admin::init();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once AUTOANY_DIR . 'includes/class-autoany-cli.php';
			WP_CLI::add_command( 'perforks-workflow-automations', 'AutoAny_CLI' );
		}
	}

	/**
	 * Load integrations and the hook recorder.
	 */
	public static function plugins_loaded() {
		AutoAny_DB::maybe_install();
		if ( false === get_option( AutoAny_Discovery::RECORD_UNTIL, false ) ) {
			self::seed_site(); // A site of a network where the plugin was activated for the whole network, or a new site.
		}
		foreach ( array( 'core', 'content', 'pages', 'site', 'send', 'updates', 'updraftplus', 'wordfence', 'contact-form-7', 'forms', 'form-builder', 'woocommerce', 'abilities', 'seo', 'content-tools', 'marketing', 'backups', 'commerce', 'learning', 'events', 'community' ) as $file ) {
			require_once AUTOANY_DIR . 'includes/integrations/' . $file . '.php';
		}
		AutoAny_Discovery::maybe_record();
	}

	/**
	 * Register the post type and every trigger/action.
	 */
	public static function register() {
		AutoAny_Recipes::register_post_type();
		/**
		 * Register triggers and actions. Third-party plugins can add their own with
		 * AutoAny_Registry::trigger( 'my-plugin/thing', array(...) ) and AutoAny_Registry::action( ... ).
		 */
		do_action( 'autoany_register' );
	}

	/**
	 * Listen only to the hooks that active event recipes need.
	 */
	public static function attach_events() {
		$index = get_option( AutoAny_Recipes::INDEX, array() );
		foreach ( (array) $index as $hook => $info ) {
			add_filter(
				$hook,
				function () use ( $hook ) {
					$args = func_get_args();
					try {
						AutoAny_Plugin::on_event( $hook, $args );
					} catch ( Throwable $e ) {
						unset( $e ); // Whatever goes wrong here must never break the request of the plugin that fired the hook.
					}
					return $args ? $args[0] : null; // The hook may be a filter: always hand its value back unchanged.
				},
				99,
				max( 1, (int) $info['accepted'] )
			);
		}
	}

	/**
	 * How many runs one recipe may queue from the same hook in one page load. Filters can run hundreds of times per
	 * page (e.g. the_title), so they queue once; actions such as save_post may legitimately fire a few times.
	 *
	 * @param string $hook Hook.
	 * @return int
	 */
	private static function per_request_limit( $hook ) {
		$info = AutoAny_Hooks::info( $hook );
		return ( $info && 'filter' === $info['type'] ) || ( ! $info && ! did_action( $hook ) ) ? 1 : 20;
	}

	/**
	 * A watched hook fired: queue a run for each matching recipe (runs in the background, never slows the page).
	 *
	 * @param string $hook Hook.
	 * @param array  $args Hook arguments.
	 */
	public static function on_event( $hook, array $args ) {
		if ( self::$in_event ) {
			return; // A hook fired by the plugin's own reads and writes (options, transients, the run log) never starts a run.
		}
		self::$in_event = true;
		try {
			self::queue_event( $hook, $args );
		} finally {
			self::$in_event = false;
		}
	}

	/**
	 * The work of on_event().
	 *
	 * @param string $hook Hook.
	 * @param array  $args Hook arguments.
	 */
	private static function queue_event( $hook, array $args ) {
		$index = get_option( AutoAny_Recipes::INDEX, array() );
		if ( empty( $index[ $hook ]['recipes'] ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		foreach ( $index[ $hook ]['recipes'] as $recipe_id ) {
			try {
				if ( in_array( (int) $recipe_id, AutoAny_Runner::$running, true ) || AutoAny_Runner::$depth > AutoAny_Runner::MAX_DEPTH ) {
					continue; // A recipe never re-triggers itself.
				}
				// Cheapest check first: a hook that fires hundreds of times in one page load stops here.
				$seen_key = $hook . '#' . (int) $recipe_id;
				$seen     = isset( self::$queued[ $seen_key ] ) ? self::$queued[ $seen_key ] : 0;
				$limit    = self::per_request_limit( $hook );
				$over     = $seen > 0 && $seen >= $limit;
				if ( $over && ( $limit <= 1 || isset( self::$burst_noted[ $seen_key ] ) ) ) {
					continue; // Filters stay silent; for an action the drop is noted once (below).
				}
				$recipe = self::recipe( $recipe_id );
				if ( ! $recipe || 'publish' !== $recipe['status'] ) {
					continue;
				}
				$def = AutoAny_Registry::get_trigger( $recipe['data']['trigger']['id'] );
				if ( ! $def || ! AutoAny_Registry::available( $def ) ) {
					continue;
				}
				$context = is_callable( $def['context'] ) ? call_user_func( $def['context'], $args, $recipe['data']['trigger']['args'] ) : array();
				if ( false === $context ) {
					continue;
				}
				if ( $over ) {
					self::$burst_noted[ $seen_key ] = true;
					/* translators: %d: number of runs. */
					self::skipped( (int) $recipe_id, 'burst', sprintf( __( 'Not run: this event fired more than %d times in one page load or background job, so the extra ones were dropped.', 'perforks-workflow-automations' ), $limit ) );
					continue;
				}
				// A recipe started by another recipe carries the length of the chain; a long chain is a loop.
				$chain = AutoAny_Runner::$depth > 0 ? AutoAny_Runner::$chain + 1 : 0;
				if ( $chain > AutoAny_Runner::MAX_CHAIN ) {
					self::skipped( (int) $recipe_id, 'loop', __( 'Not run: recipes kept starting each other, so the chain was stopped to avoid a loop.', 'perforks-workflow-automations' ) );
					continue;
				}
				$context = (array) autoany_plain( (array) $context );
				unset( $context['manual'], $context['by'], $context['_rerun'], $context['_by'], $context['_chain'] ); // Internal flags are never taken from event data.
				if ( strlen( (string) wp_json_encode( $context ) ) > 400000 ) {
					/* translators: %s: size. */
					self::skipped( (int) $recipe_id, 'size', sprintf( __( 'Not run: the data of this event is larger than %s, too much to keep in the run log.', 'perforks-workflow-automations' ), size_format( 400000 ) ) );
					continue;
				}
				$context['hook'] = $hook;
				if ( $chain ) {
					$context['_chain'] = $chain;
				}
				// Counted before the per-minute budget is asked, so a dropped event is not asked about again and again in this page load.
				self::$queued[ $seen_key ] = $seen + 1;
				if ( ! self::within_rate( (int) $recipe_id ) ) {
					continue;
				}
				self::queue_run( (int) $recipe_id, $context );
			} catch ( Throwable $e ) {
				continue; // A trigger that cannot read its data must never break the request of the plugin that fired the hook.
			}
		}
	}

	/**
	 * Queue a run of a recipe for the background. The trigger data is stored in the run itself and the job only
	 * carries the run id, because Action Scheduler refuses jobs with long arguments.
	 *
	 * @param int   $recipe_id Recipe.
	 * @param array $trigger   Trigger data.
	 * @return int Run id, or 0 when the run could not be queued.
	 */
	public static function queue_run( $recipe_id, array $trigger ) {
		$recipe_id = (int) $recipe_id;
		$recipe    = self::recipe( $recipe_id );
		$run_id    = AutoAny_Log::create_run( $recipe_id, $recipe ? AutoAny_Recipes::describe_trigger( $recipe ) : '', array( 'trigger' => $trigger ), 'queued' );
		if ( ! $run_id ) {
			return 0;
		}
		$job = function_exists( 'as_enqueue_async_action' ) ? as_enqueue_async_action( 'autoany_event', array( $recipe_id, array( '_run' => (int) $run_id ) ), AUTOANY_GROUP ) : 0;
		if ( ! $job ) {
			$message = __( 'This run could not be queued, so it did not start.', 'perforks-workflow-automations' );
			$key     = 'autoany_unq_' . $recipe_id;
			// "Run now" and "Run again" already show a notice. An event mails at most once per recipe and hour, because
			// the mail goes out inside the request that fired the event.
			if ( empty( $trigger['manual'] ) && empty( $trigger['_rerun'] ) && ! get_transient( $key ) ) {
				set_transient( $key, 1, HOUR_IN_SECONDS );
				AutoAny_Runner::finish( $run_id, 'failed', $message );
			} else {
				AutoAny_Log::update_run(
					$run_id,
					array(
						'status'   => 'failed',
						'error'    => $message,
						'finished' => true,
					)
				);
			}
			return 0;
		}
		return (int) $run_id;
	}

	/**
	 * Flood protection: how many runs one recipe may queue per minute from events (a burst of comments, form
	 * submissions or hook calls). The rest are dropped and noted once in the run log.
	 *
	 * @param int $recipe_id Recipe.
	 * @return bool
	 */
	private static function within_rate( $recipe_id ) {
		/**
		 * Runs one recipe may queue per minute from events.
		 *
		 * @param int $limit     Default 120.
		 * @param int $recipe_id Recipe.
		 */
		$limit = max( 1, (int) apply_filters( 'autoany_runs_per_minute', 120, $recipe_id ) );
		$key   = 'autoany_rate_' . (int) $recipe_id;
		$state = get_transient( $key );
		if ( ! is_array( $state ) || ! isset( $state['t'], $state['n'] ) || time() - (int) $state['t'] >= MINUTE_IN_SECONDS ) {
			$state = array(
				't' => time(),
				'n' => 0,
			);
		}
		++$state['n'];
		set_transient( $key, $state, 2 * MINUTE_IN_SECONDS );
		if ( $state['n'] > $limit ) {
			/* translators: %d: number of runs. */
			self::skipped( $recipe_id, 'rate', sprintf( __( 'Not run: more than %d events in one minute for this recipe, so the extra ones were dropped.', 'perforks-workflow-automations' ), $limit ) );
			return false;
		}
		return true;
	}

	/**
	 * Note in the run log that events were dropped, at most once per recipe and reason every 10 minutes.
	 *
	 * @param int    $recipe_id Recipe.
	 * @param string $reason    Short key.
	 * @param string $message   Message.
	 */
	private static function skipped( $recipe_id, $reason, $message ) {
		$key = 'autoany_skip_' . sanitize_key( $reason ) . '_' . (int) $recipe_id;
		if ( get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, 10 * MINUTE_IN_SECONDS );
		$recipe = self::recipe( $recipe_id );
		$run_id = AutoAny_Log::create_run( (int) $recipe_id, $recipe ? AutoAny_Recipes::describe_trigger( $recipe ) : '', array() );
		AutoAny_Log::update_run(
			$run_id,
			array(
				'status'   => 'skipped',
				'error'    => $message,
				'finished' => true,
			)
		);
	}

	/**
	 * Cached recipe lookup.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	private static function recipe( $id ) {
		$key = get_current_blog_id() . ':' . (int) $id; // Another site of a network can have a recipe with the same id.
		if ( ! array_key_exists( $key, self::$recipe_cache ) ) {
			self::$recipe_cache[ $key ] = AutoAny_Recipes::get( $id );
		}
		return self::$recipe_cache[ $key ];
	}

	/**
	 * Background job: an event (or "Run now") for a recipe.
	 *
	 * @param int   $recipe_id Recipe.
	 * @param array $context   array( '_run' => run id ) for a run queued with queue_run(), or the trigger data itself.
	 */
	public static function on_event_job( $recipe_id, $context = array() ) {
		$context = is_array( $context ) ? $context : array();
		$run_id  = 0;
		if ( isset( $context['_run'] ) ) {
			// The trigger data waits in the run that was created when the event happened; a run is started only once.
			$run_id = (int) $context['_run'];
			$run    = $run_id > 0 ? AutoAny_Log::get_run( $run_id ) : null;
			if ( ! $run || 'queued' !== $run['status'] || ! AutoAny_Log::claim_run( $run_id ) ) {
				return;
			}
			$recipe_id = (int) $run['recipe_id'];
			$context   = isset( $run['context']['trigger'] ) && is_array( $run['context']['trigger'] ) ? $run['context']['trigger'] : array();
		}
		$label = '';
		if ( ! empty( $context['_rerun'] ) ) {
			/* translators: 1: earlier run id, 2: user name. */
			$label = sprintf( __( 'Run again (from run #%1$d) by %2$s', 'perforks-workflow-automations' ), (int) $context['_rerun'], isset( $context['_by'] ) ? $context['_by'] : '?' );
			unset( $context['_rerun'], $context['_by'] );
		} elseif ( ! empty( $context['manual'] ) ) {
			/* translators: %s: user name. */
			$label = sprintf( __( 'Run now by %s', 'perforks-workflow-automations' ), isset( $context['by'] ) ? $context['by'] : '?' );
		}
		// Triggers may re-read their data now (e.g. a WooCommerce order is complete only after the hook fired).
		$recipe = AutoAny_Recipes::get( (int) $recipe_id );
		$def    = $recipe ? AutoAny_Registry::get_trigger( $recipe['data']['trigger']['id'] ) : null;
		if ( empty( $context['manual'] ) && $def && ! empty( $def['hydrate'] ) && is_callable( $def['hydrate'] ) ) {
			$context = (array) autoany_plain( (array) call_user_func( $def['hydrate'], $context, $recipe['data']['trigger']['args'] ) );
		}
		AutoAny_Runner::start( (int) $recipe_id, $context, $label, $run_id );
	}

	/**
	 * Background job: a scheduled recipe is due. The next occurrence is queued first, so a failing run never stops the schedule.
	 *
	 * @param int $recipe_id Recipe.
	 */
	public static function on_scheduled( $recipe_id ) {
		$recipe = AutoAny_Recipes::get( (int) $recipe_id );
		if ( ! $recipe || 'publish' !== $recipe['status'] ) {
			return;
		}
		$next = AutoAny_Recipes::sync_schedule( (int) $recipe_id );
		AutoAny_Runner::start(
			(int) $recipe_id,
			array(
				'scheduled_for' => wp_date( 'Y-m-d H:i' ),
				'next_run'      => $next ? wp_date( 'Y-m-d H:i', $next ) : '',
			)
		);
	}

	/**
	 * Background job: continue a run after a "Wait" step.
	 *
	 * @param int $run_id Run.
	 * @param int $step   Next step index.
	 */
	public static function on_resume( $run_id, $step ) {
		AutoAny_Runner::execute( (int) $run_id, (int) $step );
	}

	/**
	 * Daily log cleanup. Whether the recurring job still exists is looked up at most once a day: the time of the last
	 * look is kept in a transient without expiry, which WordPress loads with its other options (no query per request).
	 */
	public static function ensure_cleanup() {
		$checked = (int) get_transient( 'autoany_cleanup_checked' );
		if ( ( $checked && abs( time() - $checked ) < DAY_IN_SECONDS ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		// Remember the look only when the job is known to exist; if it could not be scheduled, try again next time.
		$exists = as_has_scheduled_action( 'autoany_cleanup', array(), AUTOANY_GROUP ) || as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, 'autoany_cleanup', array(), AUTOANY_GROUP );
		if ( $exists ) {
			set_transient( 'autoany_cleanup_checked', time() );
		}
	}

	/**
	 * Action Scheduler: an exception escaped a job.
	 *
	 * @param int       $action_id Action.
	 * @param Throwable $e         Exception.
	 */
	public static function on_job_exception( $action_id, $e ) {
		AutoAny_Notifier::job_crashed( (int) $action_id, is_object( $e ) && method_exists( $e, 'getMessage' ) ? $e->getMessage() : '' );
	}

	/**
	 * Action Scheduler: PHP died during a job (fatal error).
	 *
	 * @param int   $action_id Action.
	 * @param array $error     error_get_last().
	 */
	public static function on_job_shutdown( $action_id, $error ) {
		$message = is_array( $error ) && isset( $error['message'] ) ? $error['message'] . ( isset( $error['file'] ) ? ' (' . basename( $error['file'] ) . ':' . $error['line'] . ')' : '' ) : '';
		AutoAny_Notifier::job_crashed( (int) $action_id, $message );
	}

	/**
	 * Action Scheduler: a job timed out.
	 *
	 * @param int $action_id Action.
	 * @param int $timeout   Seconds.
	 */
	public static function on_job_timeout( $action_id, $timeout ) {
		/* translators: %d: seconds. */
		AutoAny_Notifier::job_crashed( (int) $action_id, sprintf( __( 'it did not finish within %d seconds', 'perforks-workflow-automations' ), (int) $timeout ), max( 1, (int) $timeout ) );
	}

	/**
	 * Background job: look again at a run that Action Scheduler reported as timed out while it was still executing.
	 *
	 * @param int $run_id  Run.
	 * @param int $timeout Seconds of Action Scheduler's time-out.
	 */
	public static function on_check_run( $run_id, $timeout ) {
		AutoAny_Notifier::check_run( (int) $run_id, (int) $timeout );
	}

	/**
	 * Action Scheduler starts a job in this process.
	 *
	 * @param int $action_id Action.
	 */
	public static function before_job( $action_id ) {
		self::$job_action  = (int) $action_id;
		self::$queued      = array();
		self::$burst_noted = array();
	}

	/**
	 * Action Scheduler finished a job in this process.
	 */
	public static function after_job() {
		self::$job_action = 0;
	}

	/**
	 * The job of this process ended PHP and its run was closed: mark the job failed too, so Action Scheduler's
	 * time-out does not report the same run again minutes later.
	 */
	public static function settle_job() {
		if ( ! self::$job_action || ! class_exists( 'ActionScheduler' ) ) {
			return;
		}
		try {
			ActionScheduler::store()->mark_failure( self::$job_action );
		} catch ( Exception $e ) {
			unset( $e ); // The job is then reported by the time-out, as before.
		}
		self::$job_action = 0;
	}

	/**
	 * After activation, rebuild schedules once everything is loaded.
	 */
	public static function maybe_resync() {
		if ( ! get_option( 'autoany_resync' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		update_option( 'autoany_resync', 0, true ); // Kept as 0, autoloaded: a missing option would cost a query on every request.
		foreach ( AutoAny_Recipes::all( array( 'publish' ) ) as $recipe ) {
			AutoAny_Recipes::sync_schedule( $recipe['id'] );
		}
		AutoAny_Recipes::rebuild_index();
		AutoAny_Hooks::queue_changed(); // Only rescans what changed; the first scan waits for Discover or the editor.
	}

	/**
	 * Activation.
	 */
	public static function activate() {
		AutoAny_DB::maybe_install();
		self::seed_site();
		update_option( 'autoany_resync', 1, true );
		wp_set_option_autoload_values(
			array(
				'autoany_resync'       => true,
				'autoany_record_until' => true,
			)
		);
		delete_transient( 'autoany_cleanup_checked' ); // Look for the daily cleanup job again on the next request.
	}

	/**
	 * First settings of a site. Runs on activation and, on a network, the first time the plugin loads on each other
	 * site. Nothing that exists is overwritten.
	 */
	public static function seed_site() {
		if ( false === get_option( AutoAny_Settings::OPTION, false ) ) {
			AutoAny_Settings::save(
				array(
					'notify_emails' => get_option( 'admin_email' ),
					'notify_on'     => 'failure',
				)
			);
		}
		// Options that are read on every request always exist and are autoloaded, so reading them costs no query.
		add_option( 'autoany_resync', 1, '', true );
		add_option( AutoAny_Discovery::RECORD_UNTIL, 0, '', true );
		add_option( AutoAny_Recipes::INDEX, array(), '', true );
	}

	/**
	 * Deactivation: remove every pending job of this plugin and close the runs those jobs would have continued.
	 *
	 * @param bool $network_wide Whether the plugin was deactivated for the whole network.
	 */
	public static function deactivate( $network_wide = false ) {
		if ( ! $network_wide || ! is_multisite() ) {
			self::deactivate_site();
			return;
		}
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			switch_to_blog( $site_id );
			if ( get_option( 'autoany_db_version' ) ) { // A site where the plugin never loaded has no tables.
				self::deactivate_site();
			}
			restore_current_blog();
		}
	}

	/**
	 * Deactivation on one site.
	 */
	private static function deactivate_site() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), AUTOANY_GROUP );
		}
		AutoAny_Log::cancel_open( __( 'The plugin was deactivated before this run finished.', 'perforks-workflow-automations' ) );
		delete_transient( 'autoany_cleanup_checked' );
		AutoAny_Discovery::stop_recording();
	}
}
