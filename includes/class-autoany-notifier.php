<?php
/**
 * Email notifications for failed (or all) runs.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends notification emails to the addresses set in Settings and in each recipe.
 */
final class AutoAny_Notifier {

	/**
	 * Called when a run finishes.
	 *
	 * @param int $run_id Run.
	 */
	public static function run_finished( $run_id ) {
		$run = AutoAny_Log::get_run( $run_id );
		if ( ! $run ) {
			return;
		}
		$recipe = AutoAny_Recipes::get( (int) $run['recipe_id'] );
		$mode   = self::mode_for( $recipe );
		$failed = 'failed' === $run['status'];

		if ( 'never' === $mode || ( 'failure' === $mode && ! $failed ) || ! in_array( $run['status'], array( 'success', 'failed' ), true ) ) {
			return;
		}

		$recipients = self::recipients_for( $recipe );
		if ( empty( $recipients ) ) {
			return;
		}

		// Do not flood the inbox: the same error of the same recipe is sent once per throttle window. Numbers are left
		// out of the comparison, because error texts often carry a time, size or id that differs on every run.
		if ( $failed ) {
			$minutes = (int) AutoAny_Settings::get( 'throttle_minutes' );
			$key     = 'autoany_ntf_' . md5( $run['recipe_id'] . '|' . preg_replace( '/\d+/', '#', (string) $run['error'] ) );
			if ( $minutes > 0 && get_transient( $key ) ) {
				return;
			}
			if ( $minutes > 0 ) {
				set_transient( $key, 1, $minutes * MINUTE_IN_SECONDS );
			}
		}

		$name  = $recipe ? $recipe['name'] : '#' . $run['recipe_id'];
		$steps = AutoAny_Log::steps( $run_id );

		$subject = $failed
			/* translators: 1: site name, 2: recipe name. */
			? sprintf( __( '[%1$s] Automation failed: %2$s', 'perforks-workflow-automations' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $name )
			/* translators: 1: site name, 2: recipe name. */
			: sprintf( __( '[%1$s] Automation finished: %2$s', 'perforks-workflow-automations' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $name );

		self::send( $recipients, $subject, self::body( $run, $name, $steps ) );
	}

	/**
	 * Notification mode for a recipe (recipe override, else global).
	 *
	 * @param array|null $recipe Recipe.
	 * @return string
	 */
	public static function mode_for( $recipe ) {
		$mode = $recipe && isset( $recipe['data']['notify']['on'] ) ? $recipe['data']['notify']['on'] : 'inherit';
		return 'inherit' === $mode ? (string) AutoAny_Settings::get( 'notify_on' ) : $mode;
	}

	/**
	 * Global + recipe recipients.
	 *
	 * @param array|null $recipe Recipe.
	 * @return string[]
	 */
	public static function recipients_for( $recipe ) {
		$emails = (array) AutoAny_Settings::get( 'notify_emails' );
		if ( $recipe && ! empty( $recipe['data']['notify']['emails'] ) ) {
			$emails = array_merge( $emails, (array) $recipe['data']['notify']['emails'] );
		}
		return AutoAny_Settings::parse_emails( $emails );
	}

	/**
	 * Notify about a background job that crashed (fatal error / time limit) before the run could record it.
	 *
	 * @param int    $action_id Action Scheduler action id.
	 * @param string $message   Error.
	 * @param int    $timeout   Optional. Seconds, when Action Scheduler only reports that the job ran too long: the
	 *                          process may still be working, so a run that is still executing is looked at again later.
	 */
	public static function job_crashed( $action_id, $message, $timeout = 0 ) {
		if ( ! class_exists( 'ActionScheduler' ) ) {
			return;
		}
		$action = ActionScheduler::store()->fetch_action( $action_id );
		if ( ! $action || AUTOANY_GROUP !== $action->get_group() ) {
			return;
		}
		// Only the jobs that execute recipes are reported. The hook scanner and the cleanup heal themselves.
		if ( ! in_array( $action->get_hook(), array( 'autoany_event', 'autoany_scheduled', 'autoany_resume' ), true ) ) {
			return;
		}
		$args      = $action->get_args();
		$recipe_id = 0;
		$run_id    = 0;
		if ( 'autoany_resume' === $action->get_hook() ) {
			$run_id = isset( $args[0] ) ? (int) $args[0] : 0;
		} else {
			$recipe_id = isset( $args[0] ) ? (int) $args[0] : 0;
			if ( isset( $args[1] ) && is_array( $args[1] ) && isset( $args[1]['_run'] ) ) {
				$run_id = (int) $args[1]['_run']; // The job names its own run.
			} elseif ( AutoAny_Runner::$current_run && ! $timeout ) {
				$run_id = AutoAny_Runner::$current_run; // The crash happened in this process, which knows its run.
			} else {
				// Reported from another process: only a single executing run of the recipe can be the one.
				$running = AutoAny_Log::open_runs( $recipe_id, true );
				$run_id  = 1 === count( $running ) ? (int) $running[0] : 0;
			}
		}
		// Only a run that was executing can have crashed. One that waits in a delay, is still queued or has already
		// finished is left as it is; the crash is then reported without touching any run.
		$run = $run_id ? AutoAny_Log::get_run( $run_id ) : null;
		if ( $run && ! $recipe_id ) {
			$recipe_id = (int) $run['recipe_id'];
		}
		if ( ! $run || 'running' !== $run['status'] ) {
			$run_id = 0;
		}

		// Action Scheduler calls a job that runs longer than its limit failed, but the process may still be working
		// (a long update step). While it holds the run's lock, nothing is closed: the run is looked at again later.
		if ( $run_id && $timeout && AutoAny_Runner::is_alive( $run_id ) ) {
			self::schedule_check( $run_id, $timeout );
			return;
		}

		/* translators: %s: error message. */
		$error = sprintf( __( 'The background job stopped unexpectedly: %s', 'perforks-workflow-automations' ), $message );
		if ( $run_id ) {
			AutoAny_Runner::finish( $run_id, 'failed', $error ); // Sends the normal failure email.
			return;
		}

		$recipe     = $recipe_id ? AutoAny_Recipes::get( $recipe_id ) : null;
		$recipients = self::recipients_for( $recipe );
		if ( $recipients && 'never' !== self::mode_for( $recipe ) ) {
			// Same throttle as failed runs.
			$minutes = (int) AutoAny_Settings::get( 'throttle_minutes' );
			$key     = 'autoany_ntf_' . md5( 'job|' . $recipe_id . '|' . preg_replace( '/\d+/', '#', $error ) );
			if ( $minutes > 0 && get_transient( $key ) ) {
				return;
			}
			if ( $minutes > 0 ) {
				set_transient( $key, 1, $minutes * MINUTE_IN_SECONDS );
			}
			/* translators: %s: site name. */
			self::send( $recipients, sprintf( __( '[%s] Automation job crashed', 'perforks-workflow-automations' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ), '<p>' . esc_html( $error ) . '</p>' );
		}
	}

	/**
	 * A run whose job timed out while its process was still working: close it once that process is gone without
	 * having finished it, otherwise look again later.
	 *
	 * @param int $run_id  Run.
	 * @param int $timeout Seconds of Action Scheduler's time-out.
	 */
	public static function check_run( $run_id, $timeout ) {
		$run = AutoAny_Log::get_run( $run_id );
		if ( ! $run || 'running' !== $run['status'] ) {
			return; // Finished, or waiting in a delay: the process ended it normally.
		}
		if ( AutoAny_Runner::is_alive( $run_id ) ) {
			self::schedule_check( $run_id, $timeout );
			return;
		}
		/* translators: %d: seconds. */
		$message = sprintf( __( 'it did not finish within %d seconds', 'perforks-workflow-automations' ), (int) $timeout );
		/* translators: %s: error message. */
		AutoAny_Runner::finish( $run_id, 'failed', sprintf( __( 'The background job stopped unexpectedly: %s', 'perforks-workflow-automations' ), $message ) );
	}

	/**
	 * Look at a run again in five minutes.
	 *
	 * @param int $run_id  Run.
	 * @param int $timeout Seconds of Action Scheduler's time-out.
	 */
	private static function schedule_check( $run_id, $timeout ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 5 * MINUTE_IN_SECONDS, 'autoany_check_run', array( (int) $run_id, (int) $timeout ), AUTOANY_GROUP );
		}
	}

	/**
	 * Send a test email.
	 *
	 * @return bool|WP_Error
	 */
	public static function send_test() {
		$recipients = AutoAny_Settings::parse_emails( AutoAny_Settings::get( 'notify_emails' ) );
		if ( empty( $recipients ) ) {
			return new WP_Error( 'autoany_no_recipients', __( 'Add at least one email address first.', 'perforks-workflow-automations' ) );
		}
		/* translators: %s: site name. */
		$subject = sprintf( __( '[%s] Perforks Workflow Automations test email', 'perforks-workflow-automations' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		$body    = '<p>' . esc_html__( 'Notifications work. You will receive an email like this when an automation fails.', 'perforks-workflow-automations' ) . '</p>';
		return self::send( $recipients, $subject, $body ) ? true : new WP_Error( 'autoany_mail', __( 'WordPress could not send the email. Check the mail settings of the site.', 'perforks-workflow-automations' ) );
	}

	/**
	 * HTML body.
	 *
	 * @param array  $run   Run.
	 * @param string $name  Recipe name.
	 * @param array  $steps Steps.
	 * @return string
	 */
	private static function body( array $run, $name, array $steps ) {
		$failed = 'failed' === $run['status'];
		$color  = $failed ? '#b32d2e' : '#00a32a';
		$html   = '<div style="font-family:-apple-system,Segoe UI,Roboto,sans-serif;font-size:14px;color:#1d2327;max-width:640px">';
		$html  .= '<h2 style="margin:0 0 8px;color:' . $color . '">' . esc_html( $failed ? __( 'An automation failed', 'perforks-workflow-automations' ) : __( 'An automation finished', 'perforks-workflow-automations' ) ) . '</h2>';
		$html  .= '<p style="margin:0 0 16px"><strong>' . esc_html( $name ) . '</strong> · ' . esc_html( $run['trigger_label'] ) . ' · ' . esc_html( get_date_from_gmt( $run['started_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) . '</p>';
		if ( $failed && '' !== (string) $run['error'] ) {
			$html .= '<pre style="white-space:pre-wrap;background:#fcf0f1;border-left:4px solid #b32d2e;padding:10px;margin:0 0 16px">' . esc_html( $run['error'] ) . '</pre>';
		}
		if ( $steps ) {
			$html .= '<table cellpadding="6" style="border-collapse:collapse;width:100%;margin:0 0 16px">';
			foreach ( $steps as $s ) {
				$def   = AutoAny_Registry::get_action( $s['action'] );
				$ok    = 'success' === $s['status'];
				$html .= '<tr style="border-bottom:1px solid #dcdcde"><td>' . ( $ok ? '✔' : '✖' ) . '</td><td>' . esc_html( ( (int) $s['step_index'] + 1 ) . '. ' . ( $def ? $def['label'] : $s['action'] ) ) . '</td><td style="color:#50575e">' . esc_html( $s['message'] ) . '</td></tr>';
			}
			$html .= '</table>';
		}
		$url   = admin_url( 'admin.php?page=perforks-workflow-automations-log&run=' . (int) $run['id'] );
		$html .= '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Open the run log', 'perforks-workflow-automations' ) . '</a></p>';
		$html .= '<p style="color:#787c82;font-size:12px">' . esc_html__( 'Sent by Perforks Workflow Automations. Change recipients in Workflow Automation → Settings.', 'perforks-workflow-automations' ) . '</p></div>';
		return $html;
	}

	/**
	 * Send an HTML email.
	 *
	 * @param string[] $to      Recipients.
	 * @param string   $subject Subject.
	 * @param string   $html    Body.
	 * @return bool
	 */
	private static function send( array $to, $subject, $html ) {
		return wp_mail( $to, $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
	}
}
