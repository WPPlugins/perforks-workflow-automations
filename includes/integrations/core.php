<?php
/**
 * Core triggers and actions, including the generic ones that work with any plugin.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plain data about a post for the context.
 *
 * @param WP_Post|int $post Post.
 * @return array
 */
function autoany_post_context( $post ) {
	$post = ( $post instanceof WP_Post || (int) $post > 0 ) ? get_post( $post ) : null; // Never get_post( 0 ): that is the "current" post.
	if ( ! $post ) {
		return array();
	}
	$author = get_userdata( $post->post_author );
	// A cheap excerpt: get_the_excerpt() would run every content filter (shortcodes, blocks, other plugins) inside
	// the request that fired the trigger. A password-protected post gives none.
	$excerpt = '';
	if ( '' === (string) $post->post_password ) {
		$excerpt = '' !== trim( (string) $post->post_excerpt ) ? wp_strip_all_tags( $post->post_excerpt ) : wp_trim_words( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ), 55 );
	}
	return array(
		'id'          => (int) $post->ID,
		'title'       => get_the_title( $post ),
		'url'         => get_permalink( $post ),
		'type'        => $post->post_type,
		'status'      => $post->post_status,
		'excerpt'     => $excerpt,
		'author'      => $author ? $author->display_name : '',
		'edit_url'    => admin_url( 'post.php?post=' . (int) $post->ID . '&action=edit' ),
		'thumbnail'   => (string) get_the_post_thumbnail_url( $post, 'large' ),
		'date'        => get_the_date( '', $post ),
		'categories'  => implode( ', ', wp_list_pluck( (array) get_the_category( $post->ID ), 'name' ) ),
	);
}

/**
 * Hydrate callback for post triggers: read the post again when the recipe runs. The block editor saves the
 * featured image, terms and meta only after the status hooks fired, so the data taken at hook time is incomplete.
 *
 * @param array $context Stored trigger data.
 * @return array
 */
function autoany_post_hydrate( $context ) {
	$id    = isset( $context['post']['id'] ) ? (int) $context['post']['id'] : 0;
	$fresh = $id ? autoany_post_context( $id ) : array();
	if ( $fresh ) {
		$context['post'] = $fresh; // A post deleted in the meantime keeps the stored data.
	}
	return $context;
}

/**
 * Plain data about a user for the context.
 *
 * @param WP_User|int $user User.
 * @return array
 */
function autoany_user_context( $user ) {
	$user = $user instanceof WP_User ? $user : get_userdata( (int) $user );
	if ( ! $user ) {
		return array();
	}
	return array(
		'id'           => (int) $user->ID,
		'login'        => $user->user_login,
		'email'        => $user->user_email,
		'display_name' => $user->display_name,
		'first_name'   => $user->first_name,
		'last_name'    => $user->last_name,
		'roles'        => implode( ', ', (array) $user->roles ),
	);
}

/**
 * Make hook arguments safe to store: scalars stay, arrays are trimmed, objects become their public data.
 *
 * @param mixed $value Value.
 * @param int   $depth Depth.
 * @return mixed
 */
function autoany_plain( $value, $depth = 0 ) {
	if ( $depth > 3 ) {
		return null;
	}
	if ( $value instanceof WP_Post ) {
		return autoany_post_context( $value );
	}
	if ( $value instanceof WP_User ) {
		return autoany_user_context( $value );
	}
	if ( is_object( $value ) ) {
		if ( method_exists( $value, 'get_data' ) ) {
			$data = $value->get_data(); // WooCommerce and similar data objects keep their fields behind get_data().
			if ( method_exists( $value, 'get_id' ) ) {
				$data = array( 'id' => $value->get_id() ) + (array) $data;
			}
			$value = $data;
		} elseif ( method_exists( $value, 'to_array' ) ) {
			$value = $value->to_array();
		} else {
			$value = get_object_vars( $value );
		}
	}
	if ( $value instanceof DateTimeInterface ) {
		return $value->format( 'Y-m-d H:i:s' );
	}
	if ( is_array( $value ) ) {
		$out = array();
		$i   = 0;
		foreach ( $value as $k => $v ) {
			if ( ++$i > 50 ) {
				break;
			}
			// Passwords, keys, cookies and the like never reach the run log, a webhook or an e-mail.
			if ( is_string( $k ) && preg_match( '/pass(word|wd|phrase)?$|^pass|pwd|secret|token|nonce|cookie|auth[_-]?key|api[_-]?key|private[_-]?key|activation[_-]?key|credit|card[_-]?number|cvv|cvc|iban|session/i', $k ) ) {
				$out[ $k ] = is_scalar( $v ) && '' !== (string) $v ? '[hidden]' : null;
				continue;
			}
			$out[ $k ] = autoany_plain( $v, $depth + 1 );
		}
		return $out;
	}
	if ( is_string( $value ) ) {
		// Secrets inside a value: the key of a password-reset or confirmation link, an Authorization header.
		if ( false !== strpos( $value, '=' ) ) {
			$value = preg_replace( '/([?&;]|&amp;)((?:rp_)?key|token|access_token|id_token|refresh_token|password|pass|pwd|secret|client_secret|_?wpnonce|nonce|signature|sig|auth|code|api_?key|confirm_key|hash)=[^&#\s"\'<>]+/i', '$1$2=[hidden]', $value );
		}
		if ( false !== stripos( $value, 'bearer ' ) || false !== stripos( $value, 'basic ' ) ) {
			$value = preg_replace( '/\b(bearer|basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 [hidden]', $value );
		}
		return autoany_cut( $value, 20000 ); // Room for a long message in any alphabet (trigger data is stored in the run log, not in the job).
	}
	return is_scalar( $value ) || null === $value ? $value : null;
}

/**
 * Cut text to a number of bytes on a character boundary: half a multibyte character is invalid UTF-8 and would
 * break the JSON of everything stored with it.
 *
 * @param string $value Text.
 * @param int    $bytes Maximum length in bytes.
 * @return string
 */
function autoany_cut( $value, $bytes ) {
	$value = (string) $value;
	if ( strlen( $value ) <= $bytes ) {
		return $value;
	}
	return function_exists( 'mb_strcut' ) ? mb_strcut( $value, 0, $bytes, 'UTF-8' ) : wp_check_invalid_utf8( substr( $value, 0, $bytes ), true );
}

/**
 * List of post types for "post_types" fields: empty means post + page.
 *
 * @param array $args Trigger args.
 * @return string[]
 */
function autoany_post_types_arg( array $args ) {
	$types = isset( $args['post_types'] ) ? (array) $args['post_types'] : array();
	return $types ? $types : array( 'post', 'page' );
}

add_action(
	'autoany_register',
	function () {
		$g_time    = __( 'Time', 'perforks-workflow-automations' );
		$g_content = __( 'Content', 'perforks-workflow-automations' );
		$g_users   = __( 'Users', 'perforks-workflow-automations' );
		$g_any     = __( 'Any plugin', 'perforks-workflow-automations' );
		$g_send    = __( 'Send', 'perforks-workflow-automations' );
		$g_flow    = __( 'Flow', 'perforks-workflow-automations' );
		$g_site    = __( 'Site', 'perforks-workflow-automations' );

		$post_types_field = array(
			'type'    => 'list',
			'label'   => __( 'Post types (empty = posts and pages)', 'perforks-workflow-automations' ),
			'suggest' => 'post_types',
		);

		/* ---------- Triggers ---------- */

		AutoAny_Registry::trigger(
			'core/schedule',
			array(
				'label'  => __( 'On a schedule', 'perforks-workflow-automations' ),
				'group'  => $g_time,
				'kind'   => 'schedule',
				'fields' => array(
					'mode'         => array(
						'type'    => 'select',
						'label'   => __( 'Repeat', 'perforks-workflow-automations' ),
						'default' => 'interval',
						'options' => array(
							'once'     => __( 'Once', 'perforks-workflow-automations' ),
							'interval' => __( 'Every N minutes/hours/days/weeks', 'perforks-workflow-automations' ),
							'weekly'   => __( 'On weekdays at a time', 'perforks-workflow-automations' ),
							'monthly'  => __( 'Monthly on a day', 'perforks-workflow-automations' ),
						),
					),
					'start'        => array(
						'type'  => 'datetime',
						'label' => __( 'Start / first run (site time zone)', 'perforks-workflow-automations' ),
						'help'  => __( 'For "Every N", the first run; later runs keep this time of day.', 'perforks-workflow-automations' ),
					),
					'every'        => array(
						'type'    => 'int',
						'label'   => __( 'Every', 'perforks-workflow-automations' ),
						'help'    => __( 'The shortest interval is 5 minutes.', 'perforks-workflow-automations' ),
						'default' => 1,
						'show_if' => array( 'mode' => array( 'interval' ) ),
					),
					'unit'         => array(
						'type'    => 'select',
						'label'   => __( 'Unit', 'perforks-workflow-automations' ),
						'default' => 'days',
						'options' => array(
							'minutes' => __( 'minutes', 'perforks-workflow-automations' ),
							'hours'   => __( 'hours', 'perforks-workflow-automations' ),
							'days'    => __( 'days', 'perforks-workflow-automations' ),
							'weeks'   => __( 'weeks', 'perforks-workflow-automations' ),
						),
						'show_if' => array( 'mode' => array( 'interval' ) ),
					),
					'days'         => array(
						'type'    => 'list',
						'label'   => __( 'Weekdays', 'perforks-workflow-automations' ),
						'suggest' => 'weekdays',
						'show_if' => array( 'mode' => array( 'weekly' ) ),
					),
					'time'         => array(
						'type'    => 'time',
						'label'   => __( 'Time (HH:MM)', 'perforks-workflow-automations' ),
						'default' => '03:00',
						'show_if' => array( 'mode' => array( 'weekly', 'monthly' ) ),
					),
					'day_of_month' => array(
						'type'    => 'int',
						'label'   => __( 'Day of month', 'perforks-workflow-automations' ),
						'default' => 1,
						'show_if' => array( 'mode' => array( 'monthly' ) ),
					),
					'until'        => array(
						'type'    => 'datetime',
						'label'   => __( 'Stop after (optional)', 'perforks-workflow-automations' ),
						'show_if' => array( 'mode' => array( 'interval', 'weekly', 'monthly' ) ),
					),
				),
				'tokens' => array( 'trigger.scheduled_for' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/manual',
			array(
				'label' => __( 'Only when I click "Run now"', 'perforks-workflow-automations' ),
				'group' => $g_time,
				'kind'  => 'manual',
			)
		);

		AutoAny_Registry::trigger(
			'core/post_published',
			array(
				'label'         => __( 'Post or page is published', 'perforks-workflow-automations' ),
				'group'         => $g_content,
				'hook'          => 'transition_post_status',
				'accepted_args' => 3,
				'fields'        => array( 'post_types' => $post_types_field ),
				'context'       => function ( $hook_args, $args ) {
					list( $new, $old, $post ) = $hook_args;
					if ( 'publish' !== $new || 'publish' === $old || wp_is_post_revision( $post ) || ! in_array( $post->post_type, autoany_post_types_arg( $args ), true ) ) {
						return false;
					}
					return array( 'post' => autoany_post_context( $post ) );
				},
				'hydrate'       => 'autoany_post_hydrate',
				'tokens'        => array( 'trigger.post.title', 'trigger.post.url', 'trigger.post.excerpt', 'trigger.post.author', 'trigger.post.type', 'trigger.post.thumbnail' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/post_updated',
			array(
				'label'         => __( 'Published post or page is updated', 'perforks-workflow-automations' ),
				'group'         => $g_content,
				'hook'          => 'post_updated',
				'accepted_args' => 3,
				'fields'        => array( 'post_types' => $post_types_field ),
				'context'       => function ( $hook_args, $args ) {
					list( , $after, $before ) = $hook_args;
					if ( 'publish' !== $after->post_status || 'publish' !== $before->post_status || ! in_array( $after->post_type, autoany_post_types_arg( $args ), true ) ) {
						return false;
					}
					return array( 'post' => autoany_post_context( $after ) );
				},
				'hydrate'       => 'autoany_post_hydrate',
				'tokens'        => array( 'trigger.post.title', 'trigger.post.url' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/user_registered',
			array(
				'label'   => __( 'New user registers', 'perforks-workflow-automations' ),
				'group'   => $g_users,
				'hook'    => 'user_register',
				'context' => function ( $hook_args ) {
					return array( 'user' => autoany_user_context( (int) $hook_args[0] ) );
				},
				'tokens'  => array( 'trigger.user.email', 'trigger.user.display_name', 'trigger.user.roles' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/user_login',
			array(
				'label'         => __( 'User logs in', 'perforks-workflow-automations' ),
				'group'         => $g_users,
				'hook'          => 'wp_login',
				'accepted_args' => 2,
				'context'       => function ( $hook_args ) {
					// Core passes the user object; a plugin that fires the hook with the login only still works.
					$user = isset( $hook_args[1] ) && $hook_args[1] instanceof WP_User ? $hook_args[1] : get_user_by( 'login', (string) ( isset( $hook_args[0] ) ? $hook_args[0] : '' ) );
					if ( ! $user ) {
						return false;
					}
					return array( 'user' => autoany_user_context( $user ) );
				},
				'tokens'        => array( 'trigger.user.login', 'trigger.user.roles' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/comment_posted',
			array(
				'label'         => __( 'New comment', 'perforks-workflow-automations' ),
				'group'         => $g_content,
				'hook'          => 'comment_post',
				'accepted_args' => 2,
				'context'       => function ( $hook_args ) {
					$comment = isset( $hook_args[0] ) && (int) $hook_args[0] > 0 ? get_comment( (int) $hook_args[0] ) : null;
					if ( ! $comment ) {
						return false;
					}
					$approved = isset( $hook_args[1] ) ? (string) $hook_args[1] : (string) $comment->comment_approved;
					if ( 'spam' === $approved ) {
						return false;
					}
					return array(
						'comment' => array(
							'id'       => (int) $comment->comment_ID,
							'author'   => $comment->comment_author,
							'email'    => $comment->comment_author_email,
							'content'  => $comment->comment_content,
							'approved' => $approved,
						),
						'post'    => autoany_post_context( (int) $comment->comment_post_ID ),
					);
				},
				'tokens'        => array( 'trigger.comment.author', 'trigger.comment.content', 'trigger.post.title' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/any_hook',
			array(
				'label'         => __( 'When any hook of any plugin runs', 'perforks-workflow-automations' ),
				'group'         => $g_any,
				'hook'          => function ( $args ) {
					$hook = isset( $args['hook'] ) ? (string) $args['hook'] : '';
					return AutoAny_Discovery::trigger_hook_blocked( $hook ) ? '' : $hook;
				},
				'accepted_args' => function ( $args ) {
					return max( 1, min( 10, (int) ( isset( $args['accepted_args'] ) ? $args['accepted_args'] : 3 ) ) );
				},
				'fields'        => array(
					'hook'          => array(
						'type'     => 'text',
						'label'    => __( 'Hook name (see Discover)', 'perforks-workflow-automations' ),
						'required' => true,
						'suggest'  => 'hooks',
					),
					'accepted_args' => array(
						'type'    => 'int',
						'label'   => __( 'Number of arguments to capture', 'perforks-workflow-automations' ),
						'default' => 3,
					),
				),
				'context'       => function ( $hook_args, $args ) {
					// By name, from the hook's own documentation: {{trigger.order_id}} instead of {{trigger.args.0}}. The
					// values are cleaned under those names, so an argument called "password" is hidden in args.N too.
					$hook_args = array_values( $hook_args );
					$named     = array();
					foreach ( AutoAny_Hooks::arg_names( (string) $args['hook'], count( $hook_args ) ) as $i => $name ) {
						$named[ $name ] = $hook_args[ $i ];
					}
					$named = autoany_plain( $named );
					return array( 'args' => array_values( $named ) ) + $named;
				},
				'tokens'        => array( 'trigger.args.0', 'trigger.args.1', 'trigger.<argument name>' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/plugin_activated',
			array(
				'label'   => __( 'A plugin is activated', 'perforks-workflow-automations' ),
				'group'   => $g_site,
				'hook'    => 'activated_plugin',
				'context' => function ( $hook_args ) {
					return array( 'plugin' => (string) $hook_args[0] );
				},
				'tokens'  => array( 'trigger.plugin' ),
			)
		);

		/* ---------- Actions ---------- */

		AutoAny_Registry::action(
			'core/email',
			array(
				'label'  => __( 'Send an email', 'perforks-workflow-automations' ),
				'group'  => $g_send,
				'fields' => array(
					'to'      => array(
						'type'       => 'text',
						'label'      => __( 'To (comma separated; a token from trigger data must hold exactly one address)', 'perforks-workflow-automations' ),
						'default'    => '{{site.admin_email}}',
						'required'   => true,
						'recipients' => true, // A token from visitor data may give one address, never a list.
					),
					'subject' => array(
						'type'     => 'text',
						'label'    => __( 'Subject', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'body'    => array(
						'type'  => 'html',
						'label' => __( 'Message (HTML, tokens allowed)', 'perforks-workflow-automations' ),
					),
				),
				'run'    => function ( $args ) {
					$to = AutoAny_Settings::parse_emails( $args['to'] );
					if ( ! $to ) {
						return new WP_Error( 'autoany_email_to', __( 'No valid recipient.', 'perforks-workflow-automations' ) );
					}
					if ( count( $to ) > 50 ) {
						/* translators: %d: number of recipients. */
						return new WP_Error( 'autoany_email_many', sprintf( __( 'Not sent: %d recipients is more than the limit of 50 per email.', 'perforks-workflow-automations' ), count( $to ) ) );
					}
					$sent = wp_mail( $to, wp_strip_all_tags( $args['subject'] ), wpautop( $args['body'] ), array( 'Content-Type: text/html; charset=UTF-8' ) );
					if ( ! $sent ) {
						return new WP_Error( 'autoany_email_fail', __( 'WordPress could not send the email.', 'perforks-workflow-automations' ) );
					}
					return array(
						/* translators: %s: where the message went (email addresses or a chat). */
						'message' => sprintf( __( 'Sent to %s', 'perforks-workflow-automations' ), implode( ', ', $to ) ),
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/webhook',
			array(
				'label'  => __( 'Send a webhook (HTTP request)', 'perforks-workflow-automations' ),
				'group'  => $g_send,
				'fields' => array(
					'url'    => array(
						'type'     => 'url',
						'label'    => __( 'URL', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'method' => array(
						'type'    => 'select',
						'label'   => __( 'Method', 'perforks-workflow-automations' ),
						'default' => 'POST',
						'options' => array(
							'POST' => 'POST',
							'GET'  => 'GET',
							'PUT'  => 'PUT',
						),
					),
					'body'   => array(
						'type'  => 'json',
						'raw'   => true, // Sent to another service as data, never stored or shown here: keep text exactly as given.
						'label' => __( 'JSON body (empty = the trigger data)', 'perforks-workflow-automations' ),
					),
				),
				'run'    => function ( $args, $context ) {
					$url = esc_url_raw( $args['url'] );
					if ( ! wp_http_validate_url( $url ) ) {
						return new WP_Error( 'autoany_webhook_url', __( 'Invalid or not allowed URL.', 'perforks-workflow-automations' ) );
					}
					$body     = ! empty( $args['body'] ) ? $args['body'] : array(
						'trigger' => $context['trigger'],
						'site'    => array(
							'name' => $context['site']['name'],
							'url'  => $context['site']['url'],
						),
					);
					$request  = array(
						'method'  => $args['method'],
						'timeout' => 20,
						'headers' => array( 'Content-Type' => 'application/json' ),
					);
					if ( 'GET' === $args['method'] ) {
						$url = add_query_arg( array_map( 'rawurlencode', array_filter( (array) $body, 'is_scalar' ) ), $url );
					} else {
						$request['body'] = wp_json_encode( $body );
					}
					$response = wp_safe_remote_request( $url, $request );
					if ( is_wp_error( $response ) ) {
						return $response;
					}
					$code = (int) wp_remote_retrieve_response_code( $response );
					if ( $code >= 400 ) {
						/* translators: %d: HTTP status. */
						return new WP_Error( 'autoany_webhook_http', sprintf( __( 'The server answered HTTP %d.', 'perforks-workflow-automations' ), $code ) );
					}
					return array(
						/* translators: %d: HTTP status. */
						'message' => sprintf( __( 'HTTP %d', 'perforks-workflow-automations' ), $code ),
						'status'  => $code,
						'body'    => autoany_cut( wp_check_invalid_utf8( (string) wp_remote_retrieve_body( $response ), true ), 2000 ),
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/delay',
			array(
				'label'  => __( 'Wait', 'perforks-workflow-automations' ),
				'group'  => $g_flow,
				'fields' => array(
					'mode'   => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Wait', 'perforks-workflow-automations' ),
						'default' => 'for',
						'options' => array(
							'for'   => __( 'for a while', 'perforks-workflow-automations' ),
							'until' => __( 'until a time of day', 'perforks-workflow-automations' ),
						),
					),
					'amount' => array(
						'tokens'  => false,
						'type'    => 'int',
						'label'   => __( 'Amount', 'perforks-workflow-automations' ),
						'default' => 30,
						'show_if' => array( 'mode' => array( 'for' ) ),
					),
					'unit'   => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Unit', 'perforks-workflow-automations' ),
						'default' => 'minutes',
						'options' => array(
							'minutes' => __( 'minutes', 'perforks-workflow-automations' ),
							'hours'   => __( 'hours', 'perforks-workflow-automations' ),
							'days'    => __( 'days', 'perforks-workflow-automations' ),
							'weeks'   => __( 'weeks', 'perforks-workflow-automations' ),
						),
						'show_if' => array( 'mode' => array( 'for' ) ),
					),
					'time'   => array(
						'tokens'  => false,
						'type'    => 'time',
						'label'   => __( 'Time (site time zone)', 'perforks-workflow-automations' ),
						'default' => '07:00',
						'help'    => __( 'The run continues at the next time the clock shows this time: today if it is still ahead, otherwise tomorrow.', 'perforks-workflow-automations' ),
						'show_if' => array( 'mode' => array( 'until' ) ),
					),
				),
				'run'    => '__return_empty_array', // Handled by the runner.
			)
		);

		AutoAny_Registry::action(
			'core/run_cron_event',
			array(
				'label'     => __( 'Run a scheduled task of any plugin now', 'perforks-workflow-automations' ),
				'group'     => $g_any,
				'dangerous' => true,
				'fields'    => array(
					'hook' => array(
						'tokens'   => false,
						'type'     => 'text',
						'label'    => __( 'Scheduled task', 'perforks-workflow-automations' ),
						'required' => true,
						'suggest'  => 'cron_events',
					),
				),
				'run'       => function ( $args ) {
					$events = AutoAny_Discovery::cron_events();
					if ( ! isset( $events[ $args['hook'] ] ) ) {
						/* translators: %s: hook. */
						return new WP_Error( 'autoany_cron_missing', sprintf( __( 'No scheduled task "%s" is registered on this site.', 'perforks-workflow-automations' ), $args['hook'] ) );
					}
					if ( ! has_action( $args['hook'] ) ) {
						/* translators: %s: hook. */
						return new WP_Error( 'autoany_cron_nolistener', sprintf( __( 'The plugin that owns "%s" is not active.', 'perforks-workflow-automations' ), $args['hook'] ) );
					}
					do_action_ref_array( $args['hook'], array_values( $events[ $args['hook'] ]['args'] ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Runs another plugin's own registered cron event.
					return array(
						/* translators: 1: hook, 2: plugin names. */
						'message' => sprintf( __( 'Ran %1$s (%2$s)', 'perforks-workflow-automations' ), $args['hook'], implode( ', ', $events[ $args['hook'] ]['owners'] ) ),
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/fire_hook',
			array(
				'label'     => __( 'Run an action hook of any plugin', 'perforks-workflow-automations' ),
				'group'     => $g_any,
				'dangerous' => true,
				'fields'    => array(
					'hook' => array(
						'tokens'   => false,
						'type'     => 'text',
						'label'    => __( 'Action hook', 'perforks-workflow-automations' ),
						'required' => true,
						'suggest'  => 'hooks',
					),
					'args' => array(
						'type'  => 'json',
						'label' => __( 'Arguments (JSON array)', 'perforks-workflow-automations' ),
					),
				),
				'run'       => function ( $args ) {
					$hook = (string) $args['hook'];
					if ( AutoAny_Discovery::hook_blocked( $hook ) ) {
						/* translators: %s: hook. */
						return new WP_Error( 'autoany_hook_blocked', sprintf( __( 'The hook "%s" cannot be run from a recipe.', 'perforks-workflow-automations' ), $hook ) );
					}
					$info = AutoAny_Hooks::info( $hook );
					if ( $info && 'filter' === $info['type'] ) {
						/* translators: %s: hook. */
						return new WP_Error( 'autoany_hook_filter', sprintf( __( '"%s" is a filter: it changes a value while a page loads, so there is nothing to run on its own.', 'perforks-workflow-automations' ), $hook ) );
					}
					if ( ! has_action( $hook ) ) {
						/* translators: %s: hook. */
						return new WP_Error( 'autoany_hook_nolistener', sprintf( __( 'Nothing listens to "%s" (is the plugin active?).', 'perforks-workflow-automations' ), $hook ) );
					}
					if ( AutoAny_Runner::$depth > AutoAny_Runner::MAX_DEPTH ) {
						return new WP_Error( 'autoany_depth', __( 'Recipes triggered each other too many times; stopped to avoid a loop.', 'perforks-workflow-automations' ) );
					}
					$list = is_array( $args['args'] ) ? array_values( $args['args'] ) : array();
					do_action_ref_array( $hook, $list ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook chosen by the administrator.
					return array(
						/* translators: 1: hook, 2: plugin names. */
						'message' => sprintf( __( 'Ran %1$s (%2$s)', 'perforks-workflow-automations' ), $hook, implode( ', ', AutoAny_Discovery::owners_of_hook( $hook ) ) ),
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/set_option',
			array(
				'label'     => __( 'Change a plugin setting', 'perforks-workflow-automations' ),
				'group'     => $g_any,
				'dangerous' => true,
				'fields'    => array(
					'option' => array(
						'tokens'   => false,
						'type'     => 'text',
						'label'    => __( 'Option name', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'key'    => array(
						'tokens'   => false,
						'type'  => 'text',
						'label' => __( 'Key inside the option (optional, for array options; dots for nesting)', 'perforks-workflow-automations' ),
					),
					'value'  => array(
						'type'  => 'json',
						'label' => __( 'New value (JSON: "text", 1, true, {...})', 'perforks-workflow-automations' ),
					),
				),
				'run'       => function ( $args ) {
					$option = trim( (string) $args['option'] );
					if ( AutoAny_Discovery::option_blocked( $option ) ) {
						/* translators: %s: option. */
						return new WP_Error( 'autoany_option_blocked', sprintf( __( 'The setting "%s" cannot be changed from a recipe.', 'perforks-workflow-automations' ), $option ) );
					}
					$current = get_option( $option, null );
					if ( null === $current ) {
						/* translators: %s: option. */
						return new WP_Error( 'autoany_option_missing', sprintf( __( 'The setting "%s" does not exist.', 'perforks-workflow-automations' ), $option ) );
					}
					$value = $args['value'];
					if ( '' !== (string) $args['key'] ) {
						if ( ! is_array( $current ) ) {
							return new WP_Error( 'autoany_option_notarray', __( 'This setting is not a list of keys.', 'perforks-workflow-automations' ) );
						}
						$new  = $current;
						$ref  = &$new;
						$keys = explode( '.', (string) $args['key'] );
						foreach ( $keys as $k ) {
							if ( AutoAny_Discovery::secret_name( $k ) ) {
								/* translators: %s: key. */
								return new WP_Error( 'autoany_option_blocked', sprintf( __( 'The key "%s" looks like a password or API key and cannot be changed from a recipe.', 'perforks-workflow-automations' ), $k ) );
							}
							if ( ! is_array( $ref ) ) {
								return new WP_Error( 'autoany_option_path', __( 'The key path does not exist.', 'perforks-workflow-automations' ) );
							}
							if ( ! array_key_exists( $k, $ref ) ) {
								$ref[ $k ] = null;
							}
							$ref = &$ref[ $k ];
						}
						$ref = $value;
						unset( $ref );
						$value = $new;
					}
					update_option( $option, $value );
					return array(
						/* translators: %s: option. */
						'message'  => sprintf( __( 'Updated %s', 'perforks-workflow-automations' ), $option . ( $args['key'] ? '.' . $args['key'] : '' ) ),
						'previous' => is_scalar( $current ) ? $current : null,
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/toggle_plugin',
			array(
				'label'     => __( 'Activate or deactivate a plugin', 'perforks-workflow-automations' ),
				'group'     => $g_any,
				'dangerous' => true,
				'fields'    => array(
					'plugin' => array(
						'tokens'   => false,
						'type'     => 'text',
						'label'    => __( 'Plugin', 'perforks-workflow-automations' ),
						'required' => true,
						'suggest'  => 'plugins',
					),
					'state'  => array(
						'tokens'   => false,
						'type'    => 'select',
						'label'   => __( 'State', 'perforks-workflow-automations' ),
						'default' => 'deactivate',
						'options' => array(
							'activate'   => __( 'Activate', 'perforks-workflow-automations' ),
							'deactivate' => __( 'Deactivate', 'perforks-workflow-automations' ),
						),
					),
				),
				'run'       => function ( $args ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return new WP_Error( 'autoany_cap', __( 'The recipe owner is not allowed to switch plugins on or off on this site.', 'perforks-workflow-automations' ) );
					}
					$plugin = plugin_basename( (string) $args['plugin'] );
					if ( plugin_basename( AUTOANY_FILE ) === $plugin ) {
						return new WP_Error( 'autoany_self', __( 'Perforks Workflow Automations cannot switch itself off.', 'perforks-workflow-automations' ) );
					}
					if ( ! array_key_exists( $plugin, get_plugins() ) ) {
						/* translators: %s: plugin file. */
						return new WP_Error( 'autoany_plugin_missing', sprintf( __( 'Plugin "%s" is not installed.', 'perforks-workflow-automations' ), $plugin ) );
					}
					// Like the site Plugins screen: a site recipe never changes what is active for the whole network.
					if ( is_multisite() && ( is_plugin_active_for_network( $plugin ) || is_network_only_plugin( $plugin ) ) ) {
						return new WP_Error( 'autoany_network_plugin', __( 'This plugin is activated for the whole network and cannot be switched from a site recipe.', 'perforks-workflow-automations' ) );
					}
					if ( 'activate' === $args['state'] ) {
						$result = activate_plugin( $plugin ); // Current site only.
						if ( is_wp_error( $result ) ) {
							return $result;
						}
					} else {
						deactivate_plugins( $plugin, false, false ); // Never touches the network-wide list.
					}
					return array(
						'message' => 'activate' === $args['state']
							/* translators: %s: plugin file. */
							? sprintf( __( 'Activated %s', 'perforks-workflow-automations' ), $plugin )
							/* translators: %s: plugin file. */
							: sprintf( __( 'Deactivated %s', 'perforks-workflow-automations' ), $plugin ),
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/cleanup',
			array(
				'label'  => __( 'Clean up the database', 'perforks-workflow-automations' ),
				'group'  => $g_site,
				'fields' => array(
					'transients' => array(
						'type'    => 'bool',
						'label'   => __( 'Expired transients', 'perforks-workflow-automations' ),
						'default' => true,
					),
					'spam'       => array(
						'type'    => 'bool',
						'label'   => __( 'Spam and trashed comments', 'perforks-workflow-automations' ),
						'default' => true,
					),
					'revisions'  => array(
						'type'    => 'int',
						'label'   => __( 'Keep this many revisions per post (-1 = do not touch)', 'perforks-workflow-automations' ),
						'default' => -1,
					),
				),
				'run'    => function ( $args ) {
					global $wpdb;
					$done = array();
					if ( $args['transients'] ) {
						delete_expired_transients( true );
						$done[] = __( 'expired transients', 'perforks-workflow-automations' );
					}
					if ( $args['spam'] ) {
						$ids = $wpdb->get_col( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved IN ('spam','trash') LIMIT 2000" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						foreach ( $ids as $cid ) {
							wp_delete_comment( (int) $cid, true );
						}
						/* translators: %d: count. */
						$done[] = sprintf( __( '%d comments', 'perforks-workflow-automations' ), count( $ids ) );
					}
					if ( (int) $args['revisions'] >= 0 ) {
						$keep    = (int) $args['revisions'];
						// Only existing posts that still have more than $keep revisions, so repeated runs move on to the next
						// ones instead of re-reading posts that are already trimmed or cannot be trimmed.
						$parents = $wpdb->get_col( $wpdb->prepare( "SELECT r.post_parent FROM %i r INNER JOIN %i p ON p.ID = r.post_parent WHERE r.post_type = 'revision' AND r.post_status = 'inherit' GROUP BY r.post_parent HAVING COUNT(*) > %d ORDER BY COUNT(*) DESC LIMIT 500", $wpdb->posts, $wpdb->posts, $keep ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$removed = 0;
						foreach ( $parents as $parent ) {
							// check_enabled off: a post type whose revisions are now switched off still gets its old ones trimmed.
							$revisions = wp_get_post_revisions( (int) $parent, array( 'order' => 'DESC', 'check_enabled' => false ) );
							foreach ( array_slice( $revisions, $keep ) as $rev ) {
								wp_delete_post_revision( $rev );
								++$removed;
							}
						}
						/* translators: %d: count. */
						$done[] = sprintf( __( '%d revisions', 'perforks-workflow-automations' ), $removed );
					}
					return array(
						/* translators: %s: list. */
						'message' => sprintf( __( 'Cleaned: %s', 'perforks-workflow-automations' ), implode( ', ', $done ) ),
					);
				},
			)
		);
	}
);
