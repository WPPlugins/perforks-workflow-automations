<?php
/**
 * The rest of WordPress itself: settings, tools, comments, menus, users, privacy requests, caches, and the
 * events of media, themes, plugins, updates and users.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Empty every page cache this site has: WordPress' object cache and the caches of common caching plugins and
 * hosts, through each one's own public function or hook.
 *
 * @return string[] Names of what was cleared.
 */
function autoany_clear_caches() {
	$done = array();
	// On a network the object cache is shared by every site: only a network administrator's recipe empties it.
	if ( ! is_multisite() || is_super_admin() ) {
		wp_cache_flush();
		$done[] = __( 'object cache', 'perforks-workflow-automations' );
	}
	$calls  = array(
		'WP Super Cache'       => function_exists( 'wp_cache_clear_cache' ) ? 'wp_cache_clear_cache' : null,
		'W3 Total Cache'       => function_exists( 'w3tc_flush_all' ) ? 'w3tc_flush_all' : null,
		'WP Rocket'            => function_exists( 'rocket_clean_domain' ) ? 'rocket_clean_domain' : null,
		'WP Fastest Cache'     => function_exists( 'wpfc_clear_all_cache' ) ? 'wpfc_clear_all_cache' : null,
		'SiteGround Optimizer' => function_exists( 'sg_cachepress_purge_cache' ) ? 'sg_cachepress_purge_cache' : null,
		'Autoptimize'          => class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ? array( 'autoptimizeCache', 'clearall' ) : null,
	);
	foreach ( $calls as $name => $callable ) {
		if ( $callable ) {
			try {
				call_user_func( $callable );
				$done[] = $name;
			} catch ( Throwable $e ) {
				unset( $e ); // One cache that fails must not stop the others.
			}
		}
	}
	// Plugins that offer a "purge everything" hook of their own; each is only fired when that plugin listens to it.
	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Other plugins' own hooks.
	if ( has_action( 'litespeed_purge_all' ) ) {
		do_action( 'litespeed_purge_all' );
		$done[] = 'LiteSpeed Cache';
	}
	if ( has_action( 'breeze_clear_all_cache' ) ) {
		do_action( 'breeze_clear_all_cache' );
		$done[] = 'Breeze';
	}
	if ( has_action( 'cache_enabler_clear_complete_cache' ) ) {
		do_action( 'cache_enabler_clear_complete_cache' );
		$done[] = 'Cache Enabler';
	}
	if ( has_action( 'wphb_clear_page_cache' ) ) {
		do_action( 'wphb_clear_page_cache' );
		$done[] = 'Hummingbird';
	}
	if ( has_action( 'rt_nginx_helper_purge_all' ) ) {
		do_action( 'rt_nginx_helper_purge_all' );
		$done[] = 'Nginx Helper';
	}
	if ( has_action( 'swcfpc_purge_cache' ) ) {
		do_action( 'swcfpc_purge_cache' );
		$done[] = 'Super Page Cache';
	}
	// phpcs:enable
	if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) && method_exists( \Elementor\Plugin::$instance->files_manager, 'clear_cache' ) ) {
		\Elementor\Plugin::$instance->files_manager->clear_cache();
		$done[] = 'Elementor CSS';
	}
	return $done;
}

/**
 * Comment data for trigger context.
 *
 * @param WP_Comment|int $comment Comment.
 * @return array
 */
function autoany_comment_context( $comment ) {
	$comment = get_comment( $comment );
	if ( ! $comment ) {
		return array();
	}
	return array(
		'id'      => (int) $comment->comment_ID,
		'author'  => $comment->comment_author,
		'email'   => $comment->comment_author_email,
		'content' => $comment->comment_content,
		'url'     => get_comment_link( $comment ),
	);
}

add_action(
	'autoany_register',
	function () {
		$g_site    = __( 'Site', 'perforks-workflow-automations' );
		$g_content = __( 'Content', 'perforks-workflow-automations' );
		$g_users   = __( 'Users', 'perforks-workflow-automations' );
		$keep      = __( '— keep —', 'perforks-workflow-automations' );

		/* ---------- Triggers ---------- */

		AutoAny_Registry::trigger(
			'core/media_uploaded',
			array(
				'label'   => __( 'A file is added to the media library', 'perforks-workflow-automations' ),
				'group'   => $g_content,
				'hook'    => 'add_attachment',
				'context' => function ( $hook_args ) {
					$post = get_post( (int) $hook_args[0] );
					if ( ! $post ) {
						return false;
					}
					$author = get_userdata( (int) $post->post_author );
					return array(
						'media' => array(
							'id'     => (int) $post->ID,
							'title'  => $post->post_title,
							'url'    => (string) wp_get_attachment_url( $post->ID ),
							'type'   => $post->post_mime_type,
							'author' => $author ? $author->display_name : '',
							'parent' => (int) $post->post_parent,
						),
					);
				},
				'tokens'  => array( 'trigger.media.id', 'trigger.media.title', 'trigger.media.url', 'trigger.media.type', 'trigger.media.author' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/comment_spam',
			array(
				'label'   => __( 'A comment is marked as spam', 'perforks-workflow-automations' ),
				'group'   => $g_content,
				'hook'    => 'spammed_comment',
				'context' => function ( $hook_args ) {
					$comment = autoany_comment_context( (int) $hook_args[0] );
					return $comment ? array( 'comment' => $comment ) : false;
				},
				'tokens'  => array( 'trigger.comment.id', 'trigger.comment.author', 'trigger.comment.content' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/theme_switched',
			array(
				'label'         => __( 'The theme is changed', 'perforks-workflow-automations' ),
				'group'         => $g_site,
				'hook'          => 'switch_theme',
				'accepted_args' => 3,
				'context'       => function ( $hook_args ) {
					$old = isset( $hook_args[2] ) && $hook_args[2] instanceof WP_Theme ? $hook_args[2]->get( 'Name' ) : '';
					return array(
						'theme'     => (string) $hook_args[0],
						'old_theme' => (string) $old,
					);
				},
				'tokens'        => array( 'trigger.theme', 'trigger.old_theme' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/plugin_deactivated',
			array(
				'label'   => __( 'A plugin is deactivated', 'perforks-workflow-automations' ),
				'group'   => $g_site,
				'hook'    => 'deactivated_plugin',
				'context' => function ( $hook_args ) {
					return array( 'plugin' => (string) $hook_args[0] );
				},
				'tokens'  => array( 'trigger.plugin' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/updated',
			array(
				'label'         => __( 'WordPress, a plugin, a theme or a translation was updated', 'perforks-workflow-automations' ),
				'group'         => $g_site,
				'hook'          => 'upgrader_process_complete',
				'accepted_args' => 2,
				'fields'        => array(
					'type' => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'What', 'perforks-workflow-automations' ),
						'default' => '',
						'options' => array(
							''            => __( 'Anything', 'perforks-workflow-automations' ),
							'plugin'      => __( 'Plugins', 'perforks-workflow-automations' ),
							'theme'       => __( 'Themes', 'perforks-workflow-automations' ),
							'core'        => __( 'WordPress itself', 'perforks-workflow-automations' ),
							'translation' => __( 'Translations', 'perforks-workflow-automations' ),
						),
					),
				),
				'context'       => function ( $hook_args, $trigger_args ) {
					$extra = isset( $hook_args[1] ) && is_array( $hook_args[1] ) ? $hook_args[1] : array();
					$type  = isset( $extra['type'] ) ? (string) $extra['type'] : '';
					if ( ! isset( $extra['action'] ) || 'update' !== $extra['action'] || ( '' !== (string) $trigger_args['type'] && $trigger_args['type'] !== $type ) ) {
						return false;
					}
					$items = array();
					if ( 'plugin' === $type ) {
						$items = isset( $extra['plugins'] ) ? (array) $extra['plugins'] : ( isset( $extra['plugin'] ) ? array( $extra['plugin'] ) : array() );
					} elseif ( 'theme' === $type ) {
						$items = isset( $extra['themes'] ) ? (array) $extra['themes'] : ( isset( $extra['theme'] ) ? array( $extra['theme'] ) : array() );
					} elseif ( 'core' === $type ) {
						$items = array( 'WordPress ' . get_bloginfo( 'version' ) );
					} elseif ( 'translation' === $type && isset( $extra['translations'] ) ) {
						foreach ( (array) $extra['translations'] as $t ) {
							$items[] = isset( $t['slug'], $t['language'] ) ? $t['slug'] . ' (' . $t['language'] . ')' : '';
						}
					}
					return array(
						'type'  => $type,
						'items' => implode( ', ', array_filter( array_map( 'strval', $items ) ) ),
					);
				},
				'tokens'        => array( 'trigger.type', 'trigger.items' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/user_updated',
			array(
				'label'   => __( 'A user profile is updated', 'perforks-workflow-automations' ),
				'group'   => $g_users,
				'hook'    => 'profile_update',
				'context' => function ( $hook_args ) {
					return array( 'user' => autoany_user_context( (int) $hook_args[0] ) );
				},
				'tokens'  => array( 'trigger.user.email', 'trigger.user.display_name', 'trigger.user.roles' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/user_deleted',
			array(
				'label'   => __( 'A user is deleted', 'perforks-workflow-automations' ),
				'group'   => $g_users,
				'hook'    => 'delete_user', // Before the deletion, while the user's data can still be read.
				'context' => function ( $hook_args ) {
					return array( 'user' => autoany_user_context( (int) $hook_args[0] ) );
				},
				'tokens'  => array( 'trigger.user.email', 'trigger.user.display_name' ),
			)
		);

		/* ---------- Actions ---------- */

		AutoAny_Registry::action(
			'core/site_settings',
			array(
				'label'     => __( 'Change WordPress settings (title, tagline, reading, permalinks…)', 'perforks-workflow-automations' ),
				'group'     => $g_site,
				'dangerous' => true,
				'fields'    => array(
					'blogname'               => array(
						'tokens' => false,
						'type'   => 'text',
						'label'  => __( 'Site title (empty = keep)', 'perforks-workflow-automations' ),
					),
					'blogdescription'        => array(
						'tokens' => false,
						'type'   => 'text',
						'label'  => __( 'Tagline (empty = keep)', 'perforks-workflow-automations' ),
					),
					'timezone_string'        => array(
						'tokens' => false,
						'type'   => 'text',
						'label'  => __( 'Time zone, e.g. Europe/Athens (empty = keep)', 'perforks-workflow-automations' ),
					),
					'date_format'            => array(
						'tokens' => false,
						'type'   => 'text',
						'label'  => __( 'Date format, e.g. d/m/Y (empty = keep)', 'perforks-workflow-automations' ),
					),
					'time_format'            => array(
						'tokens' => false,
						'type'   => 'text',
						'label'  => __( 'Time format, e.g. H:i (empty = keep)', 'perforks-workflow-automations' ),
					),
					'posts_per_page'         => array(
						'tokens' => false,
						'type'   => 'int',
						'label'  => __( 'Blog pages show at most (0 = keep)', 'perforks-workflow-automations' ),
					),
					'show_on_front'          => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Your homepage displays', 'perforks-workflow-automations' ),
						'default' => '',
						'options' => array(
							''      => $keep,
							'posts' => __( 'Your latest posts', 'perforks-workflow-automations' ),
							'page'  => __( 'A static page', 'perforks-workflow-automations' ),
						),
					),
					'page_on_front'          => array(
						'tokens'  => false,
						'type'    => 'int',
						'label'   => __( 'Homepage: page ID (0 = keep)', 'perforks-workflow-automations' ),
						'show_if' => array( 'show_on_front' => array( 'page' ) ),
					),
					'page_for_posts'         => array(
						'tokens'  => false,
						'type'    => 'int',
						'label'   => __( 'Posts page: page ID (0 = keep)', 'perforks-workflow-automations' ),
						'show_if' => array( 'show_on_front' => array( 'page' ) ),
					),
					'blog_public'            => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Search engine visibility', 'perforks-workflow-automations' ),
						'default' => '',
						'options' => array(
							''  => $keep,
							'1' => __( 'Allow search engines', 'perforks-workflow-automations' ),
							'0' => __( 'Discourage search engines', 'perforks-workflow-automations' ),
						),
					),
					'default_comment_status' => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Comments on new posts', 'perforks-workflow-automations' ),
						'default' => '',
						'options' => array(
							''       => $keep,
							'open'   => __( 'Allowed', 'perforks-workflow-automations' ),
							'closed' => __( 'Closed', 'perforks-workflow-automations' ),
						),
					),
					'permalink_structure'    => array(
						'tokens' => false,
						'type'   => 'text',
						'label'  => __( 'Permalink structure, e.g. /%postname%/ (empty = keep)', 'perforks-workflow-automations' ),
					),
				),
				'run'       => function ( $args ) {
					if ( ! current_user_can( 'manage_options' ) ) {
						return new WP_Error( 'autoany_cap', __( 'The recipe owner may not change the site settings.', 'perforks-workflow-automations' ) );
					}
					$set = array();
					foreach ( array( 'blogname', 'blogdescription', 'date_format', 'time_format' ) as $name ) {
						if ( '' !== trim( (string) $args[ $name ] ) ) {
							update_option( $name, sanitize_option( $name, (string) $args[ $name ] ) );
							$set[] = $name;
						}
					}
					if ( '' !== trim( (string) $args['timezone_string'] ) ) {
						if ( ! in_array( $args['timezone_string'], timezone_identifiers_list(), true ) ) {
							/* translators: %s: time zone as typed. */
							return new WP_Error( 'autoany_timezone', sprintf( __( '"%s" is not a time zone; use a name such as Europe/Athens.', 'perforks-workflow-automations' ), $args['timezone_string'] ) );
						}
						update_option( 'timezone_string', $args['timezone_string'] );
						update_option( 'gmt_offset', '' );
						$set[] = 'timezone_string';
					}
					if ( (int) $args['posts_per_page'] > 0 ) {
						update_option( 'posts_per_page', min( 1000, (int) $args['posts_per_page'] ) );
						$set[] = 'posts_per_page';
					}
					if ( in_array( $args['show_on_front'], array( 'posts', 'page' ), true ) ) {
						foreach ( array( 'page_on_front', 'page_for_posts' ) as $name ) {
							$page = (int) $args[ $name ];
							if ( $page > 0 ) {
								if ( 'page' !== get_post_type( $page ) || 'publish' !== get_post_status( $page ) ) {
									/* translators: %d: page id. */
									return new WP_Error( 'autoany_front_page', sprintf( __( 'Page %d does not exist or is not published.', 'perforks-workflow-automations' ), $page ) );
								}
								update_option( $name, $page );
								$set[] = $name;
							}
						}
						update_option( 'show_on_front', $args['show_on_front'] );
						$set[] = 'show_on_front';
					}
					if ( in_array( (string) $args['blog_public'], array( '0', '1' ), true ) ) {
						update_option( 'blog_public', (string) $args['blog_public'] );
						$set[] = 'blog_public';
					}
					if ( in_array( $args['default_comment_status'], array( 'open', 'closed' ), true ) ) {
						update_option( 'default_comment_status', $args['default_comment_status'] );
						$set[] = 'default_comment_status';
					}
					if ( '' !== trim( (string) $args['permalink_structure'] ) ) {
						$structure = sanitize_option( 'permalink_structure', (string) $args['permalink_structure'] );
						if ( '' === $structure || false === strpos( $structure, '%' ) ) {
							return new WP_Error( 'autoany_permalinks', __( 'The permalink structure must contain at least one tag such as %postname%.', 'perforks-workflow-automations' ) );
						}
						global $wp_rewrite;
						$wp_rewrite->set_permalink_structure( $structure );
						flush_rewrite_rules( false );
						$set[] = 'permalink_structure';
					}
					if ( ! $set ) {
						return array( 'message' => __( 'Nothing to change.', 'perforks-workflow-automations' ) );
					}
					return array(
						/* translators: %s: list of settings. */
						'message' => sprintf( __( 'Changed: %s', 'perforks-workflow-automations' ), implode( ', ', $set ) ),
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/flush_permalinks',
			array(
				'label'  => __( 'Refresh permalinks (fixes "page not found" after changes)', 'perforks-workflow-automations' ),
				'group'  => $g_site,
				'fields' => array(),
				'run'    => function () {
					if ( ! current_user_can( 'manage_options' ) ) {
						return new WP_Error( 'autoany_cap', __( 'The recipe owner may not change the site settings.', 'perforks-workflow-automations' ) );
					}
					flush_rewrite_rules( false );
					return array( 'message' => __( 'Permalinks refreshed.', 'perforks-workflow-automations' ) );
				},
			)
		);

		AutoAny_Registry::action(
			'core/clear_cache',
			array(
				'label'  => __( 'Clear the site caches (WordPress and caching plugins)', 'perforks-workflow-automations' ),
				'group'  => $g_site,
				'fields' => array(),
				'run'    => function () {
					if ( ! current_user_can( 'manage_options' ) ) {
						return new WP_Error( 'autoany_cap', __( 'The recipe owner may not change the site settings.', 'perforks-workflow-automations' ) );
					}
					return array(
						/* translators: %s: list of caches. */
						'message' => sprintf( __( 'Cleared: %s', 'perforks-workflow-automations' ), implode( ', ', autoany_clear_caches() ) ),
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/comment_action',
			array(
				'label'  => __( 'Approve, hold, spam, trash or reply to a comment', 'perforks-workflow-automations' ),
				'group'  => $g_content,
				'fields' => array(
					'comment_id' => array(
						'type'     => 'int',
						'label'    => __( 'Comment ID (e.g. {{trigger.comment.id}})', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'do'         => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Change it to', 'perforks-workflow-automations' ),
						'default' => '',
						'options' => array(
							''        => $keep,
							'approve' => __( 'Approved', 'perforks-workflow-automations' ),
							'hold'    => __( 'Pending', 'perforks-workflow-automations' ),
							'spam'    => __( 'Spam', 'perforks-workflow-automations' ),
							'trash'   => __( 'Trash', 'perforks-workflow-automations' ),
						),
					),
					'reply'      => array(
						'type'  => 'textarea',
						'label' => __( 'Reply (empty = no reply)', 'perforks-workflow-automations' ),
					),
				),
				'run'    => function ( $args ) {
					$comment = (int) $args['comment_id'] > 0 ? get_comment( (int) $args['comment_id'] ) : null;
					if ( ! $comment ) {
						/* translators: %s: comment id. */
						return new WP_Error( 'autoany_comment_missing', sprintf( __( 'Comment %s does not exist.', 'perforks-workflow-automations' ), (string) $args['comment_id'] ) );
					}
					if ( ! current_user_can( 'edit_comment', $comment->comment_ID ) ) {
						return new WP_Error( 'autoany_comment_cap', __( 'The recipe owner may not moderate this comment.', 'perforks-workflow-automations' ) );
					}
					$done = array();
					if ( '' !== (string) $args['do'] ) {
						$result = wp_set_comment_status( $comment, $args['do'], true );
						if ( is_wp_error( $result ) ) {
							return $result;
						}
						$done[] = $args['do'];
					}
					$reply_id = 0;
					if ( '' !== trim( (string) $args['reply'] ) ) {
						$user     = wp_get_current_user();
						$reply_id = wp_new_comment(
							wp_slash(
								array(
									'comment_post_ID'      => (int) $comment->comment_post_ID,
									'comment_parent'       => (int) $comment->comment_ID,
									'comment_content'      => (string) $args['reply'],
									'user_id'              => (int) $user->ID,
									'comment_author'       => $user->display_name,
									'comment_author_email' => $user->user_email,
									'comment_author_url'   => $user->user_url,
								)
							),
							true
						);
						if ( is_wp_error( $reply_id ) ) {
							return $reply_id;
						}
						$done[] = __( 'replied', 'perforks-workflow-automations' );
					}
					return array(
						/* translators: 1: comment id, 2: what was done. */
						'message'  => $done ? sprintf( __( 'Comment #%1$d: %2$s', 'perforks-workflow-automations' ), $comment->comment_ID, implode( ', ', $done ) ) : __( 'Nothing to change.', 'perforks-workflow-automations' ),
						'reply_id' => (int) $reply_id,
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/add_menu_item',
			array(
				'label'  => __( 'Add a page, post or link to a menu', 'perforks-workflow-automations' ),
				'group'  => $g_site,
				'fields' => array(
					'menu'    => array(
						'tokens'   => false,
						'type'     => 'int',
						'label'    => __( 'Menu', 'perforks-workflow-automations' ),
						'required' => true,
						'suggest'  => 'menus',
					),
					'post_id' => array(
						'type'  => 'int',
						'label' => __( 'Page or post ID (e.g. {{steps.1.id}}; 0 = a link instead)', 'perforks-workflow-automations' ),
					),
					'url'     => array(
						'type'  => 'url',
						'label' => __( 'Link address (when there is no page or post)', 'perforks-workflow-automations' ),
					),
					'title'   => array(
						'type'  => 'text',
						'label' => __( 'Menu label (empty = page title)', 'perforks-workflow-automations' ),
					),
					'parent'  => array(
						'tokens' => false,
						'type'   => 'int',
						'label'  => __( 'Put it under menu item ID (0 = top level)', 'perforks-workflow-automations' ),
					),
				),
				'run'    => function ( $args ) {
					if ( ! current_user_can( 'edit_theme_options' ) ) {
						return new WP_Error( 'autoany_cap', __( 'The recipe owner may not change menus.', 'perforks-workflow-automations' ) );
					}
					$menu = wp_get_nav_menu_object( (int) $args['menu'] );
					if ( ! $menu ) {
						/* translators: %s: menu id. */
						return new WP_Error( 'autoany_menu_missing', sprintf( __( 'Menu %s does not exist.', 'perforks-workflow-automations' ), (string) $args['menu'] ) );
					}
					$item = array(
						'menu-item-status'    => 'publish',
						'menu-item-title'     => wp_strip_all_tags( (string) $args['title'] ),
						'menu-item-parent-id' => max( 0, (int) $args['parent'] ),
					);
					if ( (int) $args['post_id'] > 0 ) {
						$post = get_post( (int) $args['post_id'] );
						if ( ! $post || ! is_post_type_viewable( $post->post_type ) ) {
							/* translators: %s: post id. */
							return new WP_Error( 'autoany_post_missing', sprintf( __( 'Post %s does not exist.', 'perforks-workflow-automations' ), (string) $args['post_id'] ) );
						}
						if ( 'publish' !== $post->post_status ) {
							// The id may come from trigger data: a draft's or private post's title never appears in a menu.
							/* translators: %d: post id. */
							return new WP_Error( 'autoany_menu_unpublished', sprintf( __( 'Post %d is not published, so it is not added to a menu.', 'perforks-workflow-automations' ), $post->ID ) );
						}
						$item += array(
							'menu-item-type'      => 'post_type',
							'menu-item-object'    => $post->post_type,
							'menu-item-object-id' => $post->ID,
						);
					} elseif ( '' !== (string) $args['url'] ) {
						$item += array(
							'menu-item-type' => 'custom',
							'menu-item-url'  => esc_url_raw( (string) $args['url'] ),
						);
						if ( '' === $item['menu-item-title'] ) {
							$item['menu-item-title'] = (string) $args['url'];
						}
					} else {
						return new WP_Error( 'autoany_menu_target', __( 'Give a page or post ID, or a link address.', 'perforks-workflow-automations' ) );
					}
					$id = wp_update_nav_menu_item( $menu->term_id, 0, wp_slash( $item ) );
					if ( is_wp_error( $id ) ) {
						return $id;
					}
					return array(
						/* translators: 1: menu name. */
						'message' => sprintf( __( 'Added to the menu "%s"', 'perforks-workflow-automations' ), $menu->name ),
						'id'      => (int) $id,
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/create_user',
			array(
				'label'     => __( 'Create a user (not an administrator or editor)', 'perforks-workflow-automations' ),
				'group'     => $g_users,
				'dangerous' => true,
				'fields'    => array(
					'email'      => array(
						'type'       => 'text',
						'label'      => __( 'Email', 'perforks-workflow-automations' ),
						'required'   => true,
						'recipients' => true, // A token from visitor data may give one address, never a list.
					),
					'username'   => array(
						'type'  => 'text',
						'label' => __( 'Username (empty = from the email)', 'perforks-workflow-automations' ),
					),
					'role'       => array(
						'tokens'   => false,
						'type'     => 'text',
						'label'    => __( 'Role', 'perforks-workflow-automations' ),
						'default'  => 'subscriber',
						'suggest'  => 'roles',
						'required' => true,
					),
					'first_name' => array(
						'type'  => 'text',
						'label' => __( 'First name', 'perforks-workflow-automations' ),
					),
					'last_name'  => array(
						'type'  => 'text',
						'label' => __( 'Last name', 'perforks-workflow-automations' ),
					),
					'notify'     => array(
						'type'    => 'bool',
						'label'   => __( 'Email the new user a link to set a password', 'perforks-workflow-automations' ),
						'default' => true,
					),
				),
				'run'       => function ( $args ) {
					if ( ! current_user_can( 'create_users' ) || ! current_user_can( 'promote_users' ) ) {
						return new WP_Error( 'autoany_cap', __( 'The recipe owner may not create users.', 'perforks-workflow-automations' ) );
					}
					$role = (string) $args['role'];
					// Never a role that manages the site, and never one that may save unfiltered HTML (scripts), which could
					// be turned against the administrators: an account made from form data must not be able to do either.
					if ( ! get_role( $role ) || autoany_is_privileged_role( $role ) || get_role( $role )->has_cap( 'unfiltered_html' ) ) {
						/* translators: %s: role. */
						return new WP_Error( 'autoany_role', sprintf( __( 'A recipe cannot create users with the role "%s".', 'perforks-workflow-automations' ), $role ) );
					}
					$email = sanitize_email( (string) $args['email'] );
					if ( ! is_email( $email ) ) {
						return new WP_Error( 'autoany_email', __( 'The email address is not valid.', 'perforks-workflow-automations' ) );
					}
					$login = sanitize_user( '' !== trim( (string) $args['username'] ) ? (string) $args['username'] : strstr( $email, '@', true ), true );
					if ( '' === $login ) {
						$login = 'user' . wp_rand( 1000, 9999 );
					}
					$id = wp_insert_user(
						array(
							'user_login' => $login,
							'user_email' => $email,
							'user_pass'  => wp_generate_password( 24, true, true ),
							'role'       => $role,
							'first_name' => sanitize_text_field( (string) $args['first_name'] ),
							'last_name'  => sanitize_text_field( (string) $args['last_name'] ),
						)
					);
					if ( is_wp_error( $id ) ) {
						return $id;
					}
					if ( ! empty( $args['notify'] ) ) {
						wp_new_user_notification( $id, null, 'user' );
					}
					return array(
						/* translators: 1: username, 2: role. */
						'message' => sprintf( __( 'Created user %1$s (%2$s)', 'perforks-workflow-automations' ), $login, $role ),
						'id'      => (int) $id,
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/privacy_request',
			array(
				'label'  => __( 'Start a personal data export or erasure request', 'perforks-workflow-automations' ),
				'group'  => $g_users,
				'fields' => array(
					'email' => array(
						'type'       => 'text',
						'label'      => __( 'Email of the person', 'perforks-workflow-automations' ),
						'required'   => true,
						'recipients' => true,
					),
					'type'  => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Request', 'perforks-workflow-automations' ),
						'default' => 'export_personal_data',
						'options' => array(
							'export_personal_data' => __( 'Export personal data', 'perforks-workflow-automations' ),
							'remove_personal_data' => __( 'Erase personal data', 'perforks-workflow-automations' ),
						),
					),
				),
				'run'    => function ( $args ) {
					$cap = 'remove_personal_data' === $args['type'] ? 'erase_others_personal_data' : 'export_others_personal_data';
					if ( ! current_user_can( $cap ) ) {
						return new WP_Error( 'autoany_cap', __( 'The recipe owner may not handle personal data requests.', 'perforks-workflow-automations' ) );
					}
					$id = wp_create_user_request( sanitize_email( (string) $args['email'] ), (string) $args['type'] );
					if ( is_wp_error( $id ) ) {
						return $id;
					}
					wp_send_user_request( $id ); // The person confirms by email, as with a request made on the Tools screen.
					return array(
						/* translators: %d: request id. */
						'message' => sprintf( __( 'Request #%d created; a confirmation email was sent.', 'perforks-workflow-automations' ), $id ),
						'id'      => (int) $id,
					);
				},
			)
		);
	}
);
