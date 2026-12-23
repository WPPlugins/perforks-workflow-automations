<?php
/**
 * {{token}} replacement.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Replaces {{path.to.value}} with values from the run context.
 */
final class AutoAny_Tokens {

	/**
	 * Token roots whose values come from the site itself. Everything else ({{trigger.…}}, {{steps.…}}) may carry
	 * text typed by a visitor or returned by another service, and is treated as untrusted.
	 */
	const TRUSTED = array( 'site', 'date', 'recipe' );

	/**
	 * Read a dot path from the context.
	 *
	 * @param array  $context Context.
	 * @param string $path    Dot path.
	 * @return mixed|null
	 */
	public static function get( array $context, $path ) {
		$value = $context;
		foreach ( explode( '.', $path ) as $part ) {
			if ( is_array( $value ) && array_key_exists( $part, $value ) ) {
				$value = $value[ $part ];
			} else {
				return null;
			}
		}
		return $value;
	}

	/**
	 * Replace tokens in a string.
	 *
	 * @param string        $text    Text.
	 * @param array         $context Context.
	 * @param callable|null $escape    Escaping applied to each inserted value.
	 * @param callable|null $untrusted Extra escaping applied only to untrusted values (trigger and step data).
	 * @return string
	 */
	public static function replace( $text, array $context, $escape = null, $untrusted = null ) {
		if ( ! is_string( $text ) || false === strpos( $text, '{{' ) ) {
			return $text;
		}
		return preg_replace_callback(
			'/\{\{\s*([A-Za-z0-9_.\-]+)\s*\}\}/',
			function ( $m ) use ( $context, $escape, $untrusted ) {
				$value = self::get( $context, $m[1] );
				if ( is_array( $value ) || is_object( $value ) ) {
					$value = wp_json_encode( $value );
				} elseif ( is_bool( $value ) ) {
					$value = $value ? 'yes' : 'no';
				}
				$value = (string) $value;
				if ( $untrusted && ! in_array( strtok( $m[1], '.' ), self::TRUSTED, true ) ) {
					$value = call_user_func( $untrusted, $value );
				}
				return $escape ? call_user_func( $escape, $value ) : $value;
			},
			$text
		);
	}

	/**
	 * Replace tokens in every string of an argument array, using field types for escaping.
	 *
	 * @param array $args    Arguments.
	 * @param array $fields  Field definitions.
	 * @param array $context Context.
	 * @return array
	 */
	public static function apply( array $args, array $fields, array $context ) {
		foreach ( $args as $key => $value ) {
			$type = isset( $fields[ $key ]['type'] ) ? $fields[ $key ]['type'] : 'text';
			// Fields that name WHAT a step acts on (an option, a hook, a plugin, a role, a meta key…) never take
			// data from the trigger: that data may come from a visitor (a form, a comment, an order).
			if ( isset( $fields[ $key ]['tokens'] ) && false === $fields[ $key ]['tokens'] ) {
				continue;
			}
			$escape    = 'html' === $type ? 'esc_html' : null;
			$untrusted = null;
			if ( ! empty( $fields[ $key ]['recipients'] ) ) {
				$untrusted = array( __CLASS__, 'one_email' );
			} elseif ( 'path' === $type || 'url' === $type ) {
				$untrusted = 'rawurlencode'; // Trigger data can fill one part of a route or URL, never add "/", "?" or "&".
			} elseif ( 'text' === $type ) {
				$untrusted = array( __CLASS__, 'one_line' );
			} elseif ( 'textarea' === $type ) {
				$untrusted = 'wp_strip_all_tags'; // Keeps line breaks and %-encoding, unlike sanitize_textarea_field().
			} elseif ( 'json' === $type && empty( $fields[ $key ]['raw'] ) ) {
				// Static text in these fields is stripped of markup when the recipe is saved; visitor text gets the same.
				$untrusted = array( __CLASS__, 'no_markup' );
			}
			if ( isset( $fields[ $key ]['untrusted'] ) && is_callable( $fields[ $key ]['untrusted'] ) ) {
				// A field's own extra cleaning of trigger data (e.g. SEO variables such as %%cf_key%%), before the type's own.
				$extra     = $fields[ $key ]['untrusted'];
				$base      = $untrusted;
				$untrusted = function ( $v ) use ( $extra, $base ) {
					$v = (string) call_user_func( $extra, (string) $v );
					return $base ? call_user_func( $base, $v ) : $v;
				};
			}
			if ( is_string( $value ) ) {
				$args[ $key ] = self::replace( $value, $context, $escape, $untrusted );
				if ( 'html' === $type && false !== strpos( $value, '{{' ) ) {
					// A value inside an attribute (href="{{…}}") can still carry a javascript: link; kses removes it.
					$args[ $key ] = wp_kses_post( $args[ $key ] );
				}
				if ( 'int' === $type && false !== strpos( $value, '{{' ) ) {
					// An id from trigger data must be a plain number ("7?x=1" is not 7).
					$args[ $key ] = preg_match( '/^\s*-?\d+\s*$/', $args[ $key ] ) ? (int) $args[ $key ] : 0;
				} elseif ( 'int' === $type && is_numeric( $args[ $key ] ) ) {
					$args[ $key ] = (int) $args[ $key ];
				}
			} elseif ( is_array( $value ) ) {
				array_walk_recursive(
					$value,
					function ( &$v ) use ( $context, $untrusted ) {
						if ( ! is_string( $v ) ) {
							return;
						}
						// A value that is exactly one token keeps the token's own type (number, true/false, list),
						// so plugins that expect an integer id or a boolean receive one.
						if ( preg_match( '/^\{\{\s*([A-Za-z0-9_.\-]+)\s*\}\}$/', $v, $m ) ) {
							$raw = self::get( $context, $m[1] );
							if ( null !== $raw && ! is_string( $raw ) ) {
								if ( $untrusted && ! in_array( strtok( $m[1], '.' ), self::TRUSTED, true ) ) {
									$raw = map_deep( $raw, array( __CLASS__, 'no_markup_keep_type' ) );
								}
								$v = $raw;
								return;
							}
						}
						$v = self::replace( $v, $context, null, $untrusted );
					}
				);
				$args[ $key ] = $value;
			}
		}
		return $args;
	}

	/**
	 * Untrusted text for a single-line field: no line breaks or control characters (they could add e-mail headers
	 * or split a value), and a sane length.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function one_line( $value ) {
		// Tags are removed too: one-line values become titles, names and subjects, which themes print as they are.
		$value = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', wp_strip_all_tags( (string) $value ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 1000 ) : substr( $value, 0, 1000 );
	}

	/**
	 * Untrusted value in a recipient field: it may hold exactly one e-mail address, so a visitor cannot turn one
	 * message into many. Anything else becomes empty.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function one_email( $value ) {
		$value = trim( self::one_line( $value ) );
		return is_email( $value ) ? $value : '';
	}

	/**
	 * Untrusted text for a JSON field: markup removed (tags, script and style bodies), while line breaks,
	 * %-encoding and "&" are kept.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function no_markup( $value ) {
		return wp_strip_all_tags( (string) $value );
	}

	/**
	 * Like no_markup() for one value of a list or object, keeping numbers, true/false and null as they are.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function no_markup_keep_type( $value ) {
		return is_string( $value ) ? self::no_markup( $value ) : $value;
	}
}
