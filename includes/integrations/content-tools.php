<?php
/**
 * Content tools: Advanced Custom Fields (set a field), Polylang (post language and translations) and Redirection
 * (add a redirect, and a trigger for logged 404 errors).
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Redirection: whether a source path must never be redirected by a recipe (the home page and WordPress' own
 * admin, login, REST and XML-RPC addresses).
 *
 * @param string $path Source path, starting with "/".
 * @return bool
 */
function autoany_redirect_blocked_source( $path ) {
	$path = strtolower( '/' . ltrim( (string) wp_parse_url( $path, PHP_URL_PATH ), '/' ) );
	$home = strtolower( '/' . trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' ) );
	if ( untrailingslashit( $path ) === untrailingslashit( $home ) || '/' === $path ) {
		return true;
	}
	foreach ( array( 'wp-admin', 'wp-login.php', 'wp-json', 'xmlrpc.php', 'wp-cron.php', 'wp-content', 'wp-includes' ) as $part ) {
		if ( false !== strpos( $path, '/' . $part ) ) {
			return true;
		}
	}
	return false;
}

/**
 * ACF: whether a field belongs to a field group that ACF shows on a screen (a post or a user form). Sub fields
 * (of a repeater or group) are not set directly.
 *
 * @param array $field  ACF field.
 * @param array $screen acf_get_field_groups() screen, e.g. array( 'post_id' => 5, 'post_type' => 'post' ).
 * @return bool
 */
function autoany_acf_field_shown( array $field, array $screen ) {
	if ( empty( $field['parent'] ) || ! function_exists( 'acf_get_field_group' ) || ! function_exists( 'acf_get_field_groups' ) ) {
		return false;
	}
	$group = acf_get_field_group( $field['parent'] );
	if ( ! is_array( $group ) || empty( $group['key'] ) ) {
		return false;
	}
	foreach ( (array) acf_get_field_groups( $screen ) as $shown ) {
		if ( isset( $shown['key'] ) && $shown['key'] === $group['key'] ) {
			return true;
		}
	}
	return false;
}

add_action(
	'autoany_register',
	function () {
		/* ---------- Advanced Custom Fields ---------- */

		AutoAny_Registry::action(
			'acf/set_field',
			array(
				'label'          => __( 'Set an ACF field', 'perforks-workflow-automations' ),
				'group'          => 'Advanced Custom Fields',
				'requires'       => function () {
					return function_exists( 'update_field' ) && function_exists( 'acf_maybe_get_field' );
				},
				'requires_label' => 'Advanced Custom Fields',
				'fields'         => array(
					'object'  => array(
						'type'    => 'select',
						'label'   => __( 'Field of', 'perforks-workflow-automations' ),
						'default' => 'post',
						'options' => array(
							'post' => __( 'A post or page', 'perforks-workflow-automations' ),
							'user' => __( 'A user', 'perforks-workflow-automations' ),
						),
					),
					'id'      => array(
						'type'     => 'int',
						'label'    => __( 'Post or user ID (e.g. {{trigger.post.id}})', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'field'   => array(
						'tokens'   => false,
						'type'     => 'text',
						'label'    => __( 'Field name (or field key, field_…)', 'perforks-workflow-automations' ),
						'help'     => __( 'The field must belong to a field group shown on that post or user.', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'value'   => array(
						'type'  => 'json',
						'label' => __( 'Value (text, number, or a JSON list for fields with several choices)', 'perforks-workflow-automations' ),
					),
				),
				'run'            => function ( $args ) {
					$name = trim( (string) $args['field'] );
					if ( 'user' === $args['object'] ) {
						$user = autoany_editable_user( $args['id'] );
						if ( is_wp_error( $user ) ) {
							return $user;
						}
						$target  = 'user_' . $user->ID;
						$blocked = autoany_is_blocked_user_meta( $name );
						$label   = '#' . $user->ID;
						$screen  = array(
							'user_id'   => $user->ID,
							'user_form' => 'edit',
						);
					} else {
						$post = autoany_editable_post( $args['id'] );
						if ( is_wp_error( $post ) ) {
							return $post;
						}
						$target  = $post->ID;
						$blocked = autoany_is_blocked_post_meta( $name );
						$label   = '#' . $post->ID;
						$screen  = array(
							'post_id'   => $post->ID,
							'post_type' => $post->post_type,
						);
					}
					$field = '' !== $name && ! $blocked ? acf_maybe_get_field( $name, $target, false ) : false;
					if ( is_array( $field ) && ! autoany_acf_field_shown( $field, $screen ) ) {
						$field = false; // ACF finds a field by name anywhere; only a field of a group shown here is set.
					}
					if ( ! is_array( $field ) || empty( $field['name'] ) || autoany_is_blocked_post_meta( $field['name'] ) || autoany_is_blocked_user_meta( $field['name'] ) ) {
						/* translators: %s: field name. */
						return new WP_Error( 'autoany_acf_field', sprintf( __( 'There is no ACF field "%s" for this post or user.', 'perforks-workflow-automations' ), $name ) );
					}
					$value = $args['value'];
					if ( is_string( $value ) && in_array( $field['type'], array( 'checkbox', 'select', 'relationship', 'post_object', 'page_link', 'user', 'taxonomy', 'gallery' ), true ) && ( ! empty( $field['multiple'] ) || in_array( $field['type'], array( 'checkbox', 'relationship', 'gallery' ), true ) ) ) {
						$value = autoany_csv( $value ); // "a, b" for a field with several values.
					}
					update_field( $field['key'], $value, $target );
					$saved = get_field( $field['key'], $target, false );
					return array(
						/* translators: 1: field label or name, 2: post or user id. */
						'message' => sprintf( __( 'Set the ACF field "%1$s" on %2$s', 'perforks-workflow-automations' ), '' !== (string) $field['label'] ? $field['label'] : $field['name'], $label ),
						'value'   => is_scalar( $saved ) ? (string) $saved : wp_json_encode( $saved ),
					);
				},
			)
		);

		/* ---------- Polylang ---------- */

		$pll_requires = function () {
			return defined( 'POLYLANG_VERSION' ) && function_exists( 'pll_set_post_language' );
		};
		$pll_language = function ( $post ) {
			if ( ! pll_is_translated_post_type( $post->post_type ) ) {
				/* translators: %s: post type. */
				return new WP_Error( 'autoany_pll_type', sprintf( __( 'Polylang does not translate the post type "%s".', 'perforks-workflow-automations' ), $post->post_type ) );
			}
			return (string) pll_get_post_language( $post->ID, 'slug' );
		};

		AutoAny_Registry::action(
			'polylang/set_language',
			array(
				'label'          => __( 'Set the language of a post', 'perforks-workflow-automations' ),
				'group'          => 'Polylang',
				'requires'       => $pll_requires,
				'requires_label' => 'Polylang',
				'fields'         => array(
					'post_id'  => array(
						'type'     => 'int',
						'label'    => __( 'Post ID', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'language' => array(
						'tokens'   => false,
						'type'     => 'text',
						'label'    => __( 'Language code (e.g. en, de; Languages → Languages)', 'perforks-workflow-automations' ),
						'required' => true,
					),
				),
				'run'            => function ( $args ) use ( $pll_language ) {
					$post = autoany_editable_post( $args['post_id'] );
					if ( is_wp_error( $post ) ) {
						return $post;
					}
					$current = $pll_language( $post );
					if ( is_wp_error( $current ) ) {
						return $current;
					}
					$lang = sanitize_key( $args['language'] );
					if ( ! in_array( $lang, (array) pll_languages_list( array( 'fields' => 'slug' ) ), true ) ) {
						/* translators: %s: language code. */
						return new WP_Error( 'autoany_pll_lang', sprintf( __( 'Polylang has no language "%s".', 'perforks-workflow-automations' ), $lang ) );
					}
					if ( '' !== $current && $current !== $lang ) {
						$translations = pll_get_post_translations( $post->ID );
						if ( isset( $translations[ $lang ] ) && (int) $translations[ $lang ] !== $post->ID ) {
							/* translators: 1: post id, 2: language code, 3: post id. */
							return new WP_Error( 'autoany_pll_taken', sprintf( __( 'Post #%1$d already has a translation in "%2$s" (#%3$d).', 'perforks-workflow-automations' ), $post->ID, $lang, (int) $translations[ $lang ] ) );
						}
					}
					pll_set_post_language( $post->ID, $lang );
					clean_post_cache( $post->ID );
					return array(
						/* translators: 1: post id, 2: language code. */
						'message'  => sprintf( __( 'Set the language of #%1$d to %2$s', 'perforks-workflow-automations' ), $post->ID, $lang ),
						'language' => (string) pll_get_post_language( $post->ID, 'slug' ),
					);
				},
			)
		);

		AutoAny_Registry::action(
			'polylang/link_translations',
			array(
				'label'          => __( 'Link two posts as translations of each other', 'perforks-workflow-automations' ),
				'group'          => 'Polylang',
				'requires'       => $pll_requires,
				'requires_label' => 'Polylang',
				'fields'         => array(
					'post_id'        => array(
						'type'     => 'int',
						'label'    => __( 'Post ID', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'translation_id' => array(
						'type'     => 'int',
						'label'    => __( 'ID of its translation (e.g. {{steps.1.id}})', 'perforks-workflow-automations' ),
						'required' => true,
						'help'     => __( 'Both posts need a language first, and the languages must differ. Other translations of the first post stay linked.', 'perforks-workflow-automations' ),
					),
				),
				'run'            => function ( $args ) use ( $pll_language ) {
					$post = autoany_editable_post( $args['post_id'] );
					if ( is_wp_error( $post ) ) {
						return $post;
					}
					$other = autoany_editable_post( $args['translation_id'] );
					if ( is_wp_error( $other ) ) {
						return $other;
					}
					if ( $post->ID === $other->ID || $post->post_type !== $other->post_type ) {
						return new WP_Error( 'autoany_pll_pair', __( 'Translations must be two different posts of the same type.', 'perforks-workflow-automations' ) );
					}
					$la = $pll_language( $post );
					$lb = $pll_language( $other );
					if ( is_wp_error( $la ) ) {
						return $la;
					}
					if ( is_wp_error( $lb ) ) {
						return $lb;
					}
					if ( '' === $la || '' === $lb || $la === $lb ) {
						return new WP_Error( 'autoany_pll_langs', __( 'Both posts need a language, and the two languages must differ.', 'perforks-workflow-automations' ) );
					}
					$translations = pll_get_post_translations( $post->ID );
					if ( isset( $translations[ $lb ] ) && (int) $translations[ $lb ] !== $other->ID && ! current_user_can( 'edit_post', (int) $translations[ $lb ] ) ) {
						/* translators: %d: post id. */
						return new WP_Error( 'autoany_post_cap', sprintf( __( 'The recipe owner may not edit post %d.', 'perforks-workflow-automations' ), (int) $translations[ $lb ] ) );
					}
					$translations[ $la ] = $post->ID;
					$translations[ $lb ] = $other->ID;
					pll_save_post_translations( array_map( 'intval', $translations ) );
					clean_post_cache( $post->ID );
					clean_post_cache( $other->ID );
					return array(
						/* translators: 1: post id, 2: language code, 3: post id, 4: language code. */
						'message' => sprintf( __( 'Linked #%1$d (%2$s) and #%3$d (%4$s) as translations', 'perforks-workflow-automations' ), $post->ID, $la, $other->ID, $lb ),
						'count'   => count( pll_get_post_translations( $post->ID ) ),
					);
				},
			)
		);

		/* ---------- Redirection ---------- */

		$red_requires = function () {
			return defined( 'REDIRECTION_VERSION' );
		};

		AutoAny_Registry::action(
			'redirection/add_redirect',
			array(
				'label'          => __( 'Add a redirect', 'perforks-workflow-automations' ),
				'group'          => 'Redirection',
				'requires'       => $red_requires,
				'requires_label' => 'Redirection',
				'dangerous'      => true,
				'fields'         => array(
					'source'         => array(
						'type'     => 'text',
						'label'    => __( 'Source URL path (e.g. /old-page/)', 'perforks-workflow-automations' ),
						'help'     => __( 'As in Redirection, paths start at the domain root: on a site in a subfolder, include the folder. A full address of this site also works. A source that already has a redirect is refused, and one recipe adds at most 50 redirects a day.', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'target'         => array(
						'type'     => 'url',
						'label'    => __( 'Target URL (a full address, or a path from the domain root such as /new-page/)', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'code'           => array(
						'type'    => 'select',
						'label'   => __( 'Type', 'perforks-workflow-automations' ),
						'default' => '301',
						'options' => array(
							'301' => __( '301 Moved permanently', 'perforks-workflow-automations' ),
							'302' => __( '302 Found (temporary)', 'perforks-workflow-automations' ),
							'307' => __( '307 Temporary redirect', 'perforks-workflow-automations' ),
							'308' => __( '308 Permanent redirect', 'perforks-workflow-automations' ),
						),
					),
					'group_id'       => array(
						'tokens' => false,
						'type'   => 'int',
						'label'  => __( 'Group ID (Tools → Redirection → Groups; 0 = the first group)', 'perforks-workflow-automations' ),
					),
					'title'          => array(
						'type'  => 'text',
						'label' => __( 'Title (optional)', 'perforks-workflow-automations' ),
					),
					'allow_existing' => array(
						'type'  => 'bool',
						'label' => __( 'Also when the source is an existing page or post', 'perforks-workflow-automations' ),
						'help'  => __( 'Off: a source that is still a live page is refused, so a recipe cannot hide your content.', 'perforks-workflow-automations' ),
					),
				),
				'run'            => function ( $args, $context = array() ) {
					if ( ! class_exists( 'Red_Item' ) || ! class_exists( 'Red_Group' ) || ! class_exists( 'Redirection_Capabilities' ) || ! method_exists( 'Red_Item', 'create' ) ) {
						return new WP_Error( 'autoany_red_version', __( 'This version of Redirection cannot be changed from a recipe.', 'perforks-workflow-automations' ) );
					}
					if ( ! Redirection_Capabilities::has_access( Redirection_Capabilities::CAP_REDIRECT_ADD ) ) {
						return new WP_Error( 'autoany_red_cap', __( 'The recipe owner may not add redirects in Redirection.', 'perforks-workflow-automations' ) );
					}
					$source = trim( wp_strip_all_tags( (string) $args['source'] ) );
					$parts  = wp_parse_url( $source );
					if ( '' === $source || false === $parts ) {
						return new WP_Error( 'autoany_red_source', __( 'The source URL is not valid.', 'perforks-workflow-automations' ) );
					}
					$home = wp_parse_url( home_url( '/' ) );
					if ( isset( $parts['host'] ) ) {
						// A full address of this site becomes its path; another site's address cannot be a source.
						if ( ! isset( $home['host'] ) || strtolower( $parts['host'] ) !== strtolower( $home['host'] ) ) {
							return new WP_Error( 'autoany_red_source', __( 'The source must be an address on this site.', 'perforks-workflow-automations' ) );
						}
						$source = ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
					}
					$source = '/' . ltrim( $source, '/' );
					if ( autoany_redirect_blocked_source( $source ) ) {
						return new WP_Error( 'autoany_red_source', __( 'The home page and WordPress\' own addresses cannot be redirected from a recipe.', 'perforks-workflow-automations' ) );
					}
					$origin = ( isset( $home['scheme'] ) ? $home['scheme'] : 'http' ) . '://' . ( isset( $home['host'] ) ? $home['host'] : '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
					if ( empty( $args['allow_existing'] ) && url_to_postid( $origin . $source ) > 0 ) {
						return new WP_Error( 'autoany_red_live', __( 'The source is an existing page or post. Tick "Also when the source is an existing page or post" to redirect it anyway.', 'perforks-workflow-automations' ) );
					}
					$target  = trim( (string) $args['target'] );
					$is_path = 0 === strpos( $target, '/' ) && 0 !== strpos( $target, '//' );
					// A path is kept as it is: Redirection reads it from the domain root, like the source. Anything else must
					// start with http(s):// and a host (a token alone is URL-encoded, so it can never make a whole address).
					$target = $is_path ? esc_url_raw( $target ) : ( 1 === preg_match( '#^https?://[^/?\#%]#i', $target ) ? esc_url_raw( $target, array( 'http', 'https' ) ) : '' );
					if ( '' === $target ) {
						return new WP_Error( 'autoany_red_target', __( 'The target must be a full http or https address or a path on this site.', 'perforks-workflow-automations' ) );
					}
					if ( method_exists( 'Red_Item', 'get_for_matched_url' ) ) {
						foreach ( (array) Red_Item::get_for_matched_url( $source ) as $existing ) {
							if ( ! ( method_exists( $existing, 'is_regex' ) && $existing->is_regex() ) ) {
								/* translators: %s: source path. */
								return new WP_Error( 'autoany_red_exists', sprintf( __( 'There already is a redirect for %s.', 'perforks-workflow-automations' ), $source ) );
							}
						}
					}
					// At most 50 new redirects per recipe and day, so a flood of 404s cannot fill the redirect list.
					$recipe_id = isset( $context['recipe']['id'] ) ? (int) $context['recipe']['id'] : 0;
					$counter   = 'autoany_red_' . $recipe_id . '_' . gmdate( 'Ymd' );
					$made      = (int) get_transient( $counter );
					if ( $made >= 50 ) {
						return new WP_Error( 'autoany_red_limit', __( 'This recipe already added 50 redirects today; more are refused until tomorrow.', 'perforks-workflow-automations' ) );
					}
					$group = (int) $args['group_id'];
					if ( $group <= 0 && method_exists( 'Red_Group', 'get_all_for_module' ) ) {
						$groups = Red_Group::get_all_for_module( 1 ); // 1 = Redirection's "WordPress" module.
						$group  = isset( $groups[0]['id'] ) ? (int) $groups[0]['id'] : 0;
					}
					$code = in_array( (string) $args['code'], array( '301', '302', '307', '308' ), true ) ? (int) $args['code'] : 301;
					$item = Red_Item::create(
						array(
							'url'         => $source,
							'match_type'  => 'url',
							'action_type' => 'url',
							'action_code' => $code,
							'action_data' => array( 'url' => $target ),
							'group_id'    => $group,
							'title'       => trim( wp_strip_all_tags( (string) $args['title'] ) ),
							'regex'       => 0,
						)
					);
					if ( is_wp_error( $item ) ) {
						/* translators: %s: error from Redirection. */
						return new WP_Error( 'autoany_red_create', sprintf( __( 'Redirection refused the redirect: %s', 'perforks-workflow-automations' ), $item->get_error_message() ) );
					}
					set_transient( $counter, $made + 1, DAY_IN_SECONDS );
					$id = method_exists( $item, 'get_id' ) ? (int) $item->get_id() : 0;
					return array(
						/* translators: 1: source path, 2: target URL, 3: HTTP status code. */
						'message' => sprintf( __( 'Redirect %1$s → %2$s (%3$d)', 'perforks-workflow-automations' ), $source, $target, $code ),
						'id'      => $id,
					);
				},
			)
		);

		AutoAny_Registry::trigger(
			'redirection/404',
			array(
				'label'          => __( 'Redirection logged a 404 error', 'perforks-workflow-automations' ),
				'group'          => 'Redirection',
				'hook'           => 'redirection_404',
				'requires'       => $red_requires,
				'requires_label' => 'Redirection',
				'fields'         => array(
					'contains' => array(
						'tokens' => false,
						'type'   => 'text',
						'label'  => __( 'Only when the URL contains (empty = every 404)', 'perforks-workflow-automations' ),
						'help'   => __( 'Redirection must log 404 errors (Redirection → Options → 404 Logs). Bots cause many 404s: a filter keeps the recipe from running for each one.', 'perforks-workflow-automations' ),
					),
				),
				'context'        => function ( $hook_args, $args ) {
					$row = isset( $hook_args[0] ) && is_array( $hook_args[0] ) ? $hook_args[0] : array();
					$url = isset( $row['url'] ) ? (string) $row['url'] : '';
					if ( '' === $url ) {
						return false;
					}
					$contains = isset( $args['contains'] ) ? trim( (string) $args['contains'] ) : '';
					if ( '' !== $contains && false === stripos( $url, $contains ) ) {
						return false;
					}
					return array(
						'url'      => autoany_cut( $url, 1000 ),
						'referrer' => isset( $row['referrer'] ) ? autoany_cut( (string) $row['referrer'], 1000 ) : '',
						'agent'    => isset( $row['agent'] ) ? autoany_cut( (string) $row['agent'], 300 ) : '',
					);
				},
				'tokens'         => array( 'trigger.url', 'trigger.referrer', 'trigger.agent' ),
			)
		);
	}
);
