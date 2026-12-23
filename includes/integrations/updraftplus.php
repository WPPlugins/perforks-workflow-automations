<?php
/**
 * UpdraftPlus: start backups, react when a backup finishes.
 *
 * Uses the public "Backup Now" action hooks of UpdraftPlus (updraft_backupnow_backup_all, …_backup, …_backup_database).
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'autoany_register',
	function () {
		$group    = __( 'Backups', 'perforks-workflow-automations' );
		$requires = function () {
			return class_exists( 'UpdraftPlus' );
		};

		AutoAny_Registry::action(
			'updraftplus/backup',
			array(
				'label'          => __( 'UpdraftPlus: take a backup', 'perforks-workflow-automations' ),
				'group'          => $group,
				'requires'       => $requires,
				'requires_label' => 'UpdraftPlus',
				'fields'         => array(
					'what'    => array(
						'type'    => 'select',
						'label'   => __( 'What', 'perforks-workflow-automations' ),
						'default' => 'all',
						'options' => array(
							'all'      => __( 'Files and database', 'perforks-workflow-automations' ),
							'database' => __( 'Database only', 'perforks-workflow-automations' ),
							'files'    => __( 'Files only', 'perforks-workflow-automations' ),
						),
					),
					'nocloud' => array(
						'type'    => 'bool',
						'label'   => __( 'Keep it on the server only (do not send to remote storage)', 'perforks-workflow-automations' ),
						'default' => false,
					),
				),
				'run'            => function ( $args ) {
					// A backup covers the whole network; on multisite only a network administrator's recipe may start one.
					if ( is_multisite() && ! is_super_admin() ) {
						return new WP_Error( 'autoany_network', __( 'On a multisite network this step only runs for recipes owned by a network administrator.', 'perforks-workflow-automations' ) );
					}
					if ( class_exists( 'UpdraftPlus_Options' ) && method_exists( 'UpdraftPlus_Options', 'user_can_manage' ) && ! UpdraftPlus_Options::user_can_manage() ) {
						return new WP_Error( 'autoany_cap', __( 'The recipe owner is not allowed to manage UpdraftPlus backups.', 'perforks-workflow-automations' ) );
					}
					$options = array( 'nocloud' => $args['nocloud'] ? 1 : 0 );
					$hook    = 'database' === $args['what'] ? 'updraft_backupnow_backup_database' : ( 'files' === $args['what'] ? 'updraft_backupnow_backup' : 'updraft_backupnow_backup_all' );
					if ( ! has_action( $hook ) ) {
						return new WP_Error( 'autoany_updraft', __( 'This UpdraftPlus version does not offer the backup hook.', 'perforks-workflow-automations' ) );
					}
					// The hook runs the whole first backup pass before it returns, so it is handed to WP-Cron, where
					// UpdraftPlus runs and resumes its own backups, instead of blocking this job.
					$cron_args = array( $options );
					if ( ! wp_next_scheduled( $hook, $cron_args ) ) {
						$scheduled = wp_schedule_single_event( time(), $hook, $cron_args, true );
						if ( is_wp_error( $scheduled ) ) {
							return $scheduled;
						}
					}
					// Inside WP-Cron the lock makes spawn_cron() a no-op, and with ALTERNATE_WP_CRON it would run the
					// backup in this request; the next cron pass picks the event up in both cases.
					if ( ! wp_doing_cron() && ! ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) ) {
						spawn_cron();
					}
					$messages = array(
						'all'      => __( 'Backup of the files and database queued. UpdraftPlus runs it in the background within a few minutes.', 'perforks-workflow-automations' ),
						'database' => __( 'Backup of the database queued. UpdraftPlus runs it in the background within a few minutes.', 'perforks-workflow-automations' ),
						'files'    => __( 'Backup of the files queued. UpdraftPlus runs it in the background within a few minutes.', 'perforks-workflow-automations' ),
					);
					return array(
						'message' => isset( $messages[ $args['what'] ] ) ? $messages[ $args['what'] ] : $messages['all'],
					);
				},
			)
		);

		AutoAny_Registry::trigger(
			'updraftplus/backup_finished',
			array(
				'label'          => __( 'UpdraftPlus: a backup finished', 'perforks-workflow-automations' ),
				'group'          => $group,
				'hook'           => 'updraft_final_backup_history',
				'requires'       => $requires,
				'requires_label' => 'UpdraftPlus',
				'context'        => function ( $hook_args ) {
					$history = isset( $hook_args[0] ) && is_array( $hook_args[0] ) ? $hook_args[0] : array();
					$files   = array();
					foreach ( $history as $type => $value ) {
						if ( is_array( $value ) ) {
							foreach ( $value as $file ) {
								if ( is_string( $file ) ) {
									$files[] = $file;
								}
							}
						} elseif ( is_string( $value ) && preg_match( '/\.(zip|gz|crypt)$/', $value ) ) {
							$files[] = $value;
						}
					}
					return array(
						'files' => implode( ', ', array_slice( $files, 0, 30 ) ),
						'count' => count( $files ),
					);
				},
				'tokens'         => array( 'trigger.files', 'trigger.count' ),
			)
		);
	}
);
