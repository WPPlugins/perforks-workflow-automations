<?php
/**
 * Remove all data of Perforks Workflow Automations.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove everything this plugin stored on the current site.
 */
function autoany_uninstall_site() {
	global $wpdb;

	$ids = get_posts(
		array(
			'post_type'      => 'autoany_recipe',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}

	delete_transient( 'autoany_cleanup_checked' ); // Also clears it from a persistent object cache.

	foreach ( array( 'autoany_settings', 'autoany_event_index', 'autoany_db_version', 'autoany_db_error', 'autoany_resync', 'autoany_record_until', 'autoany_recorded_hooks', 'autoany_seen_updates', 'autoany_hook_scans', 'autoany_bad_updates', 'autoany_templates_added', 'autoany_templates_seen' ) as $option ) {
		delete_option( $option );
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Removing this plugin's own tables and rows; table names come from $wpdb->prefix.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}autoany_run_steps" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}autoany_runs" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}autoany_hooks" );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'autoany_hookscan_' ) . '%' ) );
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_autoany_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_autoany_' ) . '%'
		)
	);

	// Background jobs of this plugin, finished ones too. Their arguments are only ids (recipe, run, step, scanned
	// source), never event data; they are removed so that nothing of the plugin is left behind.
	$groups  = $wpdb->prefix . 'actionscheduler_groups';
	$actions = $wpdb->prefix . 'actionscheduler_actions';
	$logs    = $wpdb->prefix . 'actionscheduler_logs';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $groups ) ) ) === $groups ) {
		$group_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE slug = %s', $groups, 'perforks-workflow-automations' ) );
		if ( $group_id ) {
			$wpdb->query( $wpdb->prepare( 'DELETE l FROM %i l INNER JOIN %i a ON a.action_id = l.action_id WHERE a.group_id = %d', $logs, $actions, $group_id ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE group_id = %d', $actions, $group_id ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE group_id = %d', $groups, $group_id ) );
		}
	}
	// phpcs:enable

	// Rollback copies (normally already deleted after each update).
	$uploads = wp_upload_dir( null, false );
	$dir     = trailingslashit( $uploads['basedir'] ) . 'perforks-workflow-automations-rollback';
	if ( is_dir( $dir ) ) {
		foreach ( (array) scandir( $dir ) as $name ) {
			$file = $dir . '/' . $name;
			if ( '.' !== $name && '..' !== $name && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty folder of our own.
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $autoany_site_id ) {
		switch_to_blog( $autoany_site_id );
		autoany_uninstall_site();
		restore_current_blog();
	}
} else {
	autoany_uninstall_site();
}
