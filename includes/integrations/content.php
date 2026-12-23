<?php
/**
 * Content, users, comments and settings: more triggers, and actions that create or change them.
 *
 * Actions run as the recipe owner (an administrator), and each one still checks the matching capability,
 * so a recipe can never do more than its owner could do by hand.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Meta keys that must never be written by a recipe (they grant capabilities or log users in).
 *
 * @param string $key Meta key.
 * @return bool
 */
function autoany_is_blocked_user_meta( $key ) {
	// Plain ASCII only, then compared in lower case: the database matches meta keys without regard to case, accents
	// or invisible characters, so "WP_Capabilities" and "wp_capabilitíes" are both "wp_capabilities" to it.
	if ( ! AutoAny_Discovery::plain_name( $key ) ) {
		return true;
	}
	$key = strtolower( (string) $key );
	foreach ( array( 'capabilities', 'user_level', 'session_tokens', 'application_passwords', 'password', 'user_pass', 'activation_key', 'primary_blog', 'source_domain' ) as $needle ) {
		if ( false !== strpos( $key, $needle ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Post meta keys a recipe may not write: WordPress' own bookkeeping (file paths of attachments, locks, trash
 * state) and this plugin's own data.
 *
 * @param string $key Meta key.
 * @return bool
 */
function autoany_is_blocked_post_meta( $key ) {
	if ( ! AutoAny_Discovery::plain_name( $key ) ) {
		return true; // See autoany_is_blocked_user_meta(): plain names only.
	}
	$key = strtolower( (string) $key );
	if ( 0 === strpos( $key, '_autoany' ) || 0 === strpos( $key, '_wp_trash_meta' ) ) {
		return true;
	}
	return in_array( $key, array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_wp_desired_post_slug', '_wp_page_template', '_pingme', '_encloseme', '_customize_changeset_uuid' ), true );
}

/**
 * A comma separated text, or a list, as a clean list.
 *
 * @param mixed $value Value.
 * @return string[]
 */
function autoany_csv( $value ) {
	if ( is_array( $value ) ) {
		$value = implode( ',', array_filter( $value, 'is_scalar' ) );
	}
	return array_values( array_filter( array_map( 'trim', explode( ',', (string) $value ) ), 'strlen' ) );
}

/**
 * Load a post the current user may edit.
 *
 * @param mixed $id Post id.
 * @return WP_Post|WP_Error
 */
function autoany_editable_post( $id ) {
	// Never 0: get_post( 0 ) would return whatever post happens to be "current".
	$post = (int) $id > 0 ? get_post( (int) $id ) : null;
	if ( ! $post ) {
		/* translators: %s: post id. */
		return new WP_Error( 'autoany_post_missing', sprintf( __( 'Post %s does not exist.', 'perforks-workflow-automations' ), (string) $id ) );
	}
	if ( ! current_user_can( 'edit_post', $post->ID ) ) {
		/* translators: %d: post id. */
		return new WP_Error( 'autoany_post_cap', sprintf( __( 'The recipe owner may not edit post %d.', 'perforks-workflow-automations' ), $post->ID ) );
	}
	return $post;
}

/**
 * Optional post fields shared by the create and change steps: slug, publish date, parent, excerpt, template.
 * A publish date in the future turns "publish" into "future", which is how WordPress schedules a post.
 *
 * @param array             $args   Step args (only the keys present are used).
 * @param WP_Post_Type|null $type   Post type.
 * @param string|null       $status Status the post will have (default: $args['status']).
 * @return array|WP_Error wp_insert_post() fields.
 */
function autoany_post_extras( array $args, $type, $status = null ) {
	$out    = array();
	$status = null === $status ? ( isset( $args['status'] ) ? $args['status'] : '' ) : $status;
	if ( isset( $args['slug'] ) && '' !== trim( (string) $args['slug'] ) ) {
		$slug = sanitize_title( (string) $args['slug'] );
		if ( '' === $slug ) {
			return new WP_Error( 'autoany_slug', __( 'The slug has no usable characters.', 'perforks-workflow-automations' ) );
		}
		$out['post_name'] = $slug;
	}
	if ( isset( $args['date'] ) && '' !== trim( (string) $args['date'] ) ) {
		$ts = AutoAny_Schedule::parse_local( (string) $args['date'] );
		if ( ! $ts ) {
			/* translators: %s: the date as typed. */
			return new WP_Error( 'autoany_date', sprintf( __( 'The date "%s" is not valid; use YYYY-MM-DD HH:MM.', 'perforks-workflow-automations' ), $args['date'] ) );
		}
		$out['post_date']     = wp_date( 'Y-m-d H:i:s', $ts );
		$out['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $ts );
		$out['edit_date']     = true;
		if ( in_array( $status, array( 'publish', 'future' ), true ) ) {
			$out['post_status'] = $ts > time() ? 'future' : 'publish';
		}
	}
	if ( ! empty( $args['parent'] ) ) {
		$parent = get_post( (int) $args['parent'] );
		if ( ! $parent || ! $type || ! $type->hierarchical || $parent->post_type !== $type->name ) {
			/* translators: %d: post id. */
			return new WP_Error( 'autoany_parent', sprintf( __( 'Post %d cannot be the parent here.', 'perforks-workflow-automations' ), (int) $args['parent'] ) );
		}
		$out['post_parent'] = $parent->ID;
	}
	if ( isset( $args['excerpt'] ) && '' !== (string) $args['excerpt'] ) {
		$out['post_excerpt'] = (string) $args['excerpt'];
	}
	if ( isset( $args['template'] ) && '' !== (string) $args['template'] ) {
		$templates = $type ? wp_get_theme()->get_page_templates( null, $type->name ) : array();
		if ( 'default' !== $args['template'] && ! isset( $templates[ $args['template'] ] ) ) {
			/* translators: %s: template file. */
			return new WP_Error( 'autoany_template', sprintf( __( 'The active theme has no page template "%s" for this kind of content.', 'perforks-workflow-automations' ), $args['template'] ) );
		}
		$out['page_template'] = (string) $args['template'];
	}
	return $out;
}

/**
 * Set the featured image of a post, when the id is an image the recipe owner may use.
 *
 * @param int $post_id  Post.
 * @param int $image_id Attachment (0 = leave as it is).
 * @return bool Whether it was set.
 */
function autoany_set_featured( $post_id, $image_id ) {
	$image_id = (int) $image_id;
	if ( $image_id <= 0 || ! wp_attachment_is_image( $image_id ) || ! current_user_can( 'edit_post', $post_id ) || ! post_type_supports( get_post_type( $post_id ), 'thumbnail' ) ) {
		return false;
	}
	return (bool) set_post_thumbnail( $post_id, $image_id );
}

/**
 * Load a user the current user may edit.
 *
 * @param mixed  $id  User id.
 * @param string $cap Capability (edit_user / promote_user).
 * @return WP_User|WP_Error
 */
function autoany_editable_user( $id, $cap = 'edit_user' ) {
	$user = (int) $id > 0 ? get_userdata( (int) $id ) : false;
	if ( ! $user ) {
		/* translators: %s: user id. */
		return new WP_Error( 'autoany_user_missing', sprintf( __( 'User %s does not exist.', 'perforks-workflow-automations' ), (string) $id ) );
	}
	if ( ! current_user_can( $cap, $user->ID ) ) {
		/* translators: %d: user id. */
		return new WP_Error( 'autoany_user_cap', sprintf( __( 'The recipe owner may not change user %d.', 'perforks-workflow-automations' ), $user->ID ) );
	}
	return $user;
}

/**
 * Whether a role carries administrative power (settings, users, plugins, themes, code, the network), whatever its
 * name: role editors can clone the administrator role under another name. A missing role counts as privileged.
 *
 * @param string $role Role name.
 * @return bool
 */
function autoany_is_privileged_role( $role ) {
	$obj = get_role( $role );
	if ( ! $obj ) {
		return true;
	}
	$caps = array( 'manage_options', 'promote_users', 'edit_users', 'create_users', 'delete_users', 'remove_users', 'activate_plugins', 'install_plugins', 'update_plugins', 'delete_plugins', 'edit_plugins', 'install_themes', 'update_themes', 'delete_themes', 'edit_themes', 'switch_themes', 'edit_files', 'update_core', 'unfiltered_upload', 'manage_network', 'manage_sites', 'manage_network_users', 'manage_network_plugins', 'manage_network_themes', 'manage_network_options' );
	foreach ( $caps as $cap ) {
		if ( ! empty( $obj->capabilities[ $cap ] ) ) { // A capability stored as false is not granted.
			return true;
		}
	}
	return false;
}

add_action(
	'autoany_register',
	function () {
		$g_content = __( 'Content', 'perforks-workflow-automations' );
		$g_users   = __( 'Users', 'perforks-workflow-automations' );
		$g_any     = __( 'Any plugin', 'perforks-workflow-automations' );

		$post_types_field = array(
			'type'    => 'list',
			'label'   => __( 'Post types (empty = posts and pages)', 'perforks-workflow-automations' ),
			'suggest' => 'post_types',
		);
		$post_tokens      = array( 'trigger.post.id', 'trigger.post.title', 'trigger.post.url', 'trigger.post.type', 'trigger.post.status', 'trigger.post.author' );
		$post_statuses    = array(
			''        => __( '— keep —', 'perforks-workflow-automations' ),
			'draft'   => __( 'Draft', 'perforks-workflow-automations' ),
			'pending' => __( 'Pending review', 'perforks-workflow-automations' ),
			'private' => __( 'Private', 'perforks-workflow-automations' ),
			'publish' => __( 'Published', 'perforks-workflow-automations' ),
			'trash'   => __( 'Trash', 'perforks-workflow-automations' ),
		);

		/* ---------- Triggers ---------- */

		AutoAny_Registry::trigger(
			'core/post_status',
			array(
				'label'         => __( 'Post status changes (e.g. draft → pending)', 'perforks-workflow-automations' ),
				'group'         => $g_content,
				'hook'          => 'transition_post_status',
				'accepted_args' => 3,
				'fields'        => array(
					'post_types' => $post_types_field,
					'from'       => array(
						'type'    => 'list',
						'label'   => __( 'From status (empty = any)', 'perforks-workflow-automations' ),
						'suggest' => 'post_statuses',
					),
					'to'         => array(
						'type'    => 'list',
						'label'   => __( 'To status (empty = any)', 'perforks-workflow-automations' ),
						'suggest' => 'post_statuses',
					),
				),
				'context'       => function ( $hook_args, $args ) {
					list( $new, $old, $post ) = $hook_args;
					if ( $new === $old || in_array( $new, array( 'auto-draft', 'inherit' ), true ) || wp_is_post_revision( $post ) || ! in_array( $post->post_type, autoany_post_types_arg( $args ), true ) ) {
						return false;
					}
					if ( ( ! empty( $args['from'] ) && ! in_array( $old, (array) $args['from'], true ) ) || ( ! empty( $args['to'] ) && ! in_array( $new, (array) $args['to'], true ) ) ) {
						return false;
					}
					return array(
						'post' => autoany_post_context( $post ),
						'from' => $old,
						'to'   => $new,
					);
				},
				'hydrate'       => 'autoany_post_hydrate', // Keeps from/to; reads the post again when the recipe runs.
				'tokens'        => array_merge( array( 'trigger.from', 'trigger.to' ), $post_tokens ),
			)
		);

		AutoAny_Registry::trigger(
			'core/post_trashed',
			array(
				'label'   => __( 'Post or page is moved to the trash', 'perforks-workflow-automations' ),
				'group'   => $g_content,
				'hook'    => 'trashed_post',
				'fields'  => array( 'post_types' => $post_types_field ),
				'context' => function ( $hook_args, $args ) {
					$post = (int) $hook_args[0] > 0 ? get_post( (int) $hook_args[0] ) : null;
					if ( ! $post || ! in_array( $post->post_type, autoany_post_types_arg( $args ), true ) ) {
						return false;
					}
					return array( 'post' => autoany_post_context( $post ) );
				},
				'tokens'  => $post_tokens,
			)
		);

		AutoAny_Registry::trigger(
			'core/post_deleted',
			array(
				'label'         => __( 'Post or page is permanently deleted', 'perforks-workflow-automations' ),
				'group'         => $g_content,
				'hook'          => 'before_delete_post',
				'accepted_args' => 2,
				'fields'        => array( 'post_types' => $post_types_field ),
				'context'       => function ( $hook_args, $args ) {
					$post = (int) $hook_args[0] > 0 ? get_post( (int) $hook_args[0] ) : null;
					if ( ! $post || ! in_array( $post->post_type, autoany_post_types_arg( $args ), true ) ) {
						return false;
					}
					return array( 'post' => autoany_post_context( $post ) ); // Read now: after this hook the post is gone.
				},
				'tokens'        => $post_tokens,
			)
		);

		AutoAny_Registry::trigger(
			'core/user_role_changed',
			array(
				'label'         => __( 'User role changes', 'perforks-workflow-automations' ),
				'group'         => $g_users,
				'hook'          => 'set_user_role',
				'accepted_args' => 3,
				'fields'        => array(
					'to' => array(
						'type'    => 'list',
						'label'   => __( 'Only when the new role is (none ticked = any)', 'perforks-workflow-automations' ),
						'suggest' => 'roles',
					),
				),
				'context'       => function ( $hook_args, $args ) {
					list( $user_id, $role, $old_roles ) = array_pad( $hook_args, 3, array() );
					if ( in_array( (string) $role, (array) $old_roles, true ) || ( ! empty( $args['to'] ) && ! in_array( (string) $role, (array) $args['to'], true ) ) ) {
						return false;
					}
					return array(
						'user'      => autoany_user_context( (int) $user_id ),
						'role'      => (string) $role,
						'old_roles' => implode( ', ', (array) $old_roles ),
					);
				},
				'tokens'        => array( 'trigger.role', 'trigger.old_roles', 'trigger.user.email', 'trigger.user.display_name' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/comment_approved',
			array(
				'label'         => __( 'Comment is approved', 'perforks-workflow-automations' ),
				'group'         => $g_content,
				'hook'          => 'transition_comment_status',
				'accepted_args' => 3,
				'context'       => function ( $hook_args ) {
					list( $new, $old, $comment ) = $hook_args;
					if ( 'approved' !== $new || 'approved' === $old || ! $comment ) {
						return false;
					}
					return array(
						'comment' => array(
							'id'      => (int) $comment->comment_ID,
							'author'  => $comment->comment_author,
							'email'   => $comment->comment_author_email,
							'content' => $comment->comment_content,
							'url'     => get_comment_link( $comment ),
						),
						'post'    => autoany_post_context( (int) $comment->comment_post_ID ),
					);
				},
				'tokens'        => array( 'trigger.comment.author', 'trigger.comment.email', 'trigger.comment.url', 'trigger.post.title' ),
			)
		);

		AutoAny_Registry::trigger(
			'core/option_changed',
			array(
				'label'         => __( 'A plugin setting changes', 'perforks-workflow-automations' ),
				'group'         => $g_any,
				'hook'          => 'updated_option',
				'accepted_args' => 3,
				'fields'        => array(
					'option' => array(
						'type'     => 'text',
						'label'    => __( 'Option name', 'perforks-workflow-automations' ),
						'required' => true,
					),
				),
				'context'       => function ( $hook_args, $args ) {
					list( $option, $old, $new ) = $hook_args;
					if ( (string) $option !== (string) $args['option'] || 0 === strpos( (string) $option, 'autoany_' ) || $old === $new ) {
						return false;
					}
					// An option whose name reads like a password, key or token: its values never reach the run log.
					$secret = AutoAny_Discovery::secret_name( $option );
					return array(
						'option' => (string) $option,
						'old'    => $secret ? '[hidden]' : autoany_plain( $old ),
						'new'    => $secret ? '[hidden]' : autoany_plain( $new ),
					);
				},
				'tokens'        => array( 'trigger.option', 'trigger.old', 'trigger.new' ),
			)
		);

		/* ---------- Actions ---------- */

		AutoAny_Registry::action(
			'core/create_post',
			array(
				'label'  => __( 'Create a post or page', 'perforks-workflow-automations' ),
				'group'  => $g_content,
				'fields' => array(
					'post_type'  => array(
						'tokens'   => false,
						'type'    => 'text',
						'label'   => __( 'Post type', 'perforks-workflow-automations' ),
						'default' => 'post',
						'suggest' => 'post_types',
					),
					'title'      => array(
						'type'     => 'text',
						'label'    => __( 'Title', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'content'    => array(
						'type'  => 'html',
						'label' => __( 'Content (HTML, tokens allowed)', 'perforks-workflow-automations' ),
					),
					'status'     => array(
						'type'    => 'select',
						'label'   => __( 'Status', 'perforks-workflow-automations' ),
						'default' => 'draft',
						'options' => array_diff_key( $post_statuses, array( '' => 1, 'trash' => 1 ) ),
					),
					'categories' => array(
						'type'  => 'text',
						'label' => __( 'Categories (names, comma separated)', 'perforks-workflow-automations' ),
					),
					'tags'       => array(
						'type'  => 'text',
						'label' => __( 'Tags (comma separated)', 'perforks-workflow-automations' ),
					),
					'slug'       => array(
						'type'  => 'text',
						'label' => __( 'Slug (empty = from the title)', 'perforks-workflow-automations' ),
					),
					'date'       => array(
						'type'  => 'datetime',
						'label' => __( 'Publish date (YYYY-MM-DD HH:MM, site time zone; empty = now)', 'perforks-workflow-automations' ),
						'help'  => __( 'A date in the future with the status "Published" schedules the post: WordPress publishes it at that time.', 'perforks-workflow-automations' ),
					),
					'parent'     => array(
						'type'  => 'int',
						'label' => __( 'Parent page ID (0 = none)', 'perforks-workflow-automations' ),
					),
					'excerpt'    => array(
						'type'  => 'textarea',
						'label' => __( 'Excerpt', 'perforks-workflow-automations' ),
					),
					'template'   => array(
						'tokens'  => false,
						'type'    => 'text',
						'label'   => __( 'Page template (empty = default)', 'perforks-workflow-automations' ),
						'suggest' => 'page_templates',
					),
					'image_id'   => array(
						'type'  => 'int',
						'label' => __( 'Featured image (media ID, 0 = none)', 'perforks-workflow-automations' ),
					),
				),
				'run'    => function ( $args ) {
					$type = post_type_exists( $args['post_type'] ) ? get_post_type_object( $args['post_type'] ) : null;
					if ( ! $type ) {
						/* translators: %s: post type. */
						return new WP_Error( 'autoany_post_type', sprintf( __( 'Post type "%s" does not exist.', 'perforks-workflow-automations' ), $args['post_type'] ) );
					}
					if ( ! current_user_can( $type->cap->create_posts ) || ( 'publish' === $args['status'] && ! current_user_can( $type->cap->publish_posts ) ) ) {
						return new WP_Error( 'autoany_post_cap', __( 'The recipe owner may not create this kind of content.', 'perforks-workflow-automations' ) );
					}
					$data = array(
						'post_type'    => $type->name,
						'post_title'   => wp_strip_all_tags( $args['title'] ),
						'post_content' => $args['content'],
						'post_status'  => $args['status'],
						'post_author'  => get_current_user_id(),
					);
					$extra = autoany_post_extras( $args, $type );
					if ( is_wp_error( $extra ) ) {
						return $extra;
					}
					$id = wp_insert_post( wp_slash( array_merge( $data, $extra ) ), true );
					if ( is_wp_error( $id ) ) {
						return $id;
					}
					autoany_set_featured( $id, isset( $args['image_id'] ) ? $args['image_id'] : 0 );
					if ( '' !== $args['categories'] && is_object_in_taxonomy( $type->name, 'category' ) ) {
						$cats = array();
						foreach ( wp_slash( autoany_csv( $args['categories'] ) ) as $name ) { // term_exists() and wp_insert_term() expect slashed names.
							$term = term_exists( $name, 'category' );
							if ( ! $term ) {
								$term = wp_insert_term( $name, 'category' );
							}
							if ( ! is_wp_error( $term ) ) {
								$cats[] = (int) $term['term_id'];
							}
						}
						wp_set_post_categories( $id, $cats );
					}
					if ( '' !== $args['tags'] && is_object_in_taxonomy( $type->name, 'post_tag' ) ) {
						wp_set_post_tags( $id, wp_slash( autoany_csv( $args['tags'] ) ) );
					}
					return array(
						/* translators: 1: post id, 2: title. */
						'message' => sprintf( __( 'Created #%1$d "%2$s"', 'perforks-workflow-automations' ), $id, get_the_title( $id ) ),
						'id'      => (int) $id,
						'url'     => get_permalink( $id ),
						'slug'    => get_post_field( 'post_name', $id ),
						'status'  => get_post_status( $id ),
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/update_post',
			array(
				'label'  => __( 'Change a post or page (title, content, status)', 'perforks-workflow-automations' ),
				'group'  => $g_content,
				'fields' => array(
					'post_id' => array(
						'type'     => 'int',
						'label'    => __( 'Post ID (e.g. {{trigger.post.id}})', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'title'   => array(
						'type'  => 'text',
						'label' => __( 'New title (empty = keep)', 'perforks-workflow-automations' ),
					),
					'content' => array(
						'type'  => 'html',
						'label' => __( 'New content (empty = keep)', 'perforks-workflow-automations' ),
					),
					'status'  => array(
						'type'    => 'select',
						'label'   => __( 'New status', 'perforks-workflow-automations' ),
						'default' => '',
						'options' => $post_statuses,
					),
					'slug'    => array(
						'type'  => 'text',
						'label' => __( 'New slug (empty = keep)', 'perforks-workflow-automations' ),
					),
					'date'    => array(
						'type'  => 'datetime',
						'label' => __( 'New publish date (YYYY-MM-DD HH:MM; empty = keep)', 'perforks-workflow-automations' ),
					),
				),
				'run'    => function ( $args ) {
					$post = autoany_editable_post( $args['post_id'] );
					if ( is_wp_error( $post ) ) {
						return $post;
					}
					if ( 'trash' === $args['status'] ) {
						if ( ! current_user_can( 'delete_post', $post->ID ) ) {
							return new WP_Error( 'autoany_post_cap', __( 'The recipe owner may not trash this post.', 'perforks-workflow-automations' ) );
						}
						wp_trash_post( $post->ID );
						/* translators: %d: post id. */
						return array( 'message' => sprintf( __( 'Moved #%d to the trash', 'perforks-workflow-automations' ), $post->ID ) );
					}
					$data = array( 'ID' => $post->ID );
					if ( '' !== $args['title'] ) {
						$data['post_title'] = wp_strip_all_tags( $args['title'] );
					}
					if ( '' !== $args['content'] ) {
						$data['post_content'] = $args['content'];
					}
					if ( '' !== $args['status'] ) {
						if ( 'publish' === $args['status'] && ! current_user_can( 'publish_post', $post->ID ) ) {
							return new WP_Error( 'autoany_post_cap', __( 'The recipe owner may not publish this post.', 'perforks-workflow-automations' ) );
						}
						$data['post_status'] = $args['status'];
					}
					$extra = autoany_post_extras(
						array(
							'slug' => isset( $args['slug'] ) ? $args['slug'] : '',
							'date' => isset( $args['date'] ) ? $args['date'] : '',
						),
						get_post_type_object( $post->post_type ),
						isset( $data['post_status'] ) ? $data['post_status'] : $post->post_status
					);
					if ( is_wp_error( $extra ) ) {
						return $extra;
					}
					$data = array_merge( $data, $extra );
					if ( isset( $data['post_status'] ) && 'future' === $data['post_status'] && ! current_user_can( 'publish_post', $post->ID ) ) {
						return new WP_Error( 'autoany_post_cap', __( 'The recipe owner may not publish this post.', 'perforks-workflow-automations' ) );
					}
					if ( 1 === count( $data ) ) {
						return array( 'message' => __( 'Nothing to change.', 'perforks-workflow-automations' ) );
					}
					$result = wp_update_post( wp_slash( $data ), true );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					return array(
						/* translators: %d: post id. */
						'message' => sprintf( __( 'Updated #%d', 'perforks-workflow-automations' ), $post->ID ),
						'id'      => $post->ID,
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/set_post_meta',
			array(
				'label'  => __( 'Set a custom field (post meta)', 'perforks-workflow-automations' ),
				'group'  => $g_content,
				'fields' => array(
					'post_id' => array(
						'type'     => 'int',
						'label'    => __( 'Post ID', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'key'     => array(
						'tokens'   => false,
						'type'     => 'text',
						'label'    => __( 'Meta key', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'value'   => array(
						'type'  => 'json',
						'label' => __( 'Value (text, number or JSON)', 'perforks-workflow-automations' ),
					),
					'delete'  => array(
						'type'  => 'bool',
						'label' => __( 'Delete the field instead', 'perforks-workflow-automations' ),
					),
				),
				'run'    => function ( $args ) {
					$post = autoany_editable_post( $args['post_id'] );
					if ( is_wp_error( $post ) ) {
						return $post;
					}
					$key = trim( (string) $args['key'] );
					if ( autoany_is_blocked_post_meta( $key ) ) {
						return new WP_Error( 'autoany_meta_key', __( 'This meta key cannot be set from a recipe.', 'perforks-workflow-automations' ) );
					}
					if ( $args['delete'] ) {
						delete_post_meta( $post->ID, $key );
						/* translators: 1: key, 2: post id. */
						return array( 'message' => sprintf( __( 'Deleted %1$s on #%2$d', 'perforks-workflow-automations' ), $key, $post->ID ) );
					}
					update_post_meta( $post->ID, $key, wp_slash( $args['value'] ) );
					/* translators: 1: key, 2: post id. */
					return array( 'message' => sprintf( __( 'Set %1$s on #%2$d', 'perforks-workflow-automations' ), $key, $post->ID ) );
				},
			)
		);

		AutoAny_Registry::action(
			'core/set_post_terms',
			array(
				'label'  => __( 'Set categories, tags or other terms', 'perforks-workflow-automations' ),
				'group'  => $g_content,
				'fields' => array(
					'post_id'  => array(
						'type'     => 'int',
						'label'    => __( 'Post ID', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'taxonomy' => array(
						'tokens'   => false,
						'type'    => 'text',
						'label'   => __( 'Taxonomy', 'perforks-workflow-automations' ),
						'default' => 'category',
						'suggest' => 'taxonomies',
					),
					'terms'    => array(
						'type'     => 'text',
						'label'    => __( 'Terms (names, comma separated)', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'append'   => array(
						'type'    => 'bool',
						'label'   => __( 'Add to the existing terms (off = replace them)', 'perforks-workflow-automations' ),
						'default' => true,
					),
				),
				'run'    => function ( $args ) {
					$post = autoany_editable_post( $args['post_id'] );
					if ( is_wp_error( $post ) ) {
						return $post;
					}
					$tax = get_taxonomy( $args['taxonomy'] );
					if ( ! $tax || ! is_object_in_taxonomy( $post->post_type, $tax->name ) ) {
						/* translators: %s: taxonomy. */
						return new WP_Error( 'autoany_tax', sprintf( __( 'Taxonomy "%s" does not apply to this post.', 'perforks-workflow-automations' ), $args['taxonomy'] ) );
					}
					if ( ! current_user_can( $tax->cap->assign_terms ) ) {
						return new WP_Error( 'autoany_tax_cap', __( 'The recipe owner may not assign these terms.', 'perforks-workflow-automations' ) );
					}
					$terms = wp_slash( autoany_csv( $args['terms'] ) ); // term_exists(), wp_insert_term() and wp_set_object_terms() expect slashed names.
					if ( $tax->hierarchical ) {
						$ids = array();
						foreach ( $terms as $name ) {
							$term = term_exists( $name, $tax->name );
							if ( ! $term ) {
								$term = wp_insert_term( $name, $tax->name );
							}
							if ( ! is_wp_error( $term ) ) {
								$ids[] = (int) $term['term_id'];
							}
						}
						$terms = $ids;
					}
					$result = wp_set_object_terms( $post->ID, $terms, $tax->name, (bool) $args['append'] );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					/* translators: 1: count, 2: taxonomy, 3: post id. */
					return array( 'message' => sprintf( __( '%1$d %2$s terms on #%3$d', 'perforks-workflow-automations' ), count( $result ), $tax->name, $post->ID ) );
				},
			)
		);

		AutoAny_Registry::action(
			'core/set_user_role',
			array(
				'label'     => __( 'Change a user role', 'perforks-workflow-automations' ),
				'group'     => $g_users,
				'dangerous' => true,
				'fields'    => array(
					'user_id' => array(
						'type'     => 'int',
						'label'    => __( 'User ID (e.g. {{trigger.user.id}})', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'role'    => array(
						'tokens'   => false,
						'type'     => 'text',
						'label'    => __( 'New role', 'perforks-workflow-automations' ),
						'required' => true,
						'suggest'  => 'roles',
					),
				),
				'run'       => function ( $args ) {
					$user = autoany_editable_user( $args['user_id'], 'promote_user' );
					if ( is_wp_error( $user ) ) {
						return $user;
					}
					$role = (string) $args['role'];
					if ( 'administrator' === $role || ! get_role( $role ) || autoany_is_privileged_role( $role ) ) {
						return new WP_Error( 'autoany_role', __( 'This role cannot be given from a recipe.', 'perforks-workflow-automations' ) );
					}
					if ( in_array( 'administrator', (array) $user->roles, true ) || is_super_admin( $user->ID ) || user_can( $user, 'manage_options' ) || user_can( $user, 'promote_users' ) || user_can( $user, 'edit_users' ) ) {
						return new WP_Error( 'autoany_role_admin', __( 'Administrators cannot be changed from a recipe.', 'perforks-workflow-automations' ) );
					}
					$user->set_role( $role );
					/* translators: 1: user, 2: role. */
					return array( 'message' => sprintf( __( '%1$s is now %2$s', 'perforks-workflow-automations' ), $user->user_login, $role ) );
				},
			)
		);

		AutoAny_Registry::action(
			'core/set_user_meta',
			array(
				'label'  => __( 'Set a user field (user meta)', 'perforks-workflow-automations' ),
				'group'  => $g_users,
				'fields' => array(
					'user_id' => array(
						'type'     => 'int',
						'label'    => __( 'User ID', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'key'     => array(
						'tokens'   => false,
						'type'     => 'text',
						'label'    => __( 'Meta key', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'value'   => array(
						'type'  => 'json',
						'label' => __( 'Value (text, number or JSON)', 'perforks-workflow-automations' ),
					),
				),
				'run'    => function ( $args ) {
					$user = autoany_editable_user( $args['user_id'] );
					if ( is_wp_error( $user ) ) {
						return $user;
					}
					$key = trim( (string) $args['key'] );
					if ( '' === $key || autoany_is_blocked_user_meta( $key ) ) {
						return new WP_Error( 'autoany_user_meta', __( 'This user field cannot be set from a recipe.', 'perforks-workflow-automations' ) );
					}
					update_user_meta( $user->ID, $key, wp_slash( $args['value'] ) );
					/* translators: 1: key, 2: user. */
					return array( 'message' => sprintf( __( 'Set %1$s for %2$s', 'perforks-workflow-automations' ), $key, $user->user_login ) );
				},
			)
		);
	}
);
