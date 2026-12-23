<?php
/**
 * WP-CLI commands.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manage Perforks Workflow Automations recipes.
 */
class AutoAny_CLI {

	/**
	 * List recipes.
	 *
	 * @subcommand list
	 */
	public function list_( $args, $assoc ) {
		$rows = array();
		foreach ( AutoAny_Recipes::all() as $r ) {
			$next   = AutoAny_Recipes::next_run( $r['id'] );
			$last   = AutoAny_Log::last_for( $r['id'] );
			$rows[] = array(
				'id'       => $r['id'],
				'name'     => $r['name'],
				'status'   => 'publish' === $r['status'] ? 'active' : 'paused',
				'when'     => AutoAny_Recipes::describe_trigger( $r ),
				'next_run' => $next ? wp_date( 'Y-m-d H:i', $next ) : '',
				'last'     => $last ? $last['status'] : '',
			);
		}
		WP_CLI\Utils\format_items( isset( $assoc['format'] ) ? $assoc['format'] : 'table', $rows, array( 'id', 'name', 'status', 'when', 'next_run', 'last' ) );
	}

	/**
	 * Run a recipe now, in this process.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Recipe id.
	 */
	public function run( $args ) {
		$run_id = AutoAny_Runner::start( (int) $args[0], array( 'manual' => true, 'by' => 'WP-CLI' ), 'WP-CLI' );
		if ( ! $run_id ) {
			WP_CLI::error( 'Recipe not found or not active.' );
		}
		$run = AutoAny_Log::get_run( $run_id );
		foreach ( AutoAny_Log::steps( $run_id ) as $s ) {
			WP_CLI::log( sprintf( '%d. %s [%s] %s', $s['step_index'] + 1, $s['action'], $s['status'], $s['message'] ) );
		}
		if ( 'failed' === $run['status'] ) {
			WP_CLI::error( 'Run #' . $run_id . ' failed: ' . $run['error'] ); // Exits with status 1, so scripts see the failure.
		}
		WP_CLI::success( 'Run #' . $run_id . ': ' . $run['status'] );
	}

	/**
	 * Add a recipe from a template.
	 *
	 * ## OPTIONS
	 *
	 * <template>
	 * : Template key (weekly-updates, backup-then-update, wordfence-3-days, share-on-publish, email-on-publish, cf7-forward, monthly-cleanup).
	 *
	 * [--activate]
	 * : Activate right away. For templates that update code or change settings, this flag is the explicit confirmation
	 * that the admin screens ask for.
	 */
	public function template( $args, $assoc ) {
		if ( ! get_current_user_id() || ! current_user_can( 'manage_options' ) ) {
			WP_CLI::error( 'Recipes run with the rights of their owner. Add --user=<administrator login> so the new recipe has one.' );
		}
		$id = AutoAny_Templates::create( $args[0] );
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id->get_error_message() );
		}
		if ( ! empty( $assoc['activate'] ) ) {
			if ( AutoAny_Recipes::set_active( $id, true ) ) {
				WP_CLI::success( 'Recipe #' . $id . ' created and activated.' );
				return;
			}
			WP_CLI::warning( 'Recipe #' . $id . ' could not be activated; it stays paused.' );
		}
		WP_CLI::success( 'Recipe #' . $id . ' created.' );
	}

	/**
	 * Hooks in the code of WordPress, every plugin and the theme.
	 *
	 * ## OPTIONS
	 *
	 * <command>
	 * : scan | status | search | info
	 *
	 * [<value>...]
	 * : For scan: a source key (core, plugin:<file>, theme:<slug>) or "all". For search: words. For info: a hook name.
	 *
	 * [--type=<type>]
	 * : For search: action or filter.
	 *
	 * [--limit=<n>]
	 * : For search: how many (default 30).
	 *
	 * ## EXAMPLES
	 *
	 *     wp perforks-workflow-automations hooks scan all
	 *     wp perforks-workflow-automations hooks search order paid --type=action
	 *     wp perforks-workflow-automations hooks info woocommerce_payment_complete
	 */
	public function hooks( $args, $assoc ) {
		$cmd   = isset( $args[0] ) ? $args[0] : 'status';
		$value = isset( $args[1] ) ? implode( ' ', array_slice( $args, 1 ) ) : '';
		switch ( $cmd ) {
			case 'scan':
				$keys = ( '' === $value || 'all' === $value ) ? array_keys( AutoAny_Hooks::sources() ) : array( $value );
				foreach ( $keys as $key ) {
					$t = microtime( true );
					AutoAny_Hooks::queue( $key ); // Marks it; the scan below does the work right away.
					AutoAny_Hooks::scan( $key, 0 );
					$scans = AutoAny_Hooks::scans();
					WP_CLI::log( sprintf( '%-60s %5d hooks  %.1fs', $key, isset( $scans[ $key ] ) ? $scans[ $key ]['count'] : 0, microtime( true ) - $t ) );
				}
				WP_CLI::success( 'Scanned ' . count( $keys ) . ' source(s).' );
				return;
			case 'search':
				$res = AutoAny_Hooks::search( $value, isset( $assoc['type'] ) ? $assoc['type'] : '', '', isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 30 );
				$rows = array();
				foreach ( $res['items'] as $h ) {
					$rows[] = array(
						'hook'    => $h['name'],
						'type'    => $h['type'],
						'args'    => $h['args'],
						'owner'   => $h['owner'],
						'summary' => mb_substr( $h['summary'], 0, 70 ),
					);
				}
				WP_CLI\Utils\format_items( 'table', $rows, array( 'hook', 'type', 'args', 'owner', 'summary' ) );
				WP_CLI::log( $res['total'] . ' match(es).' );
				return;
			case 'info':
				$d = AutoAny_Hooks::details( $value );
				if ( ! $d ) {
					WP_CLI::error( 'Unknown hook (not found in the scanned code).' );
				}
				WP_CLI::log( wp_json_encode( $d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
				return;
			default:
				$rows = array();
				foreach ( AutoAny_Hooks::scans() as $key => $s ) {
					$rows[] = array(
						'source'  => $key,
						'name'    => $s['name'],
						'version' => $s['version'],
						'hooks'   => $s['count'],
						'status'  => $s['status'],
						'scanned' => $s['scanned'] ? wp_date( 'Y-m-d H:i', $s['scanned'] ) : '',
					);
				}
				WP_CLI\Utils\format_items( 'table', $rows, array( 'source', 'name', 'version', 'hooks', 'status', 'scanned' ) );
		}
	}

	/**
	 * Show the recent run log.
	 *
	 * [--limit=<n>]
	 * : How many.
	 */
	public function log( $args, $assoc ) {
		$rows = AutoAny_Log::recent( isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 20 );
		WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'recipe_id', 'trigger_label', 'status', 'error', 'started_at' ) );
	}
}
