<?php
/**
 * Backup plugins: BackWPup and Duplicator. Start a backup, react when one finishes.
 *
 * A step only asks the backup plugin to start; the backup itself runs in that plugin's own background process,
 * so a recipe never waits minutes for it. All-in-One WP Migration is not supported: its export can only be
 * started from a browser or over its REST API, and called inside PHP it either runs the whole export in the
 * same process or ends the process with exit.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Run a WordPress ability on behalf of the recipe owner (the ability checks its own permission).
 *
 * @param string $name  Ability name.
 * @param array  $input Input.
 * @return mixed|WP_Error|null Null when the ability is not registered.
 */
function autoany_backup_ability( $name, array $input ) {
	// wp_has_ability() first: wp_get_ability() raises a "doing it wrong" notice for an unknown name.
	$ability = null;
	if ( function_exists( 'wp_get_ability' ) && function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ) {
		$ability = wp_get_ability( $name );
	}
	if ( ! $ability ) {
		return null;
	}
	// The permission is checked first, so a refusal is reported as this step's error instead of a "doing it wrong"
	// notice from execute().
	$allowed = $ability->check_permissions( $input );
	if ( true !== $allowed ) {
		return is_wp_error( $allowed ) ? $allowed : new WP_Error( 'autoany_backup_cap', __( 'The recipe owner may not start this backup.', 'perforks-workflow-automations' ) );
	}
	return $ability->execute( $input );
}

/**
 * Minimum time between two backups a recipe starts for the same job or scope, so a recipe that visitors can
 * trigger again and again cannot keep the server busy with backups.
 *
 * @param string $key   Job or scope key.
 * @param bool   $claim Take the slot (after a successful start).
 * @return bool Whether a backup for this key was started less than an hour ago.
 */
function autoany_backup_too_soon( $key, $claim = false ) {
	$name = 'autoany_backup_' . md5( (string) $key );
	if ( $claim ) {
		set_transient( $name, time(), HOUR_IN_SECONDS );
		return false;
	}
	return (bool) get_transient( $name );
}

/**
 * Result of a step that did not start a backup because one was started recently.
 *
 * @return array
 */
function autoany_backup_skipped() {
	return array(
		'message' => __( 'Not started: this recipe step already started this backup less than an hour ago.', 'perforks-workflow-automations' ),
		'skipped' => true,
	);
}

add_action(
	'autoany_register',
	function () {
		$network_error = function () {
			// A backup covers the whole network; on multisite only a network administrator's recipe may start one.
			if ( is_multisite() && ! is_super_admin() ) {
				return new WP_Error( 'autoany_network', __( 'On a multisite network this step only runs for recipes owned by a network administrator.', 'perforks-workflow-automations' ) );
			}
			return null;
		};

		/* ---------- BackWPup ---------- */

		$backwpup = function () {
			return class_exists( 'BackWPup' ) && class_exists( 'BackWPup_Job' );
		};

		AutoAny_Registry::action(
			'backwpup/run_job',
			array(
				'label'          => __( 'BackWPup: run a backup job', 'perforks-workflow-automations' ),
				'group'          => 'BackWPup',
				'requires'       => $backwpup,
				'requires_label' => 'BackWPup',
				'dangerous'      => true, // Heavy work on the server: at most one start per job and hour.
				'fields'         => array(
					'job_id' => array(
						'type'     => 'int',
						'tokens'   => false,
						'required' => true,
						'label'    => __( 'Job ID (BackWPup → Jobs)', 'perforks-workflow-automations' ),
					),
				),
				'run'            => function ( $args ) use ( $network_error ) {
					$error = $network_error();
					if ( $error ) {
						return $error;
					}
					if ( ! current_user_can( 'backwpup_jobs_start' ) ) {
						return new WP_Error( 'autoany_backwpup_cap', __( 'The recipe owner may not start BackWPup jobs.', 'perforks-workflow-automations' ) );
					}
					$job_id = (int) $args['job_id'];
					if ( $job_id <= 0 || ! class_exists( 'BackWPup_Option' ) || (int) BackWPup_Option::get( $job_id, 'jobid' ) !== $job_id ) {
						/* translators: %d: job id. */
						return new WP_Error( 'autoany_backwpup_job', sprintf( __( 'BackWPup has no job %d.', 'perforks-workflow-automations' ), $job_id ) );
					}
					if ( autoany_backup_too_soon( 'backwpup|' . $job_id ) ) {
						return autoany_backup_skipped();
					}
					$name = (string) BackWPup_Option::get( $job_id, 'name' );
					// BackWPup's own "run job" ability checks the folders and destinations, refuses a second job while one
					// runs, and starts the job in a separate request of its own.
					$result = autoany_backup_ability( 'backwpup/run-job', array( 'job_id' => $job_id ) );
					if ( null === $result ) {
						// WordPress without the Abilities API: start it the way BackWPup's "Run now" link does.
						if ( BackWPup_Job::get_working_data() ) {
							return new WP_Error( 'autoany_backwpup_running', __( 'A BackWPup job is already running.', 'perforks-workflow-automations' ) );
						}
						BackWPup_Job::get_jobrun_url( 'runnow', $job_id );
						$result = array();
					}
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					autoany_backup_too_soon( 'backwpup|' . $job_id, true );
					return array(
						/* translators: %s: job name. */
						'message' => sprintf( __( 'BackWPup job "%s" started. It runs in the background.', 'perforks-workflow-automations' ), $name ),
						'job_id'  => $job_id,
					);
				},
			)
		);

		AutoAny_Registry::trigger(
			'backwpup/job_finished',
			array(
				'label'          => __( 'BackWPup: a backup job finished', 'perforks-workflow-automations' ),
				'group'          => 'BackWPup',
				'hook'           => 'backwpup_end_job',
				'accepted_args'  => 3,
				'requires'       => $backwpup,
				'requires_label' => 'BackWPup',
				'fields'         => array(
					'job_id' => array(
						'type'   => 'int',
						'tokens' => false,
						'label'  => __( 'Only this job ID (0 = any job)', 'perforks-workflow-automations' ),
					),
				),
				'context'        => function ( $hook_args, $args ) {
					$job    = isset( $hook_args[0] ) && is_array( $hook_args[0] ) ? $hook_args[0] : array();
					$job_id = isset( $job['jobid'] ) ? (int) $job['jobid'] : 0;
					if ( ! empty( $args['job_id'] ) && (int) $args['job_id'] !== $job_id ) {
						return false;
					}
					$run      = isset( $hook_args[2] ) && is_object( $hook_args[2] ) ? $hook_args[2] : null;
					$errors   = $run && isset( $run->errors ) ? (int) $run->errors : 0;
					$warnings = $run && isset( $run->warnings ) ? (int) $run->warnings : 0;
					return array(
						'job'      => array(
							'id'   => $job_id,
							'name' => isset( $job['name'] ) ? (string) $job['name'] : '',
						),
						'file'     => isset( $hook_args[1] ) && is_string( $hook_args[1] ) ? basename( $hook_args[1] ) : '',
						'errors'   => $errors,
						'warnings' => $warnings,
						'status'   => $errors ? 'error' : ( $warnings ? 'warning' : 'ok' ),
					);
				},
				'tokens'         => array( 'trigger.job.id', 'trigger.job.name', 'trigger.file', 'trigger.status', 'trigger.errors', 'trigger.warnings' ),
			)
		);

		/* ---------- Duplicator ---------- */

		$duplicator = function () {
			return class_exists( '\Duplicator\Package\BackupRequestService' ) && function_exists( 'wp_has_ability' );
		};

		AutoAny_Registry::action(
			'duplicator/backup',
			array(
				'label'          => __( 'Duplicator: create a backup', 'perforks-workflow-automations' ),
				'group'          => 'Duplicator',
				'requires'       => $duplicator,
				'requires_label' => 'Duplicator',
				'dangerous'      => true, // Heavy work on the server: at most one start per scope and hour.
				'fields'         => array(
					'scope' => array(
						'type'    => 'select',
						'tokens'  => false,
						'label'   => __( 'What', 'perforks-workflow-automations' ),
						'default' => 'template',
						'options' => array(
							'template' => __( 'As the default template says (with its filters)', 'perforks-workflow-automations' ),
							'all'      => __( 'Whole site (files and database)', 'perforks-workflow-automations' ),
							'database' => __( 'Database only', 'perforks-workflow-automations' ),
						),
					),
				),
				'run'            => function ( $args ) use ( $network_error ) {
					$error = $network_error();
					if ( $error ) {
						return $error;
					}
					if ( autoany_backup_too_soon( 'duplicator|' . $args['scope'] ) ) {
						return autoany_backup_skipped();
					}
					$input = array( 'reason' => 'Perforks Workflow Automations' );
					if ( in_array( $args['scope'], array( 'all', 'database' ), true ) ) {
						$input['scope'] = $args['scope'];
					}
					// Duplicator's own ability checks the owner's Duplicator permission, refuses a second backup while one
					// runs and queues the backup for its background builder.
					$result = autoany_backup_ability( 'duplicator/backup-queue', $input );
					if ( null === $result ) {
						return new WP_Error( 'autoany_duplicator', __( 'This Duplicator version does not offer its backup ability (it needs WordPress 6.9 or later).', 'perforks-workflow-automations' ) );
					}
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					autoany_backup_too_soon( 'duplicator|' . $args['scope'], true );
					$id = is_array( $result ) && isset( $result['id'] ) ? (int) $result['id'] : 0;
					return array(
						/* translators: %d: backup id. */
						'message' => sprintf( __( 'Duplicator backup %d queued. Duplicator builds it in the background.', 'perforks-workflow-automations' ), $id ),
						'id'      => $id,
					);
				},
			)
		);

		$package_context = function ( $package ) {
			if ( ! is_object( $package ) || ! method_exists( $package, 'getId' ) ) {
				return false;
			}
			return array(
				'backup' => array(
					'id'      => (int) $package->getId(),
					'name'    => method_exists( $package, 'getName' ) ? (string) $package->getName() : '',
					'created' => method_exists( $package, 'getCreated' ) ? (string) $package->getCreated() : '',
				),
			);
		};

		AutoAny_Registry::trigger(
			'duplicator/backup_finished',
			array(
				'label'          => __( 'Duplicator: a backup was built', 'perforks-workflow-automations' ),
				'group'          => 'Duplicator',
				'hook'           => 'duplicator_build_completed',
				'requires'       => $duplicator,
				'requires_label' => 'Duplicator',
				'context'        => function ( $hook_args ) use ( $package_context ) {
					return $package_context( isset( $hook_args[0] ) ? $hook_args[0] : null );
				},
				'tokens'         => array( 'trigger.backup.id', 'trigger.backup.name', 'trigger.backup.created' ),
			)
		);

		AutoAny_Registry::trigger(
			'duplicator/backup_failed',
			array(
				'label'          => __( 'Duplicator: a backup failed', 'perforks-workflow-automations' ),
				'group'          => 'Duplicator',
				'hook'           => 'duplicator_build_fail',
				'accepted_args'  => 3,
				'requires'       => $duplicator,
				'requires_label' => 'Duplicator',
				'context'        => function ( $hook_args ) use ( $package_context ) {
					$context = $package_context( isset( $hook_args[0] ) ? $hook_args[0] : null );
					if ( $context ) {
						$error            = isset( $hook_args[2] ) ? $hook_args[2] : null;
						$context['error'] = $error instanceof Throwable ? autoany_cut( wp_strip_all_tags( $error->getMessage() ), 500 ) : '';
					}
					return $context;
				},
				'tokens'         => array( 'trigger.backup.id', 'trigger.backup.name', 'trigger.error' ),
			)
		);
	}
);
