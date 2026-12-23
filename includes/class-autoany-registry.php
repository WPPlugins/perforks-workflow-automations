<?php
/**
 * Registry of triggers and actions.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Holds every trigger and action that integrations (ours or third-party) register.
 *
 * Trigger definition keys:
 *   label, group, kind ('event'|'schedule'|'manual'), hook (string hook name, or a Closure / array callable
 *   ( $trigger_args ) returning a hook; a plain string is always a hook name, never called),
 *   accepted_args (int, or a Closure / array callable( $trigger_args )), context (callable( array $hook_args, array $trigger_args ) → array|false),
 *   fields (array), tokens (string[] for documentation), requires (callable → bool), requires_label (string).
 *
 * Action definition keys:
 *   label, group, fields, run (callable( array $args, array $context ) → array|WP_Error), requires, requires_label,
 *   dangerous (bool: needs confirmation when saving a recipe).
 *
 * Field definition keys: type (text|textarea|html|email|url|int|bool|select|json|datetime|time|list), label, default,
 *   options (for select), required (bool), help, suggest (list offered by the builder: hooks, cron_events, abilities,
 *   ability_input, plugins, plugins_or_themes, post_types, weekdays, order_statuses, cf7_forms), show_if ( field => values ),
 *   raw (bool, json fields only: trigger and step data is inserted as is instead of with its markup removed; only for
 *   values that leave the site as JSON), untrusted (callable( string ) → string: extra cleaning of trigger and step
 *   data in this field, before the cleaning its type always gets).
 */
final class AutoAny_Registry {

	/**
	 * Triggers.
	 *
	 * @var array
	 */
	private static $triggers = array();

	/**
	 * Actions.
	 *
	 * @var array
	 */
	private static $actions = array();

	/**
	 * Register a trigger.
	 *
	 * @param string $id  Unique id, e.g. "core/post_published".
	 * @param array  $def Definition.
	 */
	public static function trigger( $id, array $def ) {
		self::$triggers[ $id ] = wp_parse_args(
			$def,
			array(
				'label'          => $id,
				'group'          => __( 'Other', 'perforks-workflow-automations' ),
				'kind'           => 'event',
				'hook'           => '',
				'accepted_args'  => 1,
				'context'        => null,
				'fields'         => array(),
				'tokens'         => array(),
				'requires'       => null,
				'requires_label' => '',
			)
		);
	}

	/**
	 * Register an action.
	 *
	 * @param string $id  Unique id, e.g. "core/email".
	 * @param array  $def Definition.
	 */
	public static function action( $id, array $def ) {
		self::$actions[ $id ] = wp_parse_args(
			$def,
			array(
				'label'          => $id,
				'group'          => __( 'Other', 'perforks-workflow-automations' ),
				'fields'         => array(),
				'run'            => null,
				'requires'       => null,
				'requires_label' => '',
				'dangerous'      => false,
			)
		);
	}

	/**
	 * All triggers.
	 *
	 * @return array
	 */
	public static function triggers() {
		return self::$triggers;
	}

	/**
	 * All actions.
	 *
	 * @return array
	 */
	public static function actions() {
		return self::$actions;
	}

	/**
	 * One trigger.
	 *
	 * @param string $id Id.
	 * @return array|null
	 */
	public static function get_trigger( $id ) {
		return isset( self::$triggers[ $id ] ) ? self::$triggers[ $id ] : null;
	}

	/**
	 * One action.
	 *
	 * @param string $id Id.
	 * @return array|null
	 */
	public static function get_action( $id ) {
		return isset( self::$actions[ $id ] ) ? self::$actions[ $id ] : null;
	}

	/**
	 * Whether the plugin a definition depends on is active.
	 *
	 * @param array $def Definition.
	 * @return bool
	 */
	public static function available( array $def ) {
		if ( empty( $def['requires'] ) || ! is_callable( $def['requires'] ) ) {
			return true;
		}
		return (bool) call_user_func( $def['requires'] );
	}

	/**
	 * Sanitize the arguments of a trigger or action against its field definitions.
	 * Unknown keys are dropped.
	 *
	 * @param array $fields Field definitions.
	 * @param array $raw    Raw values.
	 * @return array
	 */
	public static function sanitize_args( array $fields, $raw ) {
		$raw   = is_array( $raw ) ? $raw : array();
		$clean = array();
		foreach ( $fields as $key => $field ) {
			$value = array_key_exists( $key, $raw ) ? $raw[ $key ] : ( isset( $field['default'] ) ? $field['default'] : '' );
			$type  = isset( $field['type'] ) ? $field['type'] : 'text';
			switch ( $type ) {
				case 'int':
					$clean[ $key ] = is_numeric( $value ) ? (int) $value : ( is_string( $value ) && false !== strpos( $value, '{{' ) ? sanitize_text_field( $value ) : 0 );
					break;
				case 'bool':
					$clean[ $key ] = (bool) $value;
					break;
				case 'select':
					$value         = sanitize_text_field( (string) $value );
					$options       = isset( $field['options'] ) && is_array( $field['options'] ) ? $field['options'] : array();
					$clean[ $key ] = ( empty( $options ) || isset( $options[ $value ] ) ) ? $value : ( isset( $field['default'] ) ? $field['default'] : '' );
					break;
				case 'list':
					if ( is_string( $value ) ) {
						$value = preg_split( '/[\s,]+/', $value );
					}
					$clean[ $key ] = array_values( array_filter( array_map( 'sanitize_text_field', (array) $value ), 'strlen' ) );
					break;
				case 'textarea':
					$clean[ $key ] = sanitize_textarea_field( (string) $value );
					break;
				case 'html':
					$clean[ $key ] = wp_kses_post( (string) $value );
					break;
				case 'url':
					$value         = trim( (string) $value );
					$clean[ $key ] = ( false !== strpos( $value, '{{' ) ) ? sanitize_text_field( $value ) : esc_url_raw( $value );
					break;
				case 'json':
					if ( is_string( $value ) && '' !== trim( $value ) ) {
						// Only an object or array is decoded. Any other text stays as typed, so "123" or "true" stays a string
						// (the builder already sends decoded JSON, and decoding again would change the value's type).
						$decoded = json_decode( trim( $value ), true );
						if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
							$value = $decoded;
						}
					}
					$clean[ $key ] = self::sanitize_deep( $value );
					break;
				case 'path':
					// A REST route with an optional query string: keep %-encoding (sanitize_text_field would strip it).
					$clean[ $key ] = preg_replace( '/[\s"\'<>\\\\`]/', '', wp_strip_all_tags( is_scalar( $value ) ? (string) $value : '' ) );
					break;
				case 'email':
				case 'text':
				case 'datetime':
				case 'time':
				default:
					$clean[ $key ] = sanitize_text_field( is_scalar( $value ) ? (string) $value : '' );
					break;
			}
		}
		return $clean;
	}

	/**
	 * Recursively sanitize scalar values in an array.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function sanitize_deep( $value ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$out[ is_int( $k ) ? $k : sanitize_text_field( $k ) ] = self::sanitize_deep( $v );
			}
			return $out;
		}
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
			return $value;
		}
		return sanitize_textarea_field( (string) $value );
	}
}
