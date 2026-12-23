<?php
/**
 * BuddyPress: activated members, activity updates, group joins; post an update, add a member to a group.
 * bbPress: new topics and replies; create a topic.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plain data about a BuddyPress member: the WordPress user plus the profile link.
 *
 * @param int $user_id User id.
 * @return array
 */
function autoany_bp_member( $user_id ) {
	$out = autoany_user_context( (int) $user_id );
	if ( $out ) {
		if ( function_exists( 'bp_members_get_user_url' ) ) {
			$out['profile_url'] = (string) bp_members_get_user_url( (int) $user_id );
		} elseif ( function_exists( 'bp_core_get_user_domain' ) ) {
			$out['profile_url'] = (string) bp_core_get_user_domain( (int) $user_id );
		}
	}
	return $out;
}

/**
 * Plain data about a BuddyPress group.
 *
 * @param int $group_id Group id.
 * @return array
 */
function autoany_bp_group( $group_id ) {
	$group = (int) $group_id > 0 && function_exists( 'groups_get_group' ) ? groups_get_group( (int) $group_id ) : null;
	if ( ! $group || empty( $group->id ) ) {
		return array( 'id' => (int) $group_id );
	}
	$url = '';
	if ( function_exists( 'bp_get_group_url' ) ) {
		$url = bp_get_group_url( $group );
	} elseif ( function_exists( 'bp_get_group_permalink' ) ) {
		$url = bp_get_group_permalink( $group );
	}
	return array(
		'id'     => (int) $group->id,
		'name'   => (string) $group->name,
		'status' => (string) $group->status,
		'url'    => (string) $url,
	);
}

/**
 * Plain data about a bbPress forum, topic or reply post.
 *
 * @param int    $id   Post id.
 * @param string $kind forum|topic|reply.
 * @return array
 */
function autoany_bbp_item( $id, $kind ) {
	$post = (int) $id > 0 ? get_post( (int) $id ) : null;
	if ( ! $post ) {
		return array( 'id' => (int) $id );
	}
	$out = array(
		'id'     => (int) $post->ID,
		'title'  => get_the_title( $post ),
		'status' => $post->post_status,
	);
	if ( 'forum' === $kind ) {
		$out['url'] = function_exists( 'bbp_get_forum_permalink' ) ? bbp_get_forum_permalink( $post->ID ) : get_permalink( $post );
	} elseif ( 'topic' === $kind ) {
		$out['url'] = function_exists( 'bbp_get_topic_permalink' ) ? bbp_get_topic_permalink( $post->ID ) : get_permalink( $post );
	} else {
		$out['url'] = function_exists( 'bbp_get_reply_url' ) ? bbp_get_reply_url( $post->ID ) : get_permalink( $post );
	}
	if ( 'forum' !== $kind ) {
		$out['content'] = wp_strip_all_tags( $post->post_content );
	}
	$out['url'] = (string) $out['url'];
	return $out;
}

add_action(
	'autoany_register',
	function () {

		/* ---------- BuddyPress ---------- */

		$g_bp     = 'BuddyPress';
		$r_bp     = function () {
			return function_exists( 'buddypress' ) && function_exists( 'bp_is_active' );
		};
		$r_bp_act = function () {
			return function_exists( 'bp_is_active' ) && bp_is_active( 'activity' ) && function_exists( 'bp_activity_post_update' );
		};
		$r_bp_grp = function () {
			return function_exists( 'bp_is_active' ) && bp_is_active( 'groups' ) && function_exists( 'groups_join_group' );
		};
		$m_tokens = array( 'trigger.member.display_name', 'trigger.member.email', 'trigger.member.profile_url', 'trigger.user_id' );

		AutoAny_Registry::trigger(
			'buddypress/member_activated',
			array(
				'label'          => __( 'BuddyPress: member activated their account', 'perforks-workflow-automations' ),
				'group'          => $g_bp,
				'hook'           => 'bp_core_activated_user',
				'requires'       => $r_bp,
				'requires_label' => 'BuddyPress',
				'context'        => function ( $hook_args ) {
					$user_id = (int) $hook_args[0]; // The activation key and the sign-up data (with the password) stay out.
					if ( $user_id <= 0 ) {
						return false;
					}
					return array(
						'user_id' => $user_id,
						'member'  => autoany_bp_member( $user_id ),
					);
				},
				'tokens'         => $m_tokens,
			)
		);

		AutoAny_Registry::trigger(
			'buddypress/activity_update',
			array(
				'label'          => __( 'BuddyPress: member posted a profile (site-wide) activity update', 'perforks-workflow-automations' ),
				'group'          => $g_bp,
				'hook'           => 'bp_activity_posted_update',
				'accepted_args'  => 3,
				'requires'       => $r_bp_act,
				'requires_label' => __( 'BuddyPress (Activity Streams component)', 'perforks-workflow-automations' ),
				'context'        => function ( $hook_args ) {
					list( $content, $user_id, $activity_id ) = array_pad( $hook_args, 3, 0 );
					return array(
						'user_id'  => (int) $user_id,
						'member'   => autoany_bp_member( $user_id ),
						'activity' => array(
							'id'      => (int) $activity_id,
							'content' => wp_strip_all_tags( (string) $content ),
							'url'     => function_exists( 'bp_activity_get_permalink' ) && (int) $activity_id > 0 ? (string) bp_activity_get_permalink( (int) $activity_id ) : '',
						),
					);
				},
				'tokens'         => array_merge( array( 'trigger.activity.content', 'trigger.activity.url', 'trigger.activity.id' ), $m_tokens ),
			)
		);

		AutoAny_Registry::trigger(
			'buddypress/group_update',
			array(
				'label'          => __( 'BuddyPress: member posted an update in a group', 'perforks-workflow-automations' ),
				'group'          => $g_bp,
				'hook'           => 'bp_groups_posted_update',
				'accepted_args'  => 4,
				'requires'       => function () use ( $r_bp_act, $r_bp_grp ) {
					return $r_bp_act() && $r_bp_grp();
				},
				'requires_label' => __( 'BuddyPress (Activity Streams and User Groups components)', 'perforks-workflow-automations' ),
				'fields'         => array(
					'group_id' => array(
						'type'  => 'int',
						'label' => __( 'Only for this group ID (0 = any group)', 'perforks-workflow-automations' ),
					),
				),
				'context'        => function ( $hook_args, $args ) {
					list( $content, $user_id, $group_id, $activity_id ) = array_pad( $hook_args, 4, 0 );
					if ( ! empty( $args['group_id'] ) && (int) $args['group_id'] !== (int) $group_id ) {
						return false;
					}
					return array(
						'user_id'  => (int) $user_id,
						'group_id' => (int) $group_id,
						'member'   => autoany_bp_member( $user_id ),
						'group'    => autoany_bp_group( $group_id ),
						'activity' => array(
							'id'      => (int) $activity_id,
							'content' => wp_strip_all_tags( (string) $content ),
							'url'     => function_exists( 'bp_activity_get_permalink' ) && (int) $activity_id > 0 ? (string) bp_activity_get_permalink( (int) $activity_id ) : '',
						),
					);
				},
				'tokens'         => array_merge( array( 'trigger.activity.content', 'trigger.activity.url', 'trigger.group.name' ), $m_tokens ),
			)
		);

		$join_hooks = array(
			'join'    => 'groups_join_group',
			'invite'  => 'groups_accept_invite',
			'request' => 'groups_membership_accepted',
		);

		AutoAny_Registry::trigger(
			'buddypress/joined_group',
			array(
				'label'          => __( 'BuddyPress: member joined a group', 'perforks-workflow-automations' ),
				'group'          => $g_bp,
				'hook'           => function ( $args ) use ( $join_hooks ) {
					$how = isset( $args['how'] ) && isset( $join_hooks[ $args['how'] ] ) ? $args['how'] : 'join';
					return $join_hooks[ $how ];
				},
				'accepted_args'  => 2,
				'requires'       => $r_bp_grp,
				'requires_label' => __( 'BuddyPress (User Groups component)', 'perforks-workflow-automations' ),
				'fields'         => array(
					'how'      => array(
						'type'    => 'select',
						'label'   => __( 'How the member joined', 'perforks-workflow-automations' ),
						'default' => 'join',
						'options' => array(
							'join'    => __( 'Joined a public group (or was added by a step)', 'perforks-workflow-automations' ),
							'invite'  => __( 'Accepted an invitation (private and hidden groups)', 'perforks-workflow-automations' ),
							'request' => __( 'Membership request accepted (private groups)', 'perforks-workflow-automations' ),
						),
					),
					'group_id' => array(
						'type'  => 'int',
						'label' => __( 'Only for this group ID (0 = any group)', 'perforks-workflow-automations' ),
					),
				),
				'context'        => function ( $hook_args, $args ) {
					list( $first, $second ) = array_pad( $hook_args, 2, 0 );
					// groups_join_group passes ( group, user ); the invitation and request hooks pass ( user, group ).
					$joined   = empty( $args['how'] ) || 'join' === $args['how'];
					$group_id = $joined ? $first : $second;
					$user_id  = $joined ? $second : $first;
					if ( ! empty( $args['group_id'] ) && (int) $args['group_id'] !== (int) $group_id ) {
						return false;
					}
					return array(
						'user_id'  => (int) $user_id,
						'group_id' => (int) $group_id,
						'member'   => autoany_bp_member( $user_id ),
						'group'    => autoany_bp_group( $group_id ),
					);
				},
				'tokens'         => array_merge( array( 'trigger.group.name', 'trigger.group.url', 'trigger.group_id' ), $m_tokens ),
			)
		);

		AutoAny_Registry::action(
			'buddypress/post_update',
			array(
				'label'          => __( 'BuddyPress: post an activity update', 'perforks-workflow-automations' ),
				'group'          => $g_bp,
				'requires'       => $r_bp_act,
				'requires_label' => __( 'BuddyPress (Activity Streams component)', 'perforks-workflow-automations' ),
				'fields'         => array(
					'content' => array(
						'type'     => 'textarea',
						'label'    => __( 'Text', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'user_id' => array(
						'tokens' => false,
						'type'   => 'int',
						'label'  => __( 'Post as user ID (0 = the recipe owner)', 'perforks-workflow-automations' ),
						'help'   => __( 'Posting in the name of another member needs the BuddyPress moderator right.', 'perforks-workflow-automations' ),
					),
				),
				'run'            => function ( $args ) {
					$user_id = (int) $args['user_id'] > 0 ? (int) $args['user_id'] : get_current_user_id();
					if ( ! $user_id || ! get_userdata( $user_id ) || ( is_multisite() && ! is_user_member_of_blog( $user_id ) ) ) {
						/* translators: %d: user id. */
						return new WP_Error( 'autoany_user_missing', sprintf( __( 'User %d does not exist.', 'perforks-workflow-automations' ), $user_id ) );
					}
					if ( get_current_user_id() !== $user_id ? ! current_user_can( 'bp_moderate' ) : ! current_user_can( 'read' ) ) {
						return new WP_Error( 'autoany_bp_cap', __( 'The recipe owner may not post activity updates for this member.', 'perforks-workflow-automations' ) );
					}
					if ( '' === trim( (string) $args['content'] ) ) {
						return new WP_Error( 'autoany_bp_empty', __( 'The activity update is empty.', 'perforks-workflow-automations' ) );
					}
					// BuddyPress files the "latest update" under the logged-in member, whoever it was posted for (and
					// under nobody when a recipe runs from the queue): keep that member's own and file it for the poster.
					$owner = (int) bp_loggedin_user_id();
					$keep  = $owner && $owner !== $user_id ? bp_get_user_meta( $owner, 'bp_latest_update', true ) : null;
					// BuddyPress filters the text itself (bp_activity_filter_kses) before it saves it.
					$id = bp_activity_post_update(
						array(
							'content' => (string) $args['content'],
							'user_id' => $user_id,
						)
					);
					if ( null !== $keep ) {
						if ( $keep ) {
							bp_update_user_meta( $owner, 'bp_latest_update', $keep );
						} else {
							bp_delete_user_meta( $owner, 'bp_latest_update' );
						}
					}
					if ( $id && ! is_wp_error( $id ) && class_exists( 'BP_Activity_Activity' ) ) {
						$saved = new BP_Activity_Activity( (int) $id );
						bp_update_user_meta(
							$user_id,
							'bp_latest_update',
							array(
								'id'      => (int) $id,
								'content' => apply_filters( 'bp_activity_latest_update_content', (string) $args['content'], (string) $saved->content ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- BuddyPress's own filter, applied as bp_activity_post_update() does.
							)
						);
					}
					if ( is_wp_error( $id ) ) {
						return $id;
					}
					if ( ! $id ) {
						return new WP_Error( 'autoany_bp_post', __( 'BuddyPress did not save the activity update (is the member marked as a spammer?).', 'perforks-workflow-automations' ) );
					}
					return array(
						'message' => __( 'Activity update posted', 'perforks-workflow-automations' ),
						'id'      => (int) $id,
						'url'     => function_exists( 'bp_activity_get_permalink' ) ? (string) bp_activity_get_permalink( (int) $id ) : '',
					);
				},
			)
		);

		AutoAny_Registry::action(
			'buddypress/add_to_group',
			array(
				'label'          => __( 'BuddyPress: add a member to a group', 'perforks-workflow-automations' ),
				'group'          => $g_bp,
				'requires'       => $r_bp_grp,
				'requires_label' => __( 'BuddyPress (User Groups component)', 'perforks-workflow-automations' ),
				'dangerous'      => true,
				'fields'         => array(
					'group_id' => array(
						'tokens'   => false,
						'type'     => 'int',
						'label'    => __( 'Group ID (Groups in the dashboard)', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'user_id'  => array(
						'type'     => 'int',
						'label'    => __( 'User ID of the member (e.g. {{trigger.user_id}})', 'perforks-workflow-automations' ),
						'required' => true,
					),
				),
				'run'            => function ( $args ) {
					$group = (int) $args['group_id'] > 0 ? groups_get_group( (int) $args['group_id'] ) : null;
					if ( ! $group || empty( $group->id ) ) {
						/* translators: %d: group id. */
						return new WP_Error( 'autoany_bp_group', sprintf( __( 'Group %d does not exist.', 'perforks-workflow-automations' ), (int) $args['group_id'] ) );
					}
					// Group admins can only invite; adding a member directly is for site moderators, as in BuddyPress.
					if ( ! current_user_can( 'bp_moderate' ) ) {
						return new WP_Error( 'autoany_bp_cap', __( 'The recipe owner may not manage the members of this group.', 'perforks-workflow-automations' ) );
					}
					$user = (int) $args['user_id'] > 0 ? get_userdata( (int) $args['user_id'] ) : false;
					if ( ! $user || ( is_multisite() && ! is_user_member_of_blog( $user->ID ) ) ) { // On a network, only members of this site.
						/* translators: %s: user id. */
						return new WP_Error( 'autoany_user_missing', sprintf( __( 'User %s does not exist.', 'perforks-workflow-automations' ), (string) $args['user_id'] ) );
					}
					if ( function_exists( 'groups_is_user_banned' ) && groups_is_user_banned( $user->ID, $group->id ) ) {
						/* translators: 1: user name, 2: group name. */
						return new WP_Error( 'autoany_bp_banned', sprintf( __( '%1$s is banned from %2$s.', 'perforks-workflow-automations' ), $user->display_name, $group->name ) );
					}
					if ( groups_is_user_member( $user->ID, $group->id ) ) {
						return array(
							/* translators: 1: user name, 2: group name. */
							'message' => sprintf( __( '%1$s was already a member of %2$s', 'perforks-workflow-automations' ), $user->display_name, $group->name ),
						);
					}
					if ( ! groups_join_group( $group->id, $user->ID ) ) {
						return new WP_Error( 'autoany_bp_join', __( 'BuddyPress did not add the member to the group.', 'perforks-workflow-automations' ) );
					}
					return array(
						/* translators: 1: user name, 2: group name. */
						'message' => sprintf( __( '%1$s added to %2$s', 'perforks-workflow-automations' ), $user->display_name, $group->name ),
					);
				},
			)
		);

		/* ---------- bbPress ---------- */

		$g_bbp  = 'bbPress';
		$r_bbp  = function () {
			return function_exists( 'bbpress' ) && function_exists( 'bbp_insert_topic' );
		};
		$author = function ( $post_id, $kind ) {
			$post_id = (int) $post_id;
			if ( 'reply' === $kind ) {
				return array(
					'id'    => function_exists( 'bbp_get_reply_author_id' ) ? (int) bbp_get_reply_author_id( $post_id ) : 0,
					'name'  => function_exists( 'bbp_get_reply_author_display_name' ) ? (string) bbp_get_reply_author_display_name( $post_id ) : '',
					'email' => function_exists( 'bbp_get_reply_author_email' ) ? (string) bbp_get_reply_author_email( $post_id ) : '',
				);
			}
			return array(
				'id'    => function_exists( 'bbp_get_topic_author_id' ) ? (int) bbp_get_topic_author_id( $post_id ) : 0,
				'name'  => function_exists( 'bbp_get_topic_author_display_name' ) ? (string) bbp_get_topic_author_display_name( $post_id ) : '',
				'email' => function_exists( 'bbp_get_topic_author_email' ) ? (string) bbp_get_topic_author_email( $post_id ) : '',
			);
		};
		$forum  = array(
			'forum_id' => array(
				'type'  => 'int',
				'label' => __( 'Only in this forum ID (0 = any forum)', 'perforks-workflow-automations' ),
			),
		);
		$spam   = function ( $post_id ) {
			$status = get_post_status( (int) $post_id );
			return ! $status || ( function_exists( 'bbp_get_spam_status_id' ) && bbp_get_spam_status_id() === $status );
		};

		AutoAny_Registry::trigger(
			'bbpress/new_topic',
			array(
				'label'          => __( 'bbPress: new topic', 'perforks-workflow-automations' ),
				'group'          => $g_bbp,
				'hook'           => 'bbp_new_topic',
				'accepted_args'  => 2,
				'requires'       => $r_bbp,
				'requires_label' => 'bbPress',
				'fields'         => $forum,
				'context'        => function ( $hook_args, $args ) use ( $author, $spam ) {
					list( $topic_id, $forum_id ) = array_pad( $hook_args, 2, 0 );
					if ( $spam( $topic_id ) || ( ! empty( $args['forum_id'] ) && (int) $args['forum_id'] !== (int) $forum_id ) ) {
						return false;
					}
					return array(
						'topic'  => autoany_bbp_item( $topic_id, 'topic' ),
						'forum'  => autoany_bbp_item( $forum_id, 'forum' ),
						'author' => $author( $topic_id, 'topic' ),
					);
				},
				'tokens'         => array( 'trigger.topic.title', 'trigger.topic.content', 'trigger.topic.url', 'trigger.topic.status', 'trigger.forum.title', 'trigger.author.name', 'trigger.author.email' ),
			)
		);

		AutoAny_Registry::trigger(
			'bbpress/new_reply',
			array(
				'label'          => __( 'bbPress: new reply', 'perforks-workflow-automations' ),
				'group'          => $g_bbp,
				'hook'           => 'bbp_new_reply',
				'accepted_args'  => 3,
				'requires'       => $r_bbp,
				'requires_label' => 'bbPress',
				'fields'         => $forum,
				'context'        => function ( $hook_args, $args ) use ( $author, $spam ) {
					list( $reply_id, $topic_id, $forum_id ) = array_pad( $hook_args, 3, 0 );
					if ( $spam( $reply_id ) || ( ! empty( $args['forum_id'] ) && (int) $args['forum_id'] !== (int) $forum_id ) ) {
						return false;
					}
					$topic = autoany_bbp_item( $topic_id, 'topic' );
					unset( $topic['content'] );
					return array(
						'reply'  => autoany_bbp_item( $reply_id, 'reply' ),
						'topic'  => $topic,
						'forum'  => autoany_bbp_item( $forum_id, 'forum' ),
						'author' => $author( $reply_id, 'reply' ),
					);
				},
				'tokens'         => array( 'trigger.reply.content', 'trigger.reply.url', 'trigger.topic.title', 'trigger.forum.title', 'trigger.author.name', 'trigger.author.email' ),
			)
		);

		AutoAny_Registry::action(
			'bbpress/create_topic',
			array(
				'label'          => __( 'bbPress: create a topic', 'perforks-workflow-automations' ),
				'group'          => $g_bbp,
				'requires'       => $r_bbp,
				'requires_label' => 'bbPress',
				'fields'         => array(
					'forum_id' => array(
						'tokens'   => false,
						'type'     => 'int',
						'label'    => __( 'Forum ID (Forums in the dashboard)', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'title'    => array(
						'type'     => 'text',
						'label'    => __( 'Title', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'content'  => array(
						'type'     => 'html',
						'label'    => __( 'Text', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'status'   => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Status', 'perforks-workflow-automations' ),
						'default' => 'publish',
						'options' => array(
							'publish' => __( 'Published', 'perforks-workflow-automations' ),
							'pending' => __( 'Pending review', 'perforks-workflow-automations' ),
						),
					),
				),
				'run'            => function ( $args ) {
					$forum_id = (int) $args['forum_id'];
					$forum    = $forum_id > 0 ? get_post( $forum_id ) : null;
					if ( ! $forum || bbp_get_forum_post_type() !== $forum->post_type ) {
						/* translators: %d: forum id. */
						return new WP_Error( 'autoany_bbp_forum', sprintf( __( 'Forum %d does not exist.', 'perforks-workflow-automations' ), $forum_id ) );
					}
					// The same checks as bbPress's own "new topic" form.
					if ( ! current_user_can( 'publish_topics' ) || ( bbp_is_forum_closed( $forum_id ) && ! current_user_can( 'edit_forum', $forum_id ) ) || ( ( bbp_is_forum_private( $forum_id ) || bbp_is_forum_hidden( $forum_id ) ) && ! current_user_can( 'read_forum', $forum_id ) ) ) {
						return new WP_Error( 'autoany_bbp_cap', __( 'The recipe owner may not create topics in this forum.', 'perforks-workflow-automations' ) );
					}
					if ( bbp_is_forum_category( $forum_id ) ) {
						return new WP_Error( 'autoany_bbp_category', __( 'This forum is a category: topics go into the forums inside it.', 'perforks-workflow-automations' ) );
					}
					// Forums keep paragraphs as line breaks (bbPress adds the <p> when it shows a topic) and would
					// print a typed <p> as text.
					$text = preg_replace( '#<br\s*/?>#i', "\n", (string) $args['content'] );
					$text = preg_replace( '#<p(?:\s[^>]*)?>#i', '', preg_replace( '#</p>\s*#i', "\n\n", $text ) );
					// bbPress's own filters for new topics (markup allowed in forums, balanced tags). Like the form's
					// data they work on slashed text, and wp_insert_post() unslashes it again.
					$title   = apply_filters( 'bbp_new_topic_pre_title', wp_slash( trim( (string) $args['title'] ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- bbPress's own filter, applied as its form does.
					$content = apply_filters( 'bbp_new_topic_pre_content', wp_slash( trim( $text ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- bbPress's own filter, applied as its form does.
					if ( '' === trim( wp_unslash( (string) $title ) ) || '' === trim( wp_strip_all_tags( wp_unslash( (string) $content ) ) ) ) {
						return new WP_Error( 'autoany_bbp_empty', __( 'The topic needs a title and a text.', 'perforks-workflow-automations' ) );
					}
					$status   = 'pending' === $args['status'] && function_exists( 'bbp_get_pending_status_id' ) ? bbp_get_pending_status_id() : bbp_get_public_status_id();
					$topic_id = bbp_insert_topic(
						array(
							'post_parent'  => $forum_id,
							'post_title'   => $title,
							'post_content' => $content,
							'post_status'  => $status,
							'post_author'  => get_current_user_id(),
						),
						array( 'forum_id' => $forum_id )
					);
					if ( ! $topic_id ) {
						return new WP_Error( 'autoany_bbp_create', __( 'bbPress did not create the topic.', 'perforks-workflow-automations' ) );
					}
					return array(
						/* translators: %s: topic title. */
						'message' => sprintf( __( 'Topic "%s" created', 'perforks-workflow-automations' ), get_the_title( $topic_id ) ),
						'id'      => (int) $topic_id,
						'url'     => (string) bbp_get_topic_permalink( $topic_id ),
					);
				},
			)
		);
	}
);
