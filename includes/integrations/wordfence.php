<?php
/**
 * Wordfence: start a malware scan on the user's own schedule.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'autoany_register',
	function () {
		AutoAny_Registry::action(
			'wordfence/scan',
			array(
				'label'          => __( 'Wordfence: start a scan', 'perforks-workflow-automations' ),
				'group'          => __( 'Security', 'perforks-workflow-automations' ),
				'requires'       => function () {
					return class_exists( 'wordfence' );
				},
				'requires_label' => 'Wordfence',
				'run'            => function () {
					// Wordfence scans the whole network; its own screens leave that to network administrators.
					if ( is_multisite() && ! is_super_admin() ) {
						return new WP_Error( 'autoany_network', __( 'On a multisite network this step only runs for recipes owned by a network administrator.', 'perforks-workflow-automations' ) );
					}
					if ( ! class_exists( 'wfScanEngine' ) && defined( 'WORDFENCE_PATH' ) && file_exists( WORDFENCE_PATH . 'lib/wfScanEngine.php' ) ) {
						require_once WORDFENCE_PATH . 'lib/wfScanEngine.php';
					}
					if ( ! class_exists( 'wfScanEngine' ) || ! method_exists( 'wfScanEngine', 'startScan' ) ) {
						return new WP_Error( 'autoany_wordfence', __( 'This Wordfence version does not offer a way to start scans.', 'perforks-workflow-automations' ) );
					}
					$has_config = class_exists( 'wfConfig' );
					if ( $has_config && '' === (string) wfConfig::get( 'apiKey' ) ) {
						return new WP_Error( 'autoany_wordfence_key', __( 'Wordfence has no licence key yet, so it cannot scan. Finish the Wordfence setup (a free licence is enough) and the scans will run.', 'perforks-workflow-automations' ) );
					}
					// startScan() returns an error text, or false for "no error". A start that fails later only leaves its
					// reason in lastScanCompleted, so compare it with the value from before the call.
					$before = $has_config ? (string) wfConfig::get( 'lastScanCompleted' ) : '';
					$result = wfScanEngine::startScan();
					if ( is_string( $result ) && '' !== $result ) {
						return new WP_Error( 'autoany_wordfence', wp_strip_all_tags( $result ) );
					}
					$after = $has_config ? (string) wfConfig::get( 'lastScanCompleted' ) : '';
					if ( $after !== $before && '' !== $after && 'ok' !== $after ) {
						/* translators: %s: reason given by Wordfence. */
						return new WP_Error( 'autoany_wordfence', sprintf( __( 'Wordfence could not start the scan: %s', 'perforks-workflow-automations' ), wp_strip_all_tags( $after ) ) );
					}
					return array( 'message' => __( 'Scan started. Wordfence emails its own results as configured in Wordfence.', 'perforks-workflow-automations' ) );
				},
			)
		);
	}
);
