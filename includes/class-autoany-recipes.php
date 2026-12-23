<?php
/**
 * Recipes (workflows): storage, validation, event index and schedules.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * A recipe is a private post (post_status publish = active, draft = paused) with its definition in post meta.
 */
final class AutoAny_Recipes {

	const POST_TYPE   = 'autoany_recipe';
	const META        = '_autoany_recipe';
	const SIG         = '_autoany_sig';
	const INDEX       = 'autoany_event_index';
	const MAX_STEPS   = 30;
	const CONDITION_OPS = array( 'eq', 'neq', 'contains', 'not_contains', 'gt', 'lt', 'empty', 'not_empty' );

	/**
	 * Register the post type.
	 */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'label'            => __( 'Recipes', 'perforks-workflow-automations' ),
				'public'           => false,
				'show_ui'          => false,
				'show_in_rest'     => false,
				'rewrite'          => false,
				'query_var'        => false,
				'supports'         => array( 'title', 'author' ),
				// Capabilities of their own that no role has: recipes are only reachable through this plugin's screens
				// (which check manage_options), never through XML-RPC, Quick Edit or the posts API.
				'capability_type'  => array( 'autoany_recipe', 'autoany_recipes' ),
				'map_meta_cap'     => true,
				'can_export'       => false,
				// Deleting an administrator together with their content must not delete the recipes they own.
				'delete_with_user' => false,
			)
		);
	}

	/**
	 * Get one recipe.
	 *
	 * A recipe whose definition or owner was not written by this plugin (imported, or changed by other code) is
	 * returned with 'trusted' => false and status 'draft', so it never runs until an administrator saves it again.
	 *
	 * @param int $id Post id.
	 * @return array|null
	 */
	public static function get( $id ) {
		$post = (int) $id > 0 ? get_post( (int) $id ) : null;
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return null;
		}
		$data    = get_post_meta( $post->ID, self::META, true );
		$stored  = get_post_meta( $post->ID, self::SIG, true );
		$trusted = is_array( $data ) && is_string( $stored ) && '' !== $stored && hash_equals( self::signature( (int) $post->ID, (int) $post->post_author, $data ), $stored );
		return array(
			'id'      => (int) $post->ID,
			'name'    => $post->post_title,
			'status'  => ( ! $trusted && 'publish' === $post->post_status ) ? 'draft' : $post->post_status,
			'author'  => (int) $post->post_author,
			'data'    => is_array( $data ) ? $data : self::blank(),
			'trusted' => $trusted,
		);
	}

	/**
	 * Signature that binds a recipe's definition to its owner, so a recipe written by other code (an importer,
	 * a direct database change) is never run with an administrator's rights.
	 *
	 * @param int   $post_id Post id.
	 * @param int   $author  Owner user id.
	 * @param array $data    Definition as stored.
	 * @return string
	 */
	private static function signature( $post_id, $author, array $data ) {
		if ( ! function_exists( 'wp_salt' ) ) {
			return '';
		}
		return hash_hmac( 'sha256', get_current_blog_id() . '|' . (int) $post_id . '|' . (int) $author . '|' . wp_json_encode( $data ), wp_salt( 'auth' ) );
	}

	/**
	 * Sign a recipe as it is stored now (owner and definition read back from the database).
	 *
	 * @param int $id Post id.
	 */
	private static function seal( $id ) {
		$post = get_post( (int) $id );
		$data = $post ? get_post_meta( $post->ID, self::META, true ) : null;
		if ( ! $post || ! is_array( $data ) ) {
			return;
		}
		$signature = self::signature( (int) $post->ID, (int) $post->post_author, $data );
		if ( '' !== $signature ) {
			update_post_meta( $post->ID, self::SIG, $signature );
		}
	}

	/**
	 * All recipes.
	 *
	 * @param string[] $statuses Statuses.
	 * @return array[]
	 */
	public static function all( $statuses = array( 'publish', 'draft' ) ) {
		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => $statuses,
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		return array_values( array_filter( array_map( array( __CLASS__, 'get' ), $ids ) ) );
	}

	/**
	 * An empty definition.
	 *
	 * @return array
	 */
	public static function blank() {
		return array(
			'trigger'    => array(
				'id'   => 'core/manual',
				'args' => array(),
			),
			'conditions' => array(
				'match' => 'all',
				'rules' => array(),
			),
			'steps'      => array(),
			'notify'     => array(
				'on'     => 'inherit',
				'emails' => array(),
			),
		);
	}

	/**
	 * Validate and sanitize a raw definition.
	 *
	 * @param array $raw Raw definition.
	 * @return array|WP_Error
	 */
	public static function sanitize( $raw ) {
		if ( ! is_array( $raw ) ) {
			return new WP_Error( 'autoany_invalid', __( 'The recipe must be a JSON object.', 'perforks-workflow-automations' ) );
		}
		$out = self::blank();

		// Trigger.
		$tid = isset( $raw['trigger']['id'] ) ? sanitize_text_field( $raw['trigger']['id'] ) : '';
		$def = AutoAny_Registry::get_trigger( $tid );
		if ( ! $def ) {
			/* translators: %s: trigger id. */
			return new WP_Error( 'autoany_trigger', sprintf( __( 'Unknown trigger "%s".', 'perforks-workflow-automations' ), $tid ) );
		}
		$out['trigger'] = array(
			'id'   => $tid,
			'args' => AutoAny_Registry::sanitize_args( $def['fields'], isset( $raw['trigger']['args'] ) ? $raw['trigger']['args'] : array() ),
		);
		if ( 'event' === $def['kind'] && '' === self::trigger_hook( $def, $out['trigger']['args'] ) ) {
			$named = isset( $out['trigger']['args']['hook'] ) ? (string) $out['trigger']['args']['hook'] : '';
			return new WP_Error(
				'autoany_trigger_hook',
				'' === $named
					? __( 'Choose the hook that starts this recipe.', 'perforks-workflow-automations' )
					/* translators: %s: hook name. */
					: sprintf( __( 'The hook "%s" cannot start a recipe: it carries passwords or keys, or it runs on every page before WordPress is ready.', 'perforks-workflow-automations' ), $named )
			);
		}
		if ( 'schedule' === $def['kind'] ) {
			$mode = $out['trigger']['args']['mode'];
			if ( 'once' === $mode && ! AutoAny_Schedule::parse_local( $out['trigger']['args']['start'] ) ) {
				return new WP_Error( 'autoany_schedule', __( 'A one-time schedule needs a start date and time.', 'perforks-workflow-automations' ) );
			}
			if ( 'weekly' === $mode ) {
				// Weekdays are the whole numbers 0-6, each one once, kept as text like the builder sends them.
				$days = array();
				foreach ( (array) ( isset( $out['trigger']['args']['days'] ) ? $out['trigger']['args']['days'] : array() ) as $day ) {
					$day = is_scalar( $day ) ? trim( (string) $day ) : '';
					if ( 1 === preg_match( '/^[0-6]$/D', $day ) && ! in_array( $day, $days, true ) ) {
						$days[] = $day;
					}
				}
				if ( empty( $days ) ) {
					return new WP_Error( 'autoany_schedule', __( 'Choose at least one weekday (0 = Sunday … 6 = Saturday).', 'perforks-workflow-automations' ) );
				}
				$out['trigger']['args']['days'] = $days;
			}
			if ( isset( $out['trigger']['args']['day_of_month'] ) ) {
				$out['trigger']['args']['day_of_month'] = max( 1, min( 31, (int) $out['trigger']['args']['day_of_month'] ) );
			}
			if ( isset( $out['trigger']['args']['every'] ) ) {
				// Capped so "every N minutes/hours" stays a valid date for the scheduler.
				$out['trigger']['args']['every'] = max( 1, min( 100000, (int) $out['trigger']['args']['every'] ) );
				if ( 'interval' === $mode && isset( $out['trigger']['args']['unit'] ) && 'minutes' === $out['trigger']['args']['unit'] ) {
					// The shortest interval the scheduler runs is 5 minutes: store what really happens.
					$out['trigger']['args']['every'] = max( 5, $out['trigger']['args']['every'] );
				}
			}
			// "Every N" counts from a fixed start, so late runs never shift the schedule.
			if ( 'interval' === $mode && ! AutoAny_Schedule::parse_local( $out['trigger']['args']['start'] ) ) {
				$out['trigger']['args']['start'] = wp_date( 'Y-m-d H:i', time() + 5 * MINUTE_IN_SECONDS );
			}
		}

		// Conditions.
		$match = isset( $raw['conditions']['match'] ) && 'any' === $raw['conditions']['match'] ? 'any' : 'all';
		$rules = array();
		foreach ( (array) ( isset( $raw['conditions']['rules'] ) ? $raw['conditions']['rules'] : array() ) as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$op = isset( $rule['op'] ) ? sanitize_key( $rule['op'] ) : 'eq';
			if ( ! in_array( $op, self::CONDITION_OPS, true ) ) {
				/* translators: %s: operator. */
				return new WP_Error( 'autoany_op', sprintf( __( 'Unknown condition operator "%s".', 'perforks-workflow-automations' ), $op ) );
			}
			$rules[] = array(
				'left'  => sanitize_text_field( isset( $rule['left'] ) ? (string) $rule['left'] : '' ),
				'op'    => $op,
				'right' => sanitize_text_field( isset( $rule['right'] ) ? (string) $rule['right'] : '' ),
			);
		}
		$out['conditions'] = array(
			'match' => $match,
			'rules' => $rules,
		);

		// Steps.
		$steps = isset( $raw['steps'] ) && is_array( $raw['steps'] ) ? array_values( $raw['steps'] ) : array();
		if ( count( $steps ) > self::MAX_STEPS ) {
			/* translators: %d: maximum. */
			return new WP_Error( 'autoany_steps', sprintf( __( 'A recipe can have up to %d steps.', 'perforks-workflow-automations' ), self::MAX_STEPS ) );
		}
		foreach ( $steps as $i => $step ) {
			$aid    = isset( $step['action'] ) ? sanitize_text_field( $step['action'] ) : '';
			$action = AutoAny_Registry::get_action( $aid );
			if ( ! $action ) {
				/* translators: 1: step number, 2: action id. */
				return new WP_Error( 'autoany_action', sprintf( __( 'Step %1$d: unknown action "%2$s".', 'perforks-workflow-automations' ), $i + 1, $aid ) );
			}
			$clean_args = AutoAny_Registry::sanitize_args( $action['fields'], isset( $step['args'] ) ? $step['args'] : array() );
			foreach ( $action['fields'] as $fkey => $field ) {
				// Fields that choose what a step acts on are fixed when the recipe is saved, never filled from trigger data.
				if ( isset( $field['tokens'] ) && false === $field['tokens'] && false !== strpos( wp_json_encode( $clean_args[ $fkey ] ), '{{' ) ) {
					/* translators: 1: step number, 2: field label. */
					return new WP_Error( 'autoany_token_field', sprintf( __( 'Step %1$d: "%2$s" must be a fixed value; it cannot take data from the trigger.', 'perforks-workflow-automations' ), $i + 1, $field['label'] ) );
				}
				// A REST route pattern copied as is: (?P<id>…) or {id} left in place of a real value or a token.
				if ( isset( $field['type'] ) && 'path' === $field['type'] && preg_match( '/[(){}]/', preg_replace( '/\{\{[^{}]*\}\}/', '', (string) $clean_args[ $fkey ] ) ) ) {
					/* translators: %d: step number. */
					return new WP_Error( 'autoany_route_pattern', sprintf( __( 'Step %d: replace the {…} part of the route with a real value or a token.', 'perforks-workflow-automations' ), $i + 1 ) );
				}
			}
			if ( 'core/fire_hook' === $aid && '' !== (string) $clean_args['hook'] && AutoAny_Discovery::hook_blocked( $clean_args['hook'] ) ) {
				/* translators: 1: step number, 2: hook. */
				return new WP_Error( 'autoany_hook_blocked', sprintf( __( 'Step %1$d: the hook "%2$s" cannot be run from a recipe.', 'perforks-workflow-automations' ), $i + 1, $clean_args['hook'] ) );
			}
			if ( ( 'core/set_user_meta' === $aid && '' !== (string) $clean_args['key'] && autoany_is_blocked_user_meta( trim( (string) $clean_args['key'] ) ) ) || ( 'core/set_post_meta' === $aid && '' !== (string) $clean_args['key'] && autoany_is_blocked_post_meta( trim( (string) $clean_args['key'] ) ) ) ) {
				/* translators: 1: step number, 2: meta key. */
				return new WP_Error( 'autoany_meta_blocked', sprintf( __( 'Step %1$d: the field "%2$s" cannot be set from a recipe. Use a plain name (letters, digits, _ - . :) that is not a protected WordPress field.', 'perforks-workflow-automations' ), $i + 1, $clean_args['key'] ) );
			}
			if ( 'core/set_option' === $aid && '' !== (string) $clean_args['option'] && AutoAny_Discovery::option_blocked( $clean_args['option'] ) ) {
				/* translators: 1: step number, 2: option. */
				return new WP_Error( 'autoany_option_blocked', sprintf( __( 'Step %1$d: the setting "%2$s" cannot be changed from a recipe.', 'perforks-workflow-automations' ), $i + 1, $clean_args['option'] ) );
			}
			$out['steps'][] = array(
				'action'            => $aid,
				'args'              => $clean_args,
				'continue_on_error' => ! empty( $step['continue_on_error'] ),
			);
		}

		// Notifications.
		$on            = isset( $raw['notify']['on'] ) ? sanitize_key( $raw['notify']['on'] ) : 'inherit';
		$out['notify'] = array(
			'on'     => in_array( $on, array( 'inherit', 'failure', 'always', 'never' ), true ) ? $on : 'inherit',
			'emails' => AutoAny_Settings::parse_emails( isset( $raw['notify']['emails'] ) ? $raw['notify']['emails'] : '' ),
		);

		return $out;
	}

	/**
	 * Sanitize a recipe that is not valid yet, so it can be kept as a draft: keys, texts and other values.
	 *
	 * @param mixed $value Decoded JSON.
	 * @param int   $depth Nesting depth.
	 * @return mixed
	 */
	public static function sanitize_draft( $value, $depth = 0 ) {
		if ( is_array( $value ) ) {
			if ( $depth > 20 ) {
				return array();
			}
			$clean = array();
			foreach ( $value as $key => $item ) {
				// Keys of recipe data are ids such as "post_type" or "core/create_post"; anything else is dropped.
				$key = is_int( $key ) ? $key : preg_replace( '/[^a-z0-9_\/\-.]/', '', strtolower( (string) $key ) );
				if ( '' === $key || ( is_string( $key ) && strlen( $key ) > 100 ) ) {
					continue;
				}
				$clean[ $key ] = self::sanitize_draft( $item, $depth + 1 );
			}
			return $clean;
		}
		if ( is_string( $value ) ) {
			return wp_kses_post( $value );
		}
		return is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ? $value : '';
	}

	/**
	 * Decode a recipe posted as JSON and sanitize every value in it.
	 *
	 * @param string $json JSON text from the editor.
	 * @return array {
	 *     @type array|WP_Error $data The sanitized recipe, or why it is not valid.
	 *     @type string         $json A sanitized copy of the text, safe to show again in the editor.
	 * }
	 */
	public static function sanitize_json( $json ) {
		$json    = is_string( $json ) ? $json : '';
		$decoded = json_decode( $json, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return array(
				/* translators: %s: JSON error. */
				'data' => new WP_Error( 'autoany_json', sprintf( __( 'The JSON is not valid: %s', 'perforks-workflow-automations' ), json_last_error_msg() ) ),
				'json' => sanitize_textarea_field( $json ),
			);
		}
		$data = self::sanitize( $decoded );
		if ( is_wp_error( $data ) ) {
			// Not a valid recipe yet: keep what was typed, with every key and text sanitized.
			$kept = self::sanitize_draft( $decoded );
			return array(
				'data' => $data,
				'json' => (string) wp_json_encode( $kept, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			);
		}
		return array(
			'data' => $data,
			'json' => (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
		);
	}

	/**
	 * Create or update a recipe.
	 *
	 * @param int    $id     0 for new.
	 * @param string $name   Name.
	 * @param array  $data   Sanitized definition.
	 * @param string $status publish|draft.
	 * @return int|WP_Error
	 */
	public static function save( $id, $name, array $data, $status ) {
		// Only a recipe may be saved over: any other post id would be turned into a recipe and lose its title, status and author.
		if ( $id && ( (int) $id <= 0 || self::POST_TYPE !== get_post_type( (int) $id ) ) ) {
			return new WP_Error( 'autoany_recipe_missing', __( 'Recipe not found.', 'perforks-workflow-automations' ) );
		}
		// Validated again here, because the saved recipe is signed: nothing unsanitized (e.g. the copy of an imported recipe) gets signed.
		$data = self::sanitize( $data );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$postarr = array(
			'post_type'   => self::POST_TYPE,
			'post_title'  => sanitize_text_field( $name ),
			'post_status' => 'publish' === $status ? 'publish' : 'draft',
		);
		if ( $id ) {
			$postarr['ID'] = (int) $id;
			if ( get_current_user_id() ) {
				$postarr['post_author'] = get_current_user_id(); // Steps run with the rights of whoever saved the recipe last.
			}
			$result = wp_update_post( $postarr, true );
		} else {
			$postarr['post_author'] = get_current_user_id();
			$result                 = wp_insert_post( $postarr, true );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		update_post_meta( $result, self::META, wp_slash( $data ) );
		// The database refuses the whole value when it cannot store some of its text; update_post_meta() alone cannot tell.
		if ( get_post_meta( $result, self::META, true ) !== $data ) {
			if ( ! $id ) {
				wp_delete_post( (int) $result, true );
			} else {
				self::after_change( (int) $result );
			}
			return new WP_Error( 'autoany_meta_failed', __( 'The recipe could not be stored: the database refused some of its text (for example an emoji on an older database table).', 'perforks-workflow-automations' ) );
		}
		self::seal( (int) $result );
		self::after_change( (int) $result );
		return (int) $result;
	}

	/**
	 * Activate or pause.
	 *
	 * @param int  $id     Id.
	 * @param bool $active Active.
	 * @return bool False when nothing was changed: not a recipe, or (to activate) a recipe this plugin did not
	 *              save, which must be opened and saved in the editor first.
	 */
	public static function set_active( $id, $active ) {
		if ( (int) $id <= 0 || self::POST_TYPE !== get_post_type( (int) $id ) ) {
			return false; // Not a recipe: never change the status or author of another post.
		}
		if ( $active ) {
			$recipe = self::get( (int) $id );
			if ( ! $recipe || ! $recipe['trusted'] ) {
				return false; // Activating would sign a definition this plugin never checked.
			}
		}
		$postarr = array(
			'ID'          => (int) $id,
			'post_status' => $active ? 'publish' : 'draft',
		);
		if ( $active && get_current_user_id() ) {
			$postarr['post_author'] = get_current_user_id(); // Whoever switches a recipe on answers for what it does.
		}
		wp_update_post( $postarr );
		if ( $active ) {
			self::seal( (int) $id ); // The owner may have changed.
		}
		self::after_change( (int) $id );
		return true;
	}

	/**
	 * Delete a recipe and its schedule.
	 *
	 * @param int $id Id.
	 */
	public static function delete( $id ) {
		if ( (int) $id <= 0 || self::POST_TYPE !== get_post_type( (int) $id ) ) {
			return; // Not a recipe: never delete another post.
		}
		self::unschedule( (int) $id );
		wp_delete_post( (int) $id, true );
		self::rebuild_index();
	}

	/**
	 * Re-sync the schedule and the event index after a change.
	 *
	 * @param int $id Id.
	 */
	public static function after_change( $id ) {
		self::sync_schedule( $id );
		self::rebuild_index();
	}

	/**
	 * Remove pending scheduled runs of a recipe.
	 *
	 * @param int $id Id.
	 */
	public static function unschedule( $id ) {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'autoany_scheduled', array( (int) $id ), AUTOANY_GROUP );
		}
	}

	/**
	 * Schedule the next run of a scheduled recipe (or clear it).
	 *
	 * @param int $id Id.
	 * @return int|null Next timestamp.
	 */
	public static function sync_schedule( $id ) {
		self::unschedule( $id );
		$recipe = self::get( $id );
		if ( ! $recipe || 'publish' !== $recipe['status'] ) {
			return null;
		}
		$def = AutoAny_Registry::get_trigger( $recipe['data']['trigger']['id'] );
		if ( ! $def || 'schedule' !== $def['kind'] ) {
			return null;
		}
		$next = AutoAny_Schedule::next( $recipe['data']['trigger']['args'], time() );
		if ( $next && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $next, 'autoany_scheduled', array( (int) $id ), AUTOANY_GROUP );
		}
		return $next;
	}

	/**
	 * Next scheduled timestamp of a recipe.
	 *
	 * @param int $id Id.
	 * @return int|false
	 */
	public static function next_run( $id ) {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return false;
		}
		$next = as_next_scheduled_action( 'autoany_scheduled', array( (int) $id ), AUTOANY_GROUP );
		return is_int( $next ) ? $next : false;
	}

	/**
	 * Resolve the hook an event trigger listens to.
	 *
	 * @param array $def  Trigger definition.
	 * @param array $args Trigger args.
	 * @return string
	 */
	public static function trigger_hook( array $def, array $args ) {
		$hook = self::is_resolver( $def['hook'] ) ? call_user_func( $def['hook'], $args ) : $def['hook'];
		return is_string( $hook ) ? $hook : '';
	}

	/**
	 * Whether a definition value is a resolver to call (a closure or an array callable). A plain string is always
	 * data, never called: "wp_login" is both a hook and a WordPress function.
	 *
	 * @param mixed $value Definition value.
	 * @return bool
	 */
	public static function is_resolver( $value ) {
		return ( is_object( $value ) || is_array( $value ) ) && is_callable( $value );
	}

	/**
	 * Build hook → recipes map for active event recipes, so boot only hooks what is needed.
	 */
	public static function rebuild_index() {
		$index = array();
		foreach ( self::all( array( 'publish' ) ) as $recipe ) {
			if ( 'publish' !== $recipe['status'] ) {
				continue; // Not signed by this plugin: get() reports it paused.
			}
			$trigger = $recipe['data']['trigger'];
			$def     = AutoAny_Registry::get_trigger( $trigger['id'] );
			if ( ! $def || 'event' !== $def['kind'] ) {
				continue;
			}
			$hook = self::trigger_hook( $def, $trigger['args'] );
			if ( '' === $hook ) {
				continue;
			}
			$accepted = self::is_resolver( $def['accepted_args'] ) ? (int) call_user_func( $def['accepted_args'], $trigger['args'] ) : (int) $def['accepted_args'];
			if ( ! isset( $index[ $hook ] ) ) {
				$index[ $hook ] = array(
					'accepted' => 1,
					'recipes'  => array(),
				);
			}
			$index[ $hook ]['accepted']  = max( $index[ $hook ]['accepted'], max( 1, $accepted ) );
			$index[ $hook ]['recipes'][] = $recipe['id'];
		}
		update_option( self::INDEX, $index, true );
	}

	/**
	 * Short description of a recipe's trigger.
	 *
	 * @param array $recipe Recipe.
	 * @return string
	 */
	public static function describe_trigger( array $recipe ) {
		$trigger = $recipe['data']['trigger'];
		$def     = AutoAny_Registry::get_trigger( $trigger['id'] );
		if ( ! $def ) {
			return $trigger['id'];
		}
		if ( 'schedule' === $def['kind'] ) {
			return AutoAny_Schedule::describe( $trigger['args'] );
		}
		if ( 'core/any_hook' === $trigger['id'] ) {
			/* translators: %s: hook name. */
			return sprintf( __( 'When hook %s runs', 'perforks-workflow-automations' ), $trigger['args']['hook'] );
		}
		return $def['label'];
	}
}
