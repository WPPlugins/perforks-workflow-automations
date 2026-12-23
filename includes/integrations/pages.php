<?php
/**
 * Pages and posts: duplicate, find and replace (also inside page-builder data), change many at once, images.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Meta keys that describe one post's own state and are never copied or searched: locks, old slugs, trash
 * bookkeeping, this plugin's data and caches that page builders rebuild from the real data.
 *
 * @param string $key Meta key.
 * @return bool
 */
function autoany_is_state_meta( $key ) {
	$key = strtolower( (string) $key );
	if ( 0 === strpos( $key, '_autoany' ) || 0 === strpos( $key, '_wp_trash_meta' ) ) {
		return true;
	}
	return in_array( $key, array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_wp_desired_post_slug', '_encloseme', '_pingme', '_elementor_css', '_elementor_element_cache', '_elementor_page_assets' ), true );
}

/**
 * Post types that are not content and cannot be duplicated or changed in bulk.
 *
 * @param string $type Post type.
 * @return bool
 */
function autoany_is_content_type( $type ) {
	$obj = get_post_type_object( (string) $type );
	// Only content that is edited on its own screen and shown on the site: never orders, form definitions or settings.
	if ( ! $obj || ! $obj->show_ui || ( empty( $obj->public ) && empty( $obj->publicly_queryable ) ) ) {
		return false;
	}
	return ! in_array( $obj->name, array( 'attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face', AutoAny_Recipes::POST_TYPE ), true );
}

/**
 * Add slashes to every string of a value, including properties of objects, because add_post_meta() removes
 * slashes from them too (wp_slash() leaves objects alone).
 *
 * @param mixed $value Value.
 * @return mixed
 */
function autoany_slash_deep( $value ) {
	if ( is_object( $value ) ) {
		$value = clone $value;
	}
	return map_deep(
		$value,
		function ( $v ) {
			return is_string( $v ) ? addslashes( $v ) : $v;
		}
	);
}

/**
 * Text as it may be placed anywhere in HTML: inside an element or inside an attribute value. Only the characters
 * that could open a tag or end an attribute are turned into entities; an ampersand is left as typed.
 *
 * @param string $text Text.
 * @return string
 */
function autoany_html_text( $text ) {
	return strtr(
		(string) $text,
		array(
			'<' => '&lt;',
			'>' => '&gt;',
			'"' => '&quot;',
			"'" => '&#039;',
		)
	);
}

/**
 * Replace text in a value: a string, a JSON text (as page builders such as Elementor store their layout), or an
 * array of those. Keys are never changed. A JSON text is decoded, changed and encoded again only when something
 * in it changed, so data without a match keeps its exact form.
 *
 * @param mixed  $value Value.
 * @param string $find  Text to find.
 * @param string $with  Replacement.
 * @param bool   $case  Case sensitive.
 * @param int    $count Replacements made (added to).
 * @param int    $depth Nesting depth.
 * @return mixed
 */
function autoany_replace_deep( $value, $find, $with, $case, &$count, $depth = 0 ) {
	if ( $depth > 40 ) {
		return $value;
	}
	if ( is_array( $value ) ) {
		foreach ( $value as $k => $v ) {
			$value[ $k ] = autoany_replace_deep( $v, $find, $with, $case, $count, $depth + 1 );
		}
		return $value;
	}
	if ( $value instanceof stdClass ) {
		$value = clone $value;
		foreach ( get_object_vars( $value ) as $k => $v ) {
			$value->$k = autoany_replace_deep( $v, $find, $with, $case, $count, $depth + 1 );
		}
		return $value;
	}
	if ( ! is_string( $value ) || '' === $value ) {
		return $value;
	}
	$first = $value[0];
	if ( '[' === $first || '{' === $first ) {
		// Decoded as objects, so {} and objects with numeric keys keep their shape when encoded again.
		$decoded = json_decode( $value );
		if ( is_array( $decoded ) || $decoded instanceof stdClass ) {
			$before  = $count;
			$changed = autoany_replace_deep( $decoded, $find, $with, $case, $count, $depth + 1 );
			return $count > $before ? wp_json_encode( $changed ) : $value;
		}
	}
	if ( is_serialized( $value ) ) {
		// Data serialized twice: change it inside and serialize it again, so the lengths stay right. Data with
		// objects is left alone (no classes are created from it).
		$decoded = @unserialize( trim( $value ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Same as maybe_unserialize(), without objects.
		if ( is_array( $decoded ) && false === strpos( $value, 'O:' ) ) {
			$before  = $count;
			$changed = autoany_replace_deep( $decoded, $find, $with, $case, $count, $depth + 1 );
			return $count > $before ? serialize( $changed ) : $value; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Stored back in the form it had.
		}
		return $value;
	}
	$n = 0;
	if ( $case ) {
		$out = str_replace( $find, $with, $value, $n );
	} else {
		// Unicode-aware, so "ψ" also finds "Ψ" (str_ireplace() only folds Latin letters).
		$out = preg_replace_callback(
			'/' . preg_quote( $find, '/' ) . '/iu',
			function () use ( $with ) {
				return $with;
			},
			$value,
			-1,
			$n
		);
		if ( null === $out ) { // Not valid UTF-8: fall back to a byte-wise search.
			$n   = 0;
			$out = str_ireplace( $find, $with, $value, $n );
		}
	}
	$count += $n;
	return $out;
}

/**
 * Write a post's fields with the same content filtering it had: a copy or a text replacement keeps markup that
 * only an administrator could have saved, because nothing in it comes from the trigger (replacement text is
 * escaped first). Filters are restored afterwards whatever happens.
 *
 * @param array $data   wp_insert_post() data (unslashed).
 * @param bool  $insert Insert (true) or update (false).
 * @return int|WP_Error Post id.
 */
function autoany_write_post_verbatim( array $data, $insert ) {
	$had = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
	if ( $had ) {
		kses_remove_filters();
	}
	try {
		return $insert ? wp_insert_post( wp_slash( $data ), true ) : wp_update_post( wp_slash( $data ), true );
	} finally {
		if ( $had ) {
			kses_init_filters();
		}
	}
}

/**
 * After a page builder's data changed: drop the cached CSS and element output so they are built again.
 *
 * @param int $post_id Post.
 */
function autoany_refresh_builder_cache( $post_id ) {
	delete_post_meta( $post_id, '_elementor_css' );
	delete_post_meta( $post_id, '_elementor_element_cache' );
	if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
		try {
			$css = new \Elementor\Core\Files\CSS\Post( $post_id );
			if ( method_exists( $css, 'delete' ) ) {
				$css->delete();
			}
		} catch ( Throwable $e ) {
			unset( $e ); // Elementor rebuilds the file on the next page view anyway.
		}
	}
	clean_post_cache( $post_id );
}

add_action(
	'autoany_register',
	function () {
		$g_content = __( 'Content', 'perforks-workflow-automations' );
		$statuses  = array(
			'draft'   => __( 'Draft', 'perforks-workflow-automations' ),
			'pending' => __( 'Pending review', 'perforks-workflow-automations' ),
			'private' => __( 'Private', 'perforks-workflow-automations' ),
			'publish' => __( 'Published', 'perforks-workflow-automations' ),
		);

		AutoAny_Registry::action(
			'core/duplicate_post',
			array(
				'label'  => __( 'Duplicate a post or page', 'perforks-workflow-automations' ),
				'group'  => $g_content,
				'fields' => array(
					'post_id'    => array(
						'type'     => 'int',
						'label'    => __( 'Post or page ID to copy', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'title'      => array(
						'type'  => 'text',
						'label' => __( 'Title of the copy (empty = original title + "(copy)")', 'perforks-workflow-automations' ),
					),
					'status'     => array(
						'type'    => 'select',
						'label'   => __( 'Status of the copy', 'perforks-workflow-automations' ),
						'default' => 'draft',
						'options' => $statuses,
					),
					'with_meta'  => array(
						'type'    => 'bool',
						'label'   => __( 'Copy custom fields and page-builder data (Elementor, Beaver Builder, Bricks, ACF…)', 'perforks-workflow-automations' ),
						'default' => true,
					),
					'with_terms' => array(
						'type'    => 'bool',
						'label'   => __( 'Copy categories, tags and other terms', 'perforks-workflow-automations' ),
						'default' => true,
					),
				),
				'run'    => function ( $args ) {
					$src = autoany_editable_post( $args['post_id'] );
					if ( is_wp_error( $src ) ) {
						return $src;
					}
					if ( ! autoany_is_content_type( $src->post_type ) ) {
						/* translators: %s: post type. */
						return new WP_Error( 'autoany_dup_type', sprintf( __( 'Items of the type "%s" cannot be duplicated.', 'perforks-workflow-automations' ), $src->post_type ) );
					}
					$type   = get_post_type_object( $src->post_type );
					$status = isset( $args['status'] ) ? (string) $args['status'] : 'draft';
					if ( 'draft' !== $status && 'publish' !== $src->post_status ) {
						// The id may come from trigger data: a draft or private post is only ever copied to a draft.
						return new WP_Error( 'autoany_dup_status', __( 'Only published content can be copied to a copy that is not a draft.', 'perforks-workflow-automations' ) );
					}
					if ( ! current_user_can( $type->cap->create_posts ) || ( 'publish' === $status && ! current_user_can( $type->cap->publish_posts ) ) ) {
						return new WP_Error( 'autoany_post_cap', __( 'The recipe owner may not create this kind of content.', 'perforks-workflow-automations' ) );
					}
					$title = '' !== trim( (string) $args['title'] ) ? wp_strip_all_tags( $args['title'] )
						/* translators: %s: name or title of the original. */
						: sprintf( __( '%s (copy)', 'perforks-workflow-automations' ), $src->post_title );
					$id    = autoany_write_post_verbatim(
						array(
							'post_type'      => $src->post_type,
							'post_title'     => $title,
							'post_content'   => $src->post_content,
							'post_excerpt'   => $src->post_excerpt,
							'post_status'    => $status,
							'post_author'    => get_current_user_id(),
							'post_parent'    => $src->post_parent,
							'menu_order'     => $src->menu_order,
							'comment_status' => $src->comment_status,
							'ping_status'    => $src->ping_status,
							'post_password'  => $src->post_password,
						),
						true
					);
					if ( is_wp_error( $id ) ) {
						return $id;
					}
					$meta = 0;
					if ( ! empty( $args['with_meta'] ) ) {
						foreach ( (array) get_post_meta( $src->ID ) as $key => $values ) {
							if ( autoany_is_state_meta( $key ) ) {
								continue;
							}
							foreach ( (array) $values as $value ) {
								add_post_meta( $id, $key, autoany_slash_deep( maybe_unserialize( $value ) ) );
								++$meta;
							}
						}
					}
					if ( ! empty( $args['with_terms'] ) ) {
						foreach ( get_object_taxonomies( $src->post_type, 'objects' ) as $tax ) {
							if ( ! current_user_can( $tax->cap->assign_terms ) ) {
								continue;
							}
							$terms = wp_get_object_terms( $src->ID, $tax->name, array( 'fields' => 'ids' ) );
							if ( ! is_wp_error( $terms ) && $terms ) {
								wp_set_object_terms( $id, array_map( 'intval', $terms ), $tax->name );
							}
						}
					}
					return array(
						/* translators: 1: id of the original, 2: id of the copy, 3: title. */
						'message' => sprintf( __( 'Copied #%1$d to #%2$d "%3$s"', 'perforks-workflow-automations' ), $src->ID, $id, get_the_title( $id ) ),
						'id'      => (int) $id,
						'url'     => get_permalink( $id ),
						'edit'    => get_edit_post_link( $id, 'raw' ),
						'fields'  => $meta,
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/replace_text',
			array(
				'label'  => __( 'Find and replace text in a post or page', 'perforks-workflow-automations' ),
				'group'  => $g_content,
				'fields' => array(
					'post_id' => array(
						'type'     => 'int',
						'label'    => __( 'Post or page ID', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'find'    => array(
						'type'     => 'text',
						'label'    => __( 'Find', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'replace' => array(
						'type'  => 'text',
						'label' => __( 'Replace with', 'perforks-workflow-automations' ),
						'help'  => __( 'Plain text. It is placed exactly where the text was found, so it also works inside page builders such as Elementor.', 'perforks-workflow-automations' ),
					),
					'where'   => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Where', 'perforks-workflow-automations' ),
						'default' => 'all',
						'options' => array(
							'all'     => __( 'Everywhere: title, content, excerpt, page-builder data and custom fields', 'perforks-workflow-automations' ),
							'content' => __( 'Content only', 'perforks-workflow-automations' ),
							'title'   => __( 'Title only', 'perforks-workflow-automations' ),
						),
					),
					'case'    => array(
						'type'    => 'bool',
						'label'   => __( 'Match upper and lower case exactly', 'perforks-workflow-automations' ),
						'default' => true,
					),
				),
				'run'    => function ( $args ) {
					$post = autoany_editable_post( $args['post_id'] );
					if ( is_wp_error( $post ) ) {
						return $post;
					}
					if ( ! autoany_is_content_type( $post->post_type ) ) {
						/* translators: %s: post type. */
						return new WP_Error( 'autoany_replace_type', sprintf( __( 'Text in items of the type "%s" cannot be replaced.', 'perforks-workflow-automations' ), $post->post_type ) );
					}
					$find = (string) $args['find'];
					if ( function_exists( 'mb_strlen' ) ? mb_strlen( $find ) < 2 : strlen( $find ) < 2 ) {
						return new WP_Error( 'autoany_replace_short', __( 'The text to find must be at least 2 characters long.', 'perforks-workflow-automations' ) );
					}
					// Escaped for any place in HTML, and never a javascript: (or other unsafe) link, even written as entities.
					$with   = wp_kses_bad_protocol( autoany_html_text( isset( $args['replace'] ) ? $args['replace'] : '' ), wp_allowed_protocols() );
					$case   = ! empty( $args['case'] );
					$where  = isset( $args['where'] ) ? $args['where'] : 'all';
					$count  = 0;
					$places = array();
					$data   = array( 'ID' => $post->ID );
					$fields = 'title' === $where ? array( 'post_title' ) : ( 'content' === $where ? array( 'post_content' ) : array( 'post_title', 'post_content', 'post_excerpt' ) );
					foreach ( $fields as $field ) {
						$before = $count;
						$value  = autoany_replace_deep( (string) $post->$field, $find, $with, $case, $count );
						if ( $count > $before ) {
							$data[ $field ] = $value;
							$places[]       = $field;
						}
					}
					if ( count( $data ) > 1 ) {
						$result = autoany_write_post_verbatim( $data, false );
						if ( is_wp_error( $result ) ) {
							return $result;
						}
					}
					$builder = false;
					if ( 'all' === $where ) {
						foreach ( (array) get_post_meta( $post->ID ) as $key => $values ) {
							if ( autoany_is_state_meta( $key ) || autoany_is_blocked_post_meta( $key ) || '_thumbnail_id' === $key ) {
								continue;
							}
							$before = $count;
							$new    = array();
							foreach ( (array) $values as $raw ) {
								$new[] = autoany_replace_deep( maybe_unserialize( $raw ), $find, $with, $case, $count );
							}
							if ( $count === $before ) {
								continue;
							}
							delete_post_meta( $post->ID, $key );
							foreach ( $new as $value ) {
								add_post_meta( $post->ID, $key, autoany_slash_deep( $value ) );
							}
							$places[] = $key;
							$builder  = true;
						}
					}
					if ( $builder ) {
						autoany_refresh_builder_cache( $post->ID );
					}
					if ( ! $count ) {
						/* translators: 1: text, 2: post id. */
						return array( 'message' => sprintf( __( '"%1$s" was not found in #%2$d; nothing changed.', 'perforks-workflow-automations' ), $find, $post->ID ), 'count' => 0 );
					}
					return array(
						/* translators: 1: number of replacements, 2: post id, 3: list of places. */
						'message' => sprintf( _n( 'Replaced %1$d time in #%2$d (%3$s)', 'Replaced %1$d times in #%2$d (%3$s)', $count, 'perforks-workflow-automations' ), $count, $post->ID, implode( ', ', $places ) ),
						'count'   => $count,
						'id'      => $post->ID,
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/bulk_posts',
			array(
				'label'     => __( 'Change many posts or pages at once', 'perforks-workflow-automations' ),
				'group'     => $g_content,
				'dangerous' => true,
				'fields'    => array(
					'post_type'  => array(
						'tokens'  => false,
						'type'    => 'text',
						'label'   => __( 'Post type', 'perforks-workflow-automations' ),
						'default' => 'post',
						'suggest' => 'post_types',
					),
					'from'       => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Which ones: status now', 'perforks-workflow-automations' ),
						'default' => 'publish',
						'options' => array(
							'publish' => __( 'Published', 'perforks-workflow-automations' ),
							'draft'   => __( 'Draft', 'perforks-workflow-automations' ),
							'pending' => __( 'Pending review', 'perforks-workflow-automations' ),
							'private' => __( 'Private', 'perforks-workflow-automations' ),
							'future'  => __( 'Scheduled', 'perforks-workflow-automations' ),
							'trash'   => __( 'Trash', 'perforks-workflow-automations' ),
						),
					),
					'older_than' => array(
						'tokens'  => false,
						'type'    => 'int',
						'label'   => __( 'Only older than (days; 0 = any age)', 'perforks-workflow-automations' ),
						'default' => 0,
					),
					'category'   => array(
						'tokens' => false,
						'type'   => 'text',
						'label'  => __( 'Only in these categories (names, comma separated; empty = all)', 'perforks-workflow-automations' ),
					),
					'search'     => array(
						'tokens' => false,
						'type'   => 'text',
						'label'  => __( 'Only when the title or content contains (empty = all)', 'perforks-workflow-automations' ),
					),
					'limit'      => array(
						'tokens'  => false,
						'type'    => 'int',
						'label'   => __( 'At most this many per run (1–200)', 'perforks-workflow-automations' ),
						'default' => 20,
					),
					'change'     => array(
						'tokens'   => false,
						'type'     => 'select',
						'label'    => __( 'Change them to', 'perforks-workflow-automations' ),
						'default'  => 'draft',
						'options'  => array(
							'draft'   => __( 'Draft', 'perforks-workflow-automations' ),
							'pending' => __( 'Pending review', 'perforks-workflow-automations' ),
							'private' => __( 'Private', 'perforks-workflow-automations' ),
							'publish' => __( 'Published', 'perforks-workflow-automations' ),
							'trash'   => __( 'Move to the trash', 'perforks-workflow-automations' ),
							'delete'  => __( 'Delete permanently (only items already in the trash)', 'perforks-workflow-automations' ),
						),
						'required' => true,
					),
				),
				'run'       => function ( $args ) {
					$type = get_post_type_object( (string) $args['post_type'] );
					if ( ! $type || ! autoany_is_content_type( $type->name ) ) {
						/* translators: %s: post type. */
						return new WP_Error( 'autoany_post_type', sprintf( __( 'Post type "%s" does not exist.', 'perforks-workflow-automations' ), $args['post_type'] ) );
					}
					$change = (string) $args['change'];
					if ( 'delete' === $change && 'trash' !== $args['from'] ) {
						return new WP_Error( 'autoany_bulk_delete', __( 'Only items that are already in the trash can be deleted permanently. Choose "Trash" under "Which ones".', 'perforks-workflow-automations' ) );
					}
					if ( $change === $args['from'] ) {
						return array( 'message' => __( 'Nothing to change.', 'perforks-workflow-automations' ) );
					}
					$query = array(
						'post_type'        => $type->name,
						'post_status'      => (string) $args['from'],
						'posts_per_page'   => max( 1, min( 200, (int) $args['limit'] ) ),
						'fields'           => 'ids',
						'orderby'          => 'date',
						'order'            => 'ASC',
						'no_found_rows'    => true,
					);
					if ( (int) $args['older_than'] > 0 ) {
						$query['date_query'] = array( array( 'before' => wp_date( 'Y-m-d H:i:s', time() - (int) $args['older_than'] * DAY_IN_SECONDS ) ) ); // post_date: drafts have no GMT date yet.
					}
					if ( '' !== trim( (string) $args['category'] ) ) {
						$ids = array();
						foreach ( autoany_csv( $args['category'] ) as $name ) {
							$term = get_term_by( 'name', $name, 'category' );
							if ( $term ) {
								$ids[] = (int) $term->term_id;
							}
						}
						if ( ! $ids ) {
							return array( 'message' => __( 'None of these categories exists; nothing changed.', 'perforks-workflow-automations' ), 'count' => 0 );
						}
						$query['category__in'] = $ids;
					}
					if ( '' !== trim( (string) $args['search'] ) ) {
						$query['s'] = (string) $args['search'];
					}
					$done    = 0;
					$skipped = 0;
					foreach ( get_posts( $query ) as $id ) {
						$id = (int) $id;
						if ( in_array( $change, array( 'trash', 'delete' ), true ) ) {
							$ok = current_user_can( 'delete_post', $id ) && ( 'trash' === $change ? wp_trash_post( $id ) : wp_delete_post( $id, true ) );
						} else {
							$ok = current_user_can( 'edit_post', $id ) && ( 'publish' !== $change || current_user_can( 'publish_post', $id ) )
								&& ! is_wp_error( wp_update_post( array( 'ID' => $id, 'post_status' => $change ), true ) );
						}
						if ( $ok ) {
							++$done;
						} else {
							++$skipped;
						}
					}
					return array(
						/* translators: 1: number changed, 2: number skipped. */
						'message' => sprintf( __( 'Changed %1$d, skipped %2$d (no permission or an error).', 'perforks-workflow-automations' ), $done, $skipped ),
						'count'   => $done,
					);
				},
			)
		);

		AutoAny_Registry::action(
			'core/media_from_url',
			array(
				'label'  => __( 'Add an image from a web address to the media library', 'perforks-workflow-automations' ),
				'group'  => $g_content,
				'fields' => array(
					'url'      => array(
						'type'     => 'text', // Not "url": a token here is a whole address, checked below, not a part of one.
						'label'    => __( 'Image address (https://…)', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'title'    => array(
						'type'  => 'text',
						'label' => __( 'Title (empty = file name)', 'perforks-workflow-automations' ),
					),
					'alt'      => array(
						'type'  => 'text',
						'label' => __( 'Alternative text', 'perforks-workflow-automations' ),
					),
					'post_id'  => array(
						'type'  => 'int',
						'label' => __( 'Attach to post or page ID (0 = none)', 'perforks-workflow-automations' ),
					),
					'featured' => array(
						'type'  => 'bool',
						'label' => __( 'Make it the featured image of that post', 'perforks-workflow-automations' ),
					),
				),
				'run'    => function ( $args ) {
					if ( ! current_user_can( 'upload_files' ) ) {
						return new WP_Error( 'autoany_upload_cap', __( 'The recipe owner may not upload files.', 'perforks-workflow-automations' ) );
					}
					$post_id = (int) $args['post_id'];
					if ( $post_id > 0 ) {
						$post = autoany_editable_post( $post_id );
						if ( is_wp_error( $post ) ) {
							return $post;
						}
					}
					require_once ABSPATH . 'wp-admin/includes/media.php';
					require_once ABSPATH . 'wp-admin/includes/file.php';
					require_once ABSPATH . 'wp-admin/includes/image.php';
					$url = esc_url_raw( trim( (string) $args['url'] ), array( 'http', 'https' ) );
					if ( '' === $url || ! wp_http_validate_url( $url ) ) {
						return new WP_Error( 'autoany_media_url', __( 'The image address must be a public http(s) address.', 'perforks-workflow-automations' ) );
					}
					// Images only (core checks the extension), downloaded with WordPress' safe HTTP functions.
					$id = media_sideload_image( $url, max( 0, $post_id ), '' !== (string) $args['title'] ? wp_strip_all_tags( $args['title'] ) : null, 'id' );
					if ( is_wp_error( $id ) ) {
						return $id;
					}
					if ( '' !== (string) $args['alt'] ) {
						update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( $args['alt'] ) ) );
					}
					$featured = $post_id > 0 && ! empty( $args['featured'] ) && autoany_set_featured( $post_id, $id );
					return array(
						/* translators: %d: attachment id. */
						'message' => sprintf( __( 'Added image #%d to the media library', 'perforks-workflow-automations' ), $id ) . ( $featured ? ' ' . __( '(set as featured image)', 'perforks-workflow-automations' ) : '' ),
						'id'      => (int) $id,
						'url'     => wp_get_attachment_url( $id ),
					);
				},
			)
		);
	}
);
