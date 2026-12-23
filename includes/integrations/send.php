<?php
/**
 * Telegram messages, and calling the REST API of WordPress or of any plugin.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * First parameter name, at any depth, that carries a role, capabilities or a password ('' when there is none).
 *
 * @param array $params Parameters.
 * @param int   $depth  Depth.
 * @return string
 */
function autoany_rest_bad_key( array $params, $depth = 0 ) {
	foreach ( $params as $key => $value ) {
		$name = strtolower( preg_replace( '/[^A-Za-z0-9]+/', '_', trim( (string) $key ) ) );
		$name = trim( $name, '_' );
		if ( ! is_int( $key ) && ( preg_match( '/^(roles?|user_roles?|capabilit(y|ies)|caps|allcaps|user_level|password|passwd|user_pass|pass|pwd|new_password|application_passwords?|session_tokens)$/', $name ) || preg_match( '/(^|_)(capabilities|user_level|session_tokens)$/', $name ) ) ) {
			return (string) $key;
		}
		if ( is_array( $value ) ) {
			if ( $depth >= 8 ) {
				return (string) $key; // Deeper than any honest request: refuse rather than stop looking.
			}
			$bad = autoany_rest_bad_key( $value, $depth + 1 );
			if ( '' !== $bad ) {
				return $bad;
			}
		}
	}
	return '';
}

/**
 * Routes a recipe may never call, so the REST step cannot do what the other steps refuse: create or change users
 * and their roles or passwords, application passwords, site settings, or install/change plugins and themes.
 * The batch route (/batch/v1) is refused as a whole.
 *
 * @param string $method HTTP method.
 * @param string $path   Route path (decoded).
 * @param string $query  Query string.
 * @param array  $params Parameters.
 * @return true|WP_Error
 */
function autoany_rest_blocked( $method, $path, $query, array $params ) {
	$path  = '/' . trim( strtolower( preg_replace( '#/+#', '/', $path ) ), '/' );
	$write = 'GET' !== strtoupper( $method );
	// The batch end point carries sub-requests whose paths would skip every rule below.
	$never = array( '/wp/v2/users/[^/]+/application-passwords', '/batch/' );
	foreach ( $never as $pattern ) {
		if ( preg_match( '#^' . $pattern . '#', $path ) ) {
			return new WP_Error( 'autoany_rest_blocked', __( 'This route cannot be called from a recipe.', 'perforks-workflow-automations' ) );
		}
	}
	$no_write = array( '/wp/v2/users', '/wp/v2/settings', '/wp/v2/plugins', '/wp/v2/themes', '/wp/v2/global-styles', '/wp/v2/sidebars', '/wp/v2/widgets' );
	foreach ( $no_write as $prefix ) {
		if ( $write && ( $path === $prefix || 0 === strpos( $path, $prefix . '/' ) ) ) {
			return new WP_Error( 'autoany_rest_blocked', __( 'Recipes cannot change users, site settings, plugins or themes through the REST API.', 'perforks-workflow-automations' ) );
		}
	}
	// No route of any plugin may receive role or password data from a recipe.
	parse_str( $query, $q );
	$bad = autoany_rest_bad_key( array_merge( (array) $q, $params ) );
	if ( '' !== $bad ) {
		/* translators: %s: parameter name. */
		return new WP_Error( 'autoany_rest_param', sprintf( __( 'The parameter "%s" cannot be sent from a recipe.', 'perforks-workflow-automations' ), $bad ) );
	}
	return true;
}

add_action(
	'autoany_register',
	function () {
		AutoAny_Registry::action(
			'core/telegram',
			array(
				'label'  => __( 'Send a Telegram message', 'perforks-workflow-automations' ),
				'group'  => __( 'Send', 'perforks-workflow-automations' ),
				'fields' => array(
					'token'   => array(
						'tokens'   => false,
						'type'     => 'text',
						'label'    => __( 'Bot token (from @BotFather)', 'perforks-workflow-automations' ),
						'required' => true,
						'help'     => __( 'Create a bot with @BotFather in Telegram and paste its token here. Messages go through the Telegram Bot API.', 'perforks-workflow-automations' ),
					),
					'chat_id' => array(
						'type'     => 'text',
						'label'    => __( 'Chat ID (a user, group or @channel)', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'message' => array(
						'type'     => 'textarea',
						'label'    => __( 'Message (tokens allowed)', 'perforks-workflow-automations' ),
						'required' => true,
					),
				),
				'run'    => function ( $args ) {
					$token = trim( (string) $args['token'] );
					if ( ! preg_match( '/^\d{5,}:[A-Za-z0-9_-]{20,}$/', $token ) ) {
						return new WP_Error( 'autoany_tg_token', __( 'The bot token does not look right (it reads like 123456:ABC…).', 'perforks-workflow-automations' ) );
					}
					$response = wp_safe_remote_post(
						'https://api.telegram.org/bot' . $token . '/sendMessage',
						array(
							'timeout' => 20,
							'body'    => array(
								'chat_id'                  => trim( (string) $args['chat_id'] ),
								'text'                     => mb_substr( wp_strip_all_tags( (string) $args['message'] ), 0, 4000 ),
								'disable_web_page_preview' => 'true',
							),
						)
					);
					if ( is_wp_error( $response ) ) {
						return new WP_Error( 'autoany_tg_http', __( 'Could not reach Telegram.', 'perforks-workflow-automations' ) ); // The error text could contain the URL, so the token.
					}
					$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
					if ( empty( $body['ok'] ) ) {
						/* translators: %s: Telegram error. */
						return new WP_Error( 'autoany_tg_api', sprintf( __( 'Telegram said: %s', 'perforks-workflow-automations' ), isset( $body['description'] ) ? sanitize_text_field( $body['description'] ) : (int) wp_remote_retrieve_response_code( $response ) ) );
					}
					return array(
						/* translators: %s: where the message went (email addresses or a chat). */
						'message' => sprintf( __( 'Sent to %s', 'perforks-workflow-automations' ), $args['chat_id'] ),
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/rest_request',
			array(
				'label'     => __( 'Call a REST API route of WordPress or any plugin', 'perforks-workflow-automations' ),
				'group'     => __( 'Any plugin', 'perforks-workflow-automations' ),
				'dangerous' => true,
				'fields'    => array(
					'method' => array(
						'tokens'   => false,
						'type'    => 'select',
						'label'   => __( 'Method', 'perforks-workflow-automations' ),
						'default' => 'GET',
						'options' => array(
							'GET'    => 'GET',
							'POST'   => 'POST',
							'PUT'    => 'PUT',
							'PATCH'  => 'PATCH',
							'DELETE' => 'DELETE',
						),
					),
					'route'  => array(
						'type'     => 'path',
						'label'    => __( 'Route (e.g. /wp/v2/posts)', 'perforks-workflow-automations' ),
						'required' => true,
						'suggest'  => 'rest_routes',
					),
					'params' => array(
						'type'  => 'json',
						'label' => __( 'Parameters (JSON object)', 'perforks-workflow-automations' ),
					),
				),
				'run'       => function ( $args ) {
					$route = '/' . ltrim( trim( (string) $args['route'] ), '/' );
					if ( '/' === $route || false !== strpos( $route, '..' ) ) {
						return new WP_Error( 'autoany_rest_route', __( 'Enter a route such as /wp/v2/posts.', 'perforks-workflow-automations' ) );
					}
					if ( preg_match( '/[(){}]/', $route ) ) {
						// A route pattern copied as is, such as /wp/v2/posts/(?P<id>[\d]+) or /wp/v2/posts/{id}.
						return new WP_Error( 'autoany_rest_route', __( 'Replace the {…} part of the route with a real value or a token.', 'perforks-workflow-automations' ) );
					}
					if ( 0 === strpos( $route, '/perforks-workflow-automations' ) ) {
						return new WP_Error( 'autoany_rest_self', __( 'Perforks Workflow Automations cannot call its own routes.', 'perforks-workflow-automations' ) );
					}
					if ( AutoAny_Runner::$depth > AutoAny_Runner::MAX_DEPTH ) {
						return new WP_Error( 'autoany_depth', __( 'Recipes triggered each other too many times; stopped to avoid a loop.', 'perforks-workflow-automations' ) );
					}
					$path    = (string) wp_parse_url( $route, PHP_URL_PATH );
					$query   = (string) wp_parse_url( $route, PHP_URL_QUERY );
					$blocked = autoany_rest_blocked( $args['method'], rawurldecode( $path ), $query, is_array( $args['params'] ) ? $args['params'] : array() );
					if ( is_wp_error( $blocked ) ) {
						return $blocked;
					}
					$request = new WP_REST_Request( $args['method'], $path );
					if ( '' !== $query ) {
						parse_str( $query, $q );
						$request->set_query_params( $q );
					}
					$params = is_array( $args['params'] ) ? $args['params'] : array();
					if ( $params ) {
						if ( 'GET' === $args['method'] ) {
							$request->set_query_params( array_merge( $request->get_query_params(), $params ) );
						} else {
							$request->set_body_params( $params );
						}
					}
					$response = rest_do_request( $request ); // Runs as the recipe owner, with that user's permissions.
					$status   = (int) $response->get_status();
					$data     = rest_get_server()->response_to_data( $response, false );
					if ( $status >= 400 ) {
						$msg = is_array( $data ) && isset( $data['message'] ) ? wp_strip_all_tags( (string) $data['message'] ) : '';
						/* translators: 1: HTTP status, 2: message. */
						return new WP_Error( 'autoany_rest_status', trim( sprintf( __( 'The route answered %1$d %2$s', 'perforks-workflow-automations' ), $status, $msg ) ) );
					}
					$out = array(
						/* translators: 1: method, 2: route, 3: status. */
						'message' => sprintf( __( '%1$s %2$s → %3$d', 'perforks-workflow-automations' ), $args['method'], $path, $status ),
						'status'  => $status,
						'data'    => autoany_plain( $data ),
					);
					if ( is_array( $data ) && isset( $data['id'] ) && is_scalar( $data['id'] ) ) {
						$out['id'] = $data['id'];
					}
					return $out;
				},
			)
		);
	}
);
