<?php
/**
 * SEO plugins: set a post's SEO title, meta description, focus keyword, robots index setting and canonical URL in
 * Yoast SEO, Rank Math and All in One SEO, through each plugin's own API or documented post meta.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * The SEO plugins that are active, by key: yoast, rankmath, aioseo.
 *
 * @return string[] Plugin names, keyed by key.
 */
function autoany_seo_plugins() {
	$out = array();
	if ( defined( 'WPSEO_VERSION' ) && class_exists( 'WPSEO_Meta' ) ) {
		$out['yoast'] = 'Yoast SEO';
	}
	if ( class_exists( 'RankMath' ) ) {
		$out['rankmath'] = 'Rank Math';
	}
	if ( function_exists( 'aioseo' ) && class_exists( '\AIOSEO\Plugin\Common\Models\Post' ) ) {
		$out['aioseo'] = 'All in One SEO';
	}
	return $out;
}

/**
 * Trigger or step data in an SEO text: the variable syntax of the SEO plugins (Yoast %%var%%, Rank Math %var% and
 * %var(arg)%, All in One SEO #tag) is neutralised, so visitor text can never print a custom field or other data
 * in the page title or description. Every such variable needs an ASCII "%" or "#", so those become their
 * full-width forms; entities are decoded first so that "&#37;" cannot become a "%" later.
 *
 * @param string $text Untrusted text.
 * @return string
 */
function autoany_seo_plain( $text ) {
	$text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	return strtr(
		$text,
		array(
			'%' => "\u{FF05}",
			'#' => "\u{FF03}",
		)
	);
}

/**
 * Yoast SEO: write the fields through WPSEO_Meta (Yoast rebuilds the post's indexable from its meta).
 *
 * @param int   $post_id Post.
 * @param array $f       Fields to change: title, description, keyword, robots (noindex|index|default), canonical.
 * @return true|WP_Error
 */
function autoany_seo_yoast( $post_id, array $f ) {
	if ( ( isset( $f['robots'] ) || isset( $f['canonical'] ) ) && ! current_user_can( 'wpseo_edit_advanced_metadata' ) && ! current_user_can( 'wpseo_manage_options' ) ) {
		return new WP_Error( 'autoany_seo_cap', __( 'The recipe owner may not change the advanced Yoast SEO settings (noindex, canonical URL).', 'perforks-workflow-automations' ) );
	}
	$map = array(
		'title'       => 'title',
		'description' => 'metadesc',
		'keyword'     => 'focuskw',
		'canonical'   => 'canonical',
	);
	foreach ( $map as $field => $key ) {
		if ( isset( $f[ $field ] ) ) {
			WPSEO_Meta::set_value( $key, $f[ $field ], $post_id );
		}
	}
	if ( isset( $f['robots'] ) ) {
		// Yoast: 0 = the default of the post type, 1 = noindex, 2 = index.
		$robots = array(
			'default' => '0',
			'noindex' => '1',
			'index'   => '2',
		);
		WPSEO_Meta::set_value( 'meta-robots-noindex', $robots[ $f['robots'] ], $post_id );
	}
	return true;
}

/**
 * Rank Math: write its documented post meta (rank_math_title, rank_math_description, rank_math_focus_keyword,
 * rank_math_robots, rank_math_canonical_url) with Rank Math's own capabilities.
 *
 * @param int   $post_id Post.
 * @param array $f       Fields to change (see autoany_seo_yoast()).
 * @return true|WP_Error
 */
function autoany_seo_rankmath( $post_id, array $f ) {
	if ( ( isset( $f['title'] ) || isset( $f['description'] ) || isset( $f['keyword'] ) ) && ! current_user_can( 'rank_math_onpage_general' ) ) {
		return new WP_Error( 'autoany_seo_cap', __( 'The recipe owner may not change the Rank Math title, description or focus keyword.', 'perforks-workflow-automations' ) );
	}
	if ( ( isset( $f['robots'] ) || isset( $f['canonical'] ) ) && ! current_user_can( 'rank_math_onpage_advanced' ) ) {
		return new WP_Error( 'autoany_seo_cap', __( 'The recipe owner may not change the advanced Rank Math settings (robots, canonical URL).', 'perforks-workflow-automations' ) );
	}
	$map = array(
		'title'       => 'rank_math_title',
		'description' => 'rank_math_description',
		'canonical'   => 'rank_math_canonical_url',
	);
	foreach ( $map as $field => $key ) {
		if ( isset( $f[ $field ] ) ) {
			update_post_meta( $post_id, $key, wp_slash( $f[ $field ] ) );
		}
	}
	if ( isset( $f['keyword'] ) ) {
		// Rank Math keeps the focus keyword first in a comma separated list; the other keywords stay.
		$keywords    = array_values( array_filter( array_map( 'trim', explode( ',', (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ) ) ), 'strlen' ) );
		$keywords[0] = trim( preg_replace( '/\s*,\s*/', ' ', $f['keyword'] ) );
		update_post_meta( $post_id, 'rank_math_focus_keyword', wp_slash( implode( ',', $keywords ) ) );
	}
	if ( isset( $f['robots'] ) ) {
		$robots = get_post_meta( $post_id, 'rank_math_robots', true );
		$robots = array_values( array_diff( is_array( $robots ) ? $robots : array(), array( 'index', 'noindex' ) ) );
		if ( 'default' !== $f['robots'] ) {
			array_unshift( $robots, $f['robots'] );
		}
		if ( empty( $robots ) ) {
			delete_post_meta( $post_id, 'rank_math_robots' );
		} else {
			update_post_meta( $post_id, 'rank_math_robots', $robots );
		}
		do_action( 'rank_math/sitemap/invalidate_object_type', 'post', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Rank Math's own hook.
	}
	return true;
}

/**
 * All in One SEO: through its "aioseo-posts/seo-data-update" ability (which checks AIOSEO's own permission and
 * edit_post), or, where the Abilities API is missing, through its Post model.
 *
 * @param int   $post_id Post.
 * @param array $f       Fields to change (see autoany_seo_yoast()).
 * @return true|WP_Error
 */
function autoany_seo_aioseo( $post_id, array $f ) {
	$input = array( 'postId' => (int) $post_id );
	$keys  = array(
		'title'       => 'title',
		'description' => 'description',
		'keyword'     => 'focus_keyphrase',
		'canonical'   => 'canonical_url',
	);
	foreach ( $keys as $field => $key ) {
		if ( isset( $f[ $field ] ) ) {
			$input[ $key ] = $f[ $field ];
		}
	}
	if ( isset( $f['robots'] ) ) {
		$input['robots'] = 'default' === $f['robots'] ? array( 'use_default' => true ) : array(
			'use_default' => false,
			'noindex'     => 'noindex' === $f['robots'],
		);
	}

	// wp_has_ability() first: wp_get_ability() raises a "doing it wrong" notice for an unknown name (older AIOSEO).
	$ability = null;
	if ( function_exists( 'wp_get_ability' ) && function_exists( 'wp_has_ability' ) && wp_has_ability( 'aioseo-posts/seo-data-update' ) ) {
		$ability = wp_get_ability( 'aioseo-posts/seo-data-update' );
	}
	if ( $ability && method_exists( $ability, 'execute' ) ) {
		$result = $ability->execute( $input );
		return is_wp_error( $result ) ? $result : true;
	}
	return autoany_seo_aioseo_model( $post_id, $input );
}

/**
 * All in One SEO without the Abilities API: save through Models\Post::savePost(), which only changes the fields
 * it is given.
 *
 * @param int   $post_id Post.
 * @param array $input   Fields in the ability's shape.
 * @return true|WP_Error
 */
function autoany_seo_aioseo_model( $post_id, array $input ) {
	$model = '\AIOSEO\Plugin\Common\Models\Post';
	$aio   = aioseo();
	if ( ! method_exists( $model, 'savePost' ) || ! method_exists( $model, 'getPost' ) || ! isset( $aio->access ) || ! method_exists( $aio->access, 'hasAccess' ) ) {
		return new WP_Error( 'autoany_seo_aioseo', __( 'This version of All in One SEO cannot be changed from a recipe.', 'perforks-workflow-automations' ) );
	}
	if ( ! $aio->access->hasAccess( 'aioseo_page_general_settings' ) ) {
		return new WP_Error( 'autoany_seo_cap', __( 'The recipe owner may not change the All in One SEO settings of posts.', 'perforks-workflow-automations' ) );
	}
	$data = array();
	foreach ( array( 'title', 'description' ) as $key ) {
		if ( isset( $input[ $key ] ) ) {
			$data[ $key ] = $input[ $key ];
		}
	}
	if ( isset( $input['canonical_url'] ) ) {
		$data['canonicalUrl'] = $input['canonical_url'];
	}
	if ( isset( $input['robots'] ) ) {
		$data['default'] = $input['robots']['use_default'];
		if ( isset( $input['robots']['noindex'] ) ) {
			$data['noindex'] = $input['robots']['noindex'];
		}
	}
	if ( isset( $input['focus_keyphrase'] ) ) {
		$current    = call_user_func( array( $model, 'getPost' ), $post_id );
		$keyphrases = isset( $current->keyphrases ) ? json_decode( wp_json_encode( $current->keyphrases ), true ) : array();
		$keyphrases = is_array( $keyphrases ) ? $keyphrases : array();
		if ( ! isset( $keyphrases['focus'] ) || ! is_array( $keyphrases['focus'] ) ) {
			$keyphrases['focus'] = array();
		}
		$keyphrases['focus']['keyphrase'] = $input['focus_keyphrase'];
		$data['keyphrases']               = $keyphrases;
		$data['focus_keyword']            = $input['focus_keyphrase'];
	}
	$error = call_user_func( array( $model, 'savePost' ), $post_id, $data );
	if ( is_string( $error ) && '' !== $error ) {
		/* translators: %s: database error. */
		return new WP_Error( 'autoany_seo_aioseo', sprintf( __( 'All in One SEO could not save: %s', 'perforks-workflow-automations' ), $error ) );
	}
	return true;
}

add_action(
	'autoany_register',
	function () {
		AutoAny_Registry::action(
			'seo/set_post_seo',
			array(
				'label'          => __( 'Set the SEO title, description, focus keyword and indexing of a post', 'perforks-workflow-automations' ),
				'group'          => 'SEO',
				'requires'       => function () {
					return defined( 'WPSEO_VERSION' ) || class_exists( 'RankMath' ) || function_exists( 'aioseo' );
				},
				'requires_label' => 'Yoast SEO, Rank Math, All in One SEO',
				'fields'         => array(
					'post_id'     => array(
						'type'     => 'int',
						'label'    => __( 'Post ID (e.g. {{trigger.post.id}})', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'title'       => array(
						'type'      => 'text',
						'label'     => __( 'SEO title (empty = keep)', 'perforks-workflow-automations' ),
						'help'      => __( 'The variables of your SEO plugin, such as %%sitename%% in Yoast SEO, work in the text you type; in data from the trigger they are shown as plain text.', 'perforks-workflow-automations' ),
						'untrusted' => 'autoany_seo_plain',
					),
					'description' => array(
						'type'      => 'text',
						'label'     => __( 'Meta description (empty = keep)', 'perforks-workflow-automations' ),
						'untrusted' => 'autoany_seo_plain',
					),
					'keyword'     => array(
						'type'      => 'text',
						'label'     => __( 'Focus keyword (empty = keep)', 'perforks-workflow-automations' ),
						'untrusted' => 'autoany_seo_plain',
					),
					'robots'      => array(
						'type'    => 'select',
						'label'   => __( 'Search engines', 'perforks-workflow-automations' ),
						'default' => '',
						'options' => array(
							''        => __( 'Keep as it is', 'perforks-workflow-automations' ),
							'noindex' => __( 'Hide from search results (noindex)', 'perforks-workflow-automations' ),
							'index'   => __( 'Show in search results (index)', 'perforks-workflow-automations' ),
							'default' => __( 'Use the SEO plugin\'s default for this post type', 'perforks-workflow-automations' ),
						),
					),
					'canonical'   => array(
						'type'  => 'url',
						'label' => __( 'Canonical URL (empty = keep)', 'perforks-workflow-automations' ),
					),
				),
				'run'            => function ( $args ) {
					$post = autoany_editable_post( $args['post_id'] );
					if ( is_wp_error( $post ) ) {
						return $post;
					}
					$plugins = autoany_seo_plugins();
					if ( empty( $plugins ) ) {
						return new WP_Error( 'autoany_seo_none', __( 'No supported SEO plugin is active.', 'perforks-workflow-automations' ) );
					}
					$f = array();
					foreach ( array( 'title', 'description', 'keyword' ) as $key ) {
						$value = isset( $args[ $key ] ) ? trim( wp_strip_all_tags( (string) $args[ $key ] ) ) : '';
						if ( '' !== $value ) {
							$f[ $key ] = $value;
						}
					}
					if ( isset( $args['robots'] ) && in_array( $args['robots'], array( 'noindex', 'index', 'default' ), true ) ) {
						$f['robots'] = $args['robots'];
					}
					$canonical = isset( $args['canonical'] ) ? trim( (string) $args['canonical'] ) : '';
					if ( '' !== $canonical ) {
						$canonical = esc_url_raw( $canonical, array( 'http', 'https' ) );
						if ( '' === $canonical ) {
							return new WP_Error( 'autoany_seo_canonical', __( 'The canonical URL must be a full http or https address.', 'perforks-workflow-automations' ) );
						}
						$f['canonical'] = $canonical;
					}
					if ( empty( $f ) ) {
						return new WP_Error( 'autoany_seo_empty', __( 'Nothing to change: every field is empty.', 'perforks-workflow-automations' ) );
					}
					$done = array();
					foreach ( $plugins as $key => $name ) {
						$result = call_user_func( 'autoany_seo_' . $key, $post->ID, $f );
						if ( is_wp_error( $result ) ) {
							return $result;
						}
						$done[] = $name;
					}
					clean_post_cache( $post->ID );
					return array(
						/* translators: 1: post id, 2: names of the SEO plugins. */
						'message' => sprintf( __( 'Set the SEO data of #%1$d in %2$s', 'perforks-workflow-automations' ), $post->ID, implode( ', ', $done ) ),
						'plugins' => implode( ', ', $done ),
					);
				},
			)
		);
	}
);
