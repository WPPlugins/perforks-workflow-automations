<?php
/**
 * Plugin settings.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and sanitizes the settings option.
 */
final class AutoAny_Settings {

	const OPTION = 'autoany_settings';

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'notify_emails'    => array(),
			'notify_on'        => 'failure', // failure | always | never.
			'throttle_minutes' => 60,
			'log_days'         => 30,
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Sanitize and save.
	 *
	 * @param array $input Raw input.
	 * @return array Saved settings.
	 */
	public static function save( array $input ) {
		$clean = self::defaults();

		$clean['notify_emails'] = self::parse_emails( isset( $input['notify_emails'] ) ? $input['notify_emails'] : '' );

		$on                 = isset( $input['notify_on'] ) ? sanitize_key( $input['notify_on'] ) : 'failure';
		$clean['notify_on'] = in_array( $on, array( 'failure', 'always', 'never' ), true ) ? $on : 'failure';

		$clean['throttle_minutes'] = isset( $input['throttle_minutes'] ) ? max( 0, min( 1440, absint( $input['throttle_minutes'] ) ) ) : 60;
		$clean['log_days']         = isset( $input['log_days'] ) ? max( 1, min( 365, absint( $input['log_days'] ) ) ) : 30;

		update_option( self::OPTION, $clean, false );
		return $clean;
	}

	/**
	 * Turn "a@b.c, d@e.f\n..." (or an array) into a list of valid unique emails.
	 *
	 * @param string|array $raw Raw value.
	 * @return string[]
	 */
	public static function parse_emails( $raw ) {
		if ( is_array( $raw ) ) {
			$raw = implode( ',', $raw );
		}
		$parts = preg_split( '/[\s,;]+/', (string) $raw );
		$out   = array();
		foreach ( (array) $parts as $part ) {
			$email = sanitize_email( $part );
			if ( $email && is_email( $email ) ) {
				$out[ strtolower( $email ) ] = $email;
			}
		}
		return array_values( $out );
	}
}
