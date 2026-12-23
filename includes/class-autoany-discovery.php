<?php
/**
 * Finds what any installed plugin can be automated with: its cron events, its action hooks and its abilities.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Discovery helpers. Nothing here changes the site; recording hooks is admin-started and time-limited.
 */
final class AutoAny_Discovery {

	const RECORD_UNTIL = 'autoany_record_until';
	const RECORDED     = 'autoany_recorded_hooks';
	const MAX_RECORDED = 400;

	/**
	 * Recorded hooks during this request.
	 *
	 * @var array
	 */
	private static $buffer = array();

	/**
	 * Plugin folder → name.
	 *
	 * @var array|null
	 */
	private static $plugin_names = null;

	/**
	 * Name of the plugin that owns a file, or '' for core/theme.
	 *
	 * @param string $file Absolute file.
	 * @return string
	 */
	public static function plugin_of_file( $file ) {
		$file = wp_normalize_path( (string) $file );
		foreach ( array( WP_PLUGIN_DIR, WPMU_PLUGIN_DIR ) as $dir ) {
			$dir = trailingslashit( wp_normalize_path( $dir ) );
			if ( 0 === strpos( $file, $dir ) ) {
				$rest   = substr( $file, strlen( $dir ) );
				$folder = strtok( $rest, '/' );
				return self::plugin_name( $folder );
			}
		}
		return '';
	}

	/**
	 * Display name of a plugin folder (or single-file plugin).
	 *
	 * @param string $folder Folder.
	 * @return string
	 */
	public static function plugin_name( $folder ) {
		if ( null === self::$plugin_names ) {
			self::$plugin_names = array();
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			foreach ( get_plugins() as $file => $data ) {
				self::$plugin_names[ strtok( $file, '/' ) ] = $data['Name'];
			}
		}
		return isset( self::$plugin_names[ $folder ] ) ? self::$plugin_names[ $folder ] : (string) $folder;
	}

	/**
	 * Which plugins listen to a hook.
	 *
	 * @param string $hook Hook.
	 * @return string[]
	 */
	public static function owners_of_hook( $hook ) {
		global $wp_filter;
		$owners = array();
		if ( empty( $wp_filter[ $hook ] ) ) {
			return $owners;
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $cb ) {
				$file = self::callback_file( $cb['function'] );
				$name = $file ? self::plugin_of_file( $file ) : '';
				$owners[ $name ? $name : 'WordPress' ] = true;
			}
		}
		return array_keys( $owners );
	}

	/**
	 * File that defines a callback.
	 *
	 * @param mixed $callback Callback.
	 * @return string
	 */
	private static function callback_file( $callback ) {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				$ref = new ReflectionMethod( is_object( $callback[0] ) ? get_class( $callback[0] ) : $callback[0], $callback[1] );
				return (string) $ref->getFileName();
			}
			if ( $callback instanceof Closure || ( is_string( $callback ) && function_exists( $callback ) ) ) {
				$ref = new ReflectionFunction( $callback );
				return (string) $ref->getFileName();
			}
			if ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$ref = new ReflectionMethod( $callback, '__invoke' );
				return (string) $ref->getFileName();
			}
		} catch ( Throwable $e ) { // Not only ReflectionException: a failing autoloader or an odd callable throws other errors.
			return '';
		}
		return '';
	}

	/**
	 * All WP-Cron events, one entry per hook, with owner plugin and next run.
	 *
	 * @return array[] hook => [ owners, next, schedule, args ]
	 */
	public static function cron_events() {
		$out  = array();
		$cron = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		foreach ( (array) $cron as $timestamp => $hooks ) {
			foreach ( (array) $hooks as $hook => $events ) {
				if ( isset( $out[ $hook ] ) ) {
					continue;
				}
				$event        = reset( $events );
				$out[ $hook ] = array(
					'hook'     => $hook,
					'owners'   => self::owners_of_hook( $hook ),
					'next'     => (int) $timestamp,
					'schedule' => isset( $event['schedule'] ) && $event['schedule'] ? $event['schedule'] : 'once',
					'args'     => isset( $event['args'] ) ? (array) $event['args'] : array(),
				);
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Start recording which action hooks fire, for $minutes.
	 *
	 * @param int $minutes Minutes.
	 */
	public static function start_recording( $minutes = 10 ) {
		update_option( self::RECORD_UNTIL, time() + max( 1, min( 60, (int) $minutes ) ) * MINUTE_IN_SECONDS, true ); // Autoloaded: recording_left() reads it on every request.
	}

	/**
	 * Stop recording.
	 */
	public static function stop_recording() {
		update_option( self::RECORD_UNTIL, 0, true ); // Kept as 0, autoloaded: a missing option would cost a query on every request.
	}

	/**
	 * Whether recording is on.
	 *
	 * @return int Remaining seconds.
	 */
	public static function recording_left() {
		$until = (int) get_option( self::RECORD_UNTIL, 0 );
		return max( 0, $until - time() );
	}

	/**
	 * Attach the recorder for this request when recording is on.
	 */
	public static function maybe_record() {
		if ( ! self::recording_left() ) {
			return;
		}
		add_action( 'all', array( __CLASS__, 'record' ) );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), PHP_INT_MAX );
	}

	/**
	 * Recorder for the "all" hook: keeps action hooks fired from plugin code.
	 *
	 * @param string $hook Hook.
	 */
	public static function record( $hook ) {
		global $wp_actions;
		if ( ! isset( $wp_actions[ $hook ] ) || isset( self::$buffer[ $hook ] ) || count( self::$buffer ) > 200 ) {
			return; // Filters are skipped: only actions are counted in $wp_actions.
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Only while the admin records hooks.
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 8 );
		foreach ( $trace as $frame ) {
			$file = empty( $frame['file'] ) ? '' : wp_normalize_path( $frame['file'] );
			if ( '' === $file || false !== strpos( $file, '/wp-includes/plugin.php' ) || false !== strpos( $file, '/wp-includes/class-wp-hook.php' ) ) {
				continue; // Skip the hook machinery; the next frame is the code that fired the action.
			}
			$owner = self::plugin_of_file( $frame['file'] );
			if ( $owner && false === strpos( wp_normalize_path( $frame['file'] ), wp_normalize_path( AUTOANY_DIR ) ) ) {
				self::$buffer[ $hook ] = $owner;
			}
			break;
		}
	}

	/**
	 * Save recorded hooks.
	 */
	public static function flush() {
		if ( empty( self::$buffer ) ) {
			return;
		}
		$saved = get_option( self::RECORDED, array() );
		$saved = is_array( $saved ) ? $saved : array();
		foreach ( self::$buffer as $hook => $owner ) {
			$saved[ $hook ] = array(
				'owner' => $owner,
				'seen'  => time(),
			);
		}
		if ( count( $saved ) > self::MAX_RECORDED ) {
			uasort(
				$saved,
				function ( $a, $b ) {
					return $b['seen'] - $a['seen'];
				}
			);
			$saved = array_slice( $saved, 0, self::MAX_RECORDED, true );
		}
		update_option( self::RECORDED, $saved, false );
	}

	/**
	 * Recorded hooks grouped by plugin.
	 *
	 * @return array plugin => hooks[]
	 */
	public static function recorded_by_plugin() {
		$saved = get_option( self::RECORDED, array() );
		$out   = array();
		foreach ( (array) $saved as $hook => $info ) {
			$out[ $info['owner'] ][] = $hook;
		}
		ksort( $out );
		foreach ( $out as &$hooks ) {
			sort( $hooks );
		}
		return $out;
	}

	/**
	 * Core hooks a recipe may not fire by hand (they only make sense inside WordPress' own flow).
	 *
	 * @return string[]
	 */
	public static function blocked_hooks() {
		return array( 'muplugins_loaded', 'plugins_loaded', 'setup_theme', 'after_setup_theme', 'init', 'wp_loaded', 'admin_init', 'wp', 'template_redirect', 'shutdown', 'wp_login', 'wp_logout', 'set_auth_cookie', 'set_logged_in_cookie', 'user_register', 'delete_user', 'profile_update', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'all', 'authenticate', 'wp_authenticate', 'wp_install', 'wp_upgrade' );
	}

	/**
	 * Whether a hook may not be run by hand from a recipe: WordPress' own life-cycle, install/uninstall and
	 * AJAX/form end points (their handlers expect a real request and skip their own checks), and the notices that
	 * something was deleted or that a user or role changed (listeners would act as if it really happened).
	 *
	 * @param string $hook Hook.
	 * @return bool
	 */
	public static function hook_blocked( $hook ) {
		$hook = strtolower( trim( (string) $hook ) );
		if ( '' === $hook || in_array( $hook, self::blocked_hooks(), true ) ) {
			return true;
		}
		foreach ( array( 'autoany_', 'perforks_workflow_automations_', 'action_scheduler_', 'uninstall_', 'activate_', 'deactivate_', 'activated_', 'deactivated_', 'wp_ajax_', 'admin_post_', 'admin_action_', 'load-', 'delete_', 'deleted_', 'wp_delete_', 'wpmu_', 'grant_', 'granted_', 'revoke_', 'revoked_', 'set_user_', 'add_user_', 'remove_user_', 'wp_login', 'wp_logout', 'set_auth_', 'set_logged_in_', 'clear_auth_', 'password_', 'retrieve_password', 'wp_set_password', 'personal_options_update', 'edit_user_profile_update', 'upgrader_', 'switch_theme', 'wp_insert_site', 'wp_initialize_site', 'xmlrpc_', 'login_' ) as $prefix ) {
			if ( 0 === strpos( $hook, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a hook may not be listened to by the "any hook" trigger: hooks that carry passwords, keys or
	 * cookies, or whole HTTP requests and responses (their arguments would be stored in the run log and could be
	 * sent on), and hooks that run on every request before WordPress is ready.
	 *
	 * @param string $hook Hook.
	 * @return bool
	 */
	public static function trigger_hook_blocked( $hook ) {
		$hook = strtolower( trim( (string) $hook ) );
		if ( '' === $hook || in_array( $hook, array( 'all', 'shutdown', 'init', 'plugins_loaded', 'muplugins_loaded', 'wp_loaded', 'setup_theme', 'after_setup_theme', 'authenticate', 'wp_authenticate', 'wp_authenticate_user', 'check_password', 'wp_set_password', 'wp_hash_password', 'random_password', 'salt', 'nonce_user_logged_out', 'determine_current_user', 'auth_cookie', 'secure_auth_cookie', 'logged_in_cookie', 'application_password_is_api_request', 'pre_option', 'alloptions', 'pre_wp_load_alloptions', 'wp_create_application_password', 'wp_update_application_password', 'send_password_change_email', 'send_email_change_email', 'wp_mail', 'pre_wp_mail', 'phpmailer_init', 'http_request_args', 'http_api_curl', 'pre_http_request', 'http_response', 'http_api_debug', 'http_request_host_is_external', 'requests-requests.before_request', 'query', 'gettext', 'gettext_with_context', 'ngettext', 'option_active_plugins', 'user_has_cap', 'map_meta_cap', 'xmlrpc_call', 'check_passwords', 'user_profile_update_errors', 'secure_signon_cookie', 'woocommerce_process_login_errors', 'woocommerce_process_registration_errors', 'update_option', 'updated_option', 'add_option', 'added_option', 'update_site_option', 'add_site_option', 'delete_site_option', 'set_transient', 'setted_transient', 'set_site_transient', 'setted_site_transient' ), true ) ) {
			// xmlrpc_call and the WooCommerce hooks pass a password positionally, where no argument name can hide it;
			// the generic option-write hooks fire for every option and transient (core/option_changed covers one option).
			return true;
		}
		// The write hooks of one option: blocked when the option's name reads like a password, key or token
		// (the same rule core/option_changed uses to hide the values).
		foreach ( array( 'pre_update_option_', 'update_option_', 'add_option_', 'pre_update_site_option_', 'update_site_option_', 'pre_add_site_option_', 'add_site_option_' ) as $prefix ) {
			if ( 0 === strpos( $hook, $prefix ) && self::secret_name( substr( $hook, strlen( $prefix ) ) ) ) {
				return true;
			}
		}
		foreach ( array( 'autoany_', 'action_scheduler_', 'http_api_', 'http_request_', 'requests-', 'password_', 'retrieve_password', 'after_password_', 'set_auth_', 'set_logged_in_', 'auth_cookie_', 'clear_auth_', 'wp_authenticate_', 'application_password_', 'wp_ajax_nopriv_heartbeat', 'pre_option_', 'option_', 'default_option_', 'pre_transient_', 'transient_', 'pre_site_transient_', 'site_transient_', 'gettext_', 'wp_mail', 'phpmailer', 'wp_new_user_notification', 'wp_password_change_notification', 'lostpassword', 'lost_password', 'new_user_email', 'new_admin_email', 'email_change', 'send_password_', 'send_email_', 'user_request_', 'wp_privacy_', 'wpmu_', 'signup_', 'newuser_', 'newblog_', 'update_welcome', 'welcome_email', 'invite_', 'recovery_mode', 'wp_recovery_mode', 'site_admin_email', 'network_admin_email' ) as $prefix ) {
			if ( 0 === strpos( $hook, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a name is a plain identifier: ASCII letters, digits and _ - . : % only.
	 *
	 * The database compares option names and meta keys without regard to case, accents, trailing spaces and
	 * invisible characters, so "wp_capabilitíes", or a name with a soft hyphen in it, would reach the real row while looking different
	 * to PHP. Names a recipe writes to must therefore be plain, and are then compared in lower case.
	 *
	 * @param string $name Option name or meta key.
	 * @return bool
	 */
	public static function plain_name( $name ) {
		return is_string( $name ) && 1 === preg_match( '/^[A-Za-z0-9_\-.:%]{1,191}$/D', $name );
	}

	/**
	 * Whether a name reads like it holds a password, key, token or other credential, such as the API keys of
	 * WordPress AI connectors. Such options are never read, shown or changed by a recipe.
	 *
	 * @param string $name Option name, hook suffix or key.
	 * @return bool
	 */
	public static function secret_name( $name ) {
		return 1 === preg_match( '/pass|pwd|secret|token|key|salt|nonce|license|licence|auth|credential|cookie|session|connector|api_?key|bearer|private/i', (string) $name );
	}

	/**
	 * Whether an option may not be changed by a recipe.
	 *
	 * @param string $option Option name.
	 * @return bool
	 */
	public static function option_blocked( $option ) {
		if ( ! self::plain_name( $option ) ) {
			return true;
		}
		$option = strtolower( (string) $option );
		if ( '' === $option || self::secret_name( $option ) || in_array( $option, array_map( 'strtolower', self::blocked_options() ), true ) ) {
			return true;
		}
		foreach ( array( '_transient', '_site_transient', 'autoany_', 'mailserver_', 'auto_update_', 'action_scheduler', 'schema-actionscheduler' ) as $prefix ) {
			if ( 0 === strpos( $option, $prefix ) ) {
				return true;
			}
		}
		// The roles of this or any other site of a network.
		return (bool) preg_match( '/user_roles$/', $option );
	}

	/**
	 * Options a recipe may not change.
	 *
	 * @return string[]
	 */
	public static function blocked_options() {
		return array( 'siteurl', 'home', 'admin_email', 'new_admin_email', 'users_can_register', 'default_role', 'active_plugins', 'active_sitewide_plugins', 'template', 'stylesheet', 'db_version', 'initial_db_version', 'cron', 'rewrite_rules', 'auth_key', 'auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt', 'secure_auth_key', 'secure_auth_salt', 'recovery_keys', 'recovery_mode_email_last_sent', 'wp_user_roles', 'adminhash', 'uninstall_plugins', 'upload_path', 'upload_url_path', 'template_root', 'stylesheet_root', 'allowedthemes', 'site_admins', 'fileupload_url', 'mailserver_pass', 'https_detection_errors', 'wp_force_deactivated_plugins', 'recently_activated', 'application_passwords', 'using_application_passwords', AutoAny_Settings::OPTION, AutoAny_Recipes::INDEX, AutoAny_Discovery::RECORD_UNTIL );
	}
}
