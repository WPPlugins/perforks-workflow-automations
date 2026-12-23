<?php
/**
 * Database tables for runs and run steps.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the plugin tables.
 */
final class AutoAny_DB {

	const SCHEMA_VERSION = '2';

	/**
	 * Runs table name.
	 *
	 * @return string
	 */
	public static function runs() {
		global $wpdb;
		return $wpdb->prefix . 'autoany_runs';
	}

	/**
	 * Steps table name.
	 *
	 * @return string
	 */
	public static function steps() {
		global $wpdb;
		return $wpdb->prefix . 'autoany_run_steps';
	}

	/**
	 * Hooks table name (hooks found in the code of WordPress, plugins and theme).
	 *
	 * @return string
	 */
	public static function hooks() {
		global $wpdb;
		return $wpdb->prefix . 'autoany_hooks';
	}

	/**
	 * Create or upgrade tables when the schema version changes.
	 */
	public static function maybe_install() {
		if ( get_option( 'autoany_db_version' ) === self::SCHEMA_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$runs    = self::runs();
		$steps   = self::steps();

		$errors = array();
		dbDelta(
			"CREATE TABLE {$runs} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				recipe_id bigint(20) unsigned NOT NULL DEFAULT 0,
				trigger_label varchar(191) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'running',
				context longtext NULL,
				error text NULL,
				started_at datetime NOT NULL,
				finished_at datetime NULL,
				PRIMARY KEY  (id),
				KEY recipe_id (recipe_id),
				KEY status (status),
				KEY started_at (started_at)
			) {$charset};"
		);
		if ( '' !== (string) $wpdb->last_error ) {
			$errors[] = (string) $wpdb->last_error;
		}
		dbDelta(
			"CREATE TABLE {$steps} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				run_id bigint(20) unsigned NOT NULL DEFAULT 0,
				step_index int(11) NOT NULL DEFAULT 0,
				action varchar(100) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT '',
				message text NULL,
				output longtext NULL,
				duration_ms int(11) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY run_id (run_id)
			) {$charset};"
		);
		if ( '' !== (string) $wpdb->last_error ) {
			$errors[] = (string) $wpdb->last_error;
		}
		$hooks = self::hooks();
		dbDelta(
			"CREATE TABLE {$hooks} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				source varchar(191) NOT NULL DEFAULT '',
				name varchar(191) NOT NULL DEFAULT '',
				type varchar(10) NOT NULL DEFAULT 'action',
				args smallint(5) unsigned NOT NULL DEFAULT 0,
				params text NULL,
				summary text NULL,
				file varchar(255) NOT NULL DEFAULT '',
				dynamic tinyint(1) NOT NULL DEFAULT 0,
				deprecated tinyint(1) NOT NULL DEFAULT 0,
				occurrences int(11) unsigned NOT NULL DEFAULT 1,
				PRIMARY KEY  (id),
				KEY name (name),
				KEY source (source)
			) {$charset};"
		);
		if ( '' !== (string) $wpdb->last_error ) {
			$errors[] = (string) $wpdb->last_error;
		}
		if ( self::missing() ) {
			// Not recorded, so the next request tries again; the admin screens show which tables are missing and why.
			update_option( 'autoany_db_error', implode( ' ', array_unique( $errors ) ), false );
			return;
		}
		if ( false !== get_option( 'autoany_db_error', false ) ) {
			delete_option( 'autoany_db_error' );
			if ( class_exists( 'AutoAny_Hooks' ) ) {
				AutoAny_Hooks::queue_changed(); // The hook list could not be filled while the tables were missing.
			}
		}
		update_option( 'autoany_db_version', self::SCHEMA_VERSION, true ); // Autoloaded: maybe_install() reads it on every request.
	}

	/**
	 * Whether the plugin tables exist and are up to date.
	 *
	 * @return bool
	 */
	public static function ready() {
		return get_option( 'autoany_db_version' ) === self::SCHEMA_VERSION;
	}

	/**
	 * Tables of the plugin that do not exist.
	 *
	 * @return string[]
	 */
	public static function missing() {
		global $wpdb;
		$missing = array();
		foreach ( array( self::runs(), self::steps(), self::hooks() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking that the tables were just created; nothing to cache.
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				$missing[] = $table;
			}
		}
		return $missing;
	}
}
