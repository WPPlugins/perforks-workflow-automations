<?php
/**
 * Admin screens: recipes, editor, run log, discover, settings.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI. Every change goes through admin-post.php with a nonce and manage_options.
 */
final class AutoAny_Admin {

	const CAP = 'manage_options';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( array( 'save_recipe', 'recipe_action', 'add_template', 'save_settings', 'test_email', 'recording', 'rerun', 'hook_scan' ) as $action ) {
			add_action( 'admin_post_autoany_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
		add_action( 'wp_ajax_autoany_test', array( __CLASS__, 'ajax_test' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
		add_action( 'wp_ajax_autoany_hooks', array( __CLASS__, 'ajax_hooks' ) );
		add_action( 'admin_notices', array( __CLASS__, 'site_notices' ) );
		add_action( 'admin_post_autoany_suggestions_seen', array( __CLASS__, 'handle_suggestions_seen' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( AUTOANY_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Suggested text for the site's privacy policy (Settings → Privacy → policy guide).
	 */
	public static function privacy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'Perforks Workflow Automations',
			wp_kses_post( wpautop( __( 'Automations on this site may use data from the event that started them, for example the fields of a submitted form, a comment or an order. That data is kept in the run log of Perforks Workflow Automations for the number of days set in its settings (30 by default) and is then deleted. Depending on how an automation is set up, the data may be sent by e-mail, or to another service chosen by the site administrator (a webhook address or Telegram).', 'perforks-workflow-automations' ) ) )
		);
	}

	/**
	 * Menu.
	 */
	public static function menu() {
		add_menu_page( __( 'Perforks Workflow Automations', 'perforks-workflow-automations' ), __( 'Workflow Automation', 'perforks-workflow-automations' ), self::CAP, 'perforks-workflow-automations', array( __CLASS__, 'page_recipes' ), self::menu_icon(), 81 );
		add_submenu_page( 'perforks-workflow-automations', __( 'Recipes', 'perforks-workflow-automations' ), __( 'Recipes', 'perforks-workflow-automations' ), self::CAP, 'perforks-workflow-automations', array( __CLASS__, 'page_recipes' ) );
		add_submenu_page( 'perforks-workflow-automations', __( 'Add recipe', 'perforks-workflow-automations' ), __( 'Add recipe', 'perforks-workflow-automations' ), self::CAP, 'perforks-workflow-automations-edit', array( __CLASS__, 'page_edit' ) );
		add_submenu_page( 'perforks-workflow-automations', __( 'Logs', 'perforks-workflow-automations' ), __( 'Logs', 'perforks-workflow-automations' ), self::CAP, 'perforks-workflow-automations-log', array( __CLASS__, 'page_log' ) );
		add_submenu_page( 'perforks-workflow-automations', __( 'Discover', 'perforks-workflow-automations' ), __( 'Discover', 'perforks-workflow-automations' ), self::CAP, 'perforks-workflow-automations-discover', array( __CLASS__, 'page_discover' ) );
		add_submenu_page( 'perforks-workflow-automations', __( 'Settings', 'perforks-workflow-automations' ), __( 'Settings', 'perforks-workflow-automations' ), self::CAP, 'perforks-workflow-automations-settings', array( __CLASS__, 'page_settings' ) );
	}

	/**
	 * Monochrome robot head for the admin menu (WordPress recolours it to match the admin colour scheme).
	 *
	 * @return string
	 */
	private static function menu_icon() {
		$svg = file_get_contents( AUTOANY_DIR . 'assets/menu-icon.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file of this plugin.
		return $svg ? 'data:image/svg+xml;base64,' . base64_encode( $svg ) : 'dashicons-controls-repeat'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Data URI for the menu icon, the documented way.
	}

	/**
	 * Styles on our screens only.
	 *
	 * @param string $hook Screen hook.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( $hook, 'perforks-workflow-automations' ) ) {
			return;
		}
		$version = AUTOANY_VERSION . '.' . filemtime( AUTOANY_DIR . 'assets/admin.css' );
		wp_enqueue_style( 'perforks-workflow-automations-admin', AUTOANY_URL . 'assets/admin.css', array( 'wp-components' ), $version );
		wp_enqueue_script( 'perforks-workflow-automations-admin', AUTOANY_URL . 'assets/admin.js', array(), AUTOANY_VERSION . '.' . filemtime( AUTOANY_DIR . 'assets/admin.js' ), true );
		if ( false !== strpos( $hook, 'perforks-workflow-automations-edit' ) ) {
			wp_enqueue_script( 'perforks-workflow-automations-builder', AUTOANY_URL . 'assets/builder.js', array( 'wp-element', 'wp-components', 'wp-i18n' ), AUTOANY_VERSION . '.' . filemtime( AUTOANY_DIR . 'assets/builder.js' ), true );
			wp_add_inline_script( 'perforks-workflow-automations-builder', 'window.autoanyBuilder = ' . wp_json_encode( self::builder_data(), JSON_HEX_TAG ) . ';', 'before' );
			wp_set_script_translations( 'perforks-workflow-automations-builder', 'perforks-workflow-automations' );
		}
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations' ) ) . '">' . esc_html__( 'Recipes', 'perforks-workflow-automations' ) . '</a>' );
		return $links;
	}

	/* ------------------------------------------------------------------ helpers */

	/**
	 * Store a notice for the next screen.
	 *
	 * @param string $type    success|error|warning.
	 * @param string $message Text.
	 */
	private static function notice( $type, $message ) {
		set_transient( 'autoany_notice_' . get_current_user_id(), array( $type, $message ), 60 );
	}

	/**
	 * Print and clear the stored notice.
	 */
	private static function print_notice() {
		$key    = 'autoany_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( $notice ) {
			delete_transient( $key );
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
		}
	}

	/**
	 * Guard for admin-post handlers.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'perforks-workflow-automations' ), 403 );
		}
	}

	/**
	 * Redirect back.
	 *
	 * @param string $page Page slug.
	 * @param array  $args Extra args.
	 */
	private static function back( $page, array $args = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Local date/time from a GMT MySQL datetime.
	 *
	 * @param string|null $gmt GMT.
	 * @return string
	 */
	private static function local( $gmt ) {
		return $gmt ? get_date_from_gmt( $gmt, 'Y-m-d H:i' ) : '—';
	}

	/**
	 * Status badge.
	 *
	 * @param string $status Status.
	 * @return string HTML.
	 */
	private static function badge( $status ) {
		$labels = array(
			'success'   => __( 'Success', 'perforks-workflow-automations' ),
			'failed'    => __( 'Failed', 'perforks-workflow-automations' ),
			'queued'    => __( 'Queued', 'perforks-workflow-automations' ),
			'running'   => __( 'Running', 'perforks-workflow-automations' ),
			'waiting'   => __( 'Waiting', 'perforks-workflow-automations' ),
			'skipped'   => __( 'Skipped', 'perforks-workflow-automations' ),
			'cancelled' => __( 'Cancelled', 'perforks-workflow-automations' ),
			'publish'   => __( 'Active', 'perforks-workflow-automations' ),
			'draft'     => __( 'Paused', 'perforks-workflow-automations' ),
		);
		return '<span class="autoany-badge autoany-' . esc_attr( $status ) . '">' . esc_html( isset( $labels[ $status ] ) ? $labels[ $status ] : $status ) . '</span>';
	}

	/**
	 * Does a recipe contain actions that need explicit confirmation?
	 *
	 * @param array $data Definition.
	 * @return string[] Labels.
	 */
	private static function dangerous_labels( array $data ) {
		$labels = array();
		foreach ( $data['steps'] as $step ) {
			$def = AutoAny_Registry::get_action( $step['action'] );
			if ( $def && $def['dangerous'] ) {
				$labels[ $def['label'] ] = true;
			}
		}
		return array_keys( $labels );
	}

	/* ------------------------------------------------------------------ pages */

	/**
	 * Recipes list.
	 */
	public static function page_recipes() {
		$recipes   = AutoAny_Recipes::all();
		$templates = AutoAny_Templates::all();
		echo '<div class="wrap autoany"><h1 class="wp-heading-inline">' . esc_html__( 'Recipes', 'perforks-workflow-automations' ) . '</h1> ';
		echo '<a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations-edit' ) ) . '">' . esc_html__( 'Add recipe', 'perforks-workflow-automations' ) . '</a><hr class="wp-header-end">';
		self::print_notice();
		self::cron_warning();

		if ( $recipes ) {
			echo '<div class="autoany-table-wrap"><table class="widefat striped autoany-table"><thead><tr><th>' . esc_html__( 'Name', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'When', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Steps', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Next run', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Last run', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Status', 'perforks-workflow-automations' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'perforks-workflow-automations' ) . '</span></th></tr></thead><tbody>';
			foreach ( $recipes as $r ) {
				$next  = AutoAny_Recipes::next_run( $r['id'] );
				$last  = AutoAny_Log::last_for( $r['id'] );
				$steps = array();
				foreach ( $r['data']['steps'] as $s ) {
					$def     = AutoAny_Registry::get_action( $s['action'] );
					$steps[] = $def ? $def['label'] : $s['action'];
				}
				$edit = admin_url( 'admin.php?page=perforks-workflow-automations-edit&recipe=' . $r['id'] );
				echo '<tr><td><strong><a href="' . esc_url( $edit ) . '">' . esc_html( $r['name'] ) . '</a></strong></td>';
				echo '<td>' . esc_html( AutoAny_Recipes::describe_trigger( $r ) ) . '</td>';
				echo '<td>' . esc_html( implode( ' → ', $steps ) ) . '</td>';
				echo '<td>' . esc_html( $next ? wp_date( 'Y-m-d H:i', $next ) : '—' ) . '</td>';
				echo '<td>' . ( $last ? self::badge( $last['status'] ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations-log&run=' . (int) $last['id'] ) ) . '">' . esc_html( self::local( $last['started_at'] ) ) . '</a>' : '—' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
				echo '<td>' . self::badge( $r['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
				$needs = AutoAny_Templates::needs( $r['data'] )['needs'];
				if ( $needs ) {
					/* translators: %s: plugin names. */
					echo ' <span class="autoany-badge autoany-failed">' . esc_html( sprintf( __( 'Needs %s', 'perforks-workflow-automations' ), implode( ', ', $needs ) ) ) . '</span>';
				}
				if ( isset( $r['trusted'] ) && ! $r['trusted'] ) {
					echo ' <span class="autoany-badge autoany-failed" title="' . esc_attr( __( 'This recipe was not saved on this screen, or the site\'s security keys changed. Open it, review it and save it to use it again.', 'perforks-workflow-automations' ) ) . '">' . esc_html__( 'Needs review', 'perforks-workflow-automations' ) . '</span>';
				}
				echo '</td><td class="autoany-actions">';
				if ( 'publish' === $r['status'] ) {
					self::action_button( $r['id'], 'run', __( 'Run now', 'perforks-workflow-automations' ), 'button-primary' );
					self::action_button( $r['id'], 'pause', __( 'Pause', 'perforks-workflow-automations' ) );
				} else {
					self::action_button( $r['id'], 'activate', __( 'Activate', 'perforks-workflow-automations' ), 'button-primary' );
				}
				self::action_button( $r['id'], 'duplicate', __( 'Duplicate', 'perforks-workflow-automations' ) );
				self::action_button( $r['id'], 'delete', __( 'Delete', 'perforks-workflow-automations' ), 'button-link-delete', __( 'Delete this recipe? Its history is kept until the log cleanup.', 'perforks-workflow-automations' ) );
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
		} else {
			echo '<p class="autoany-empty">' . esc_html__( 'No recipes yet. Start from a template below or add your own.', 'perforks-workflow-automations' ) . '</p>';
		}

		// Suggestions for the plugins active on this site first, then the general templates, then the others.
		$groups = array(
			'suggested' => array(),
			'general'   => array(),
			'other'     => array(),
		);
		foreach ( $templates as $key => $t ) {
			$status = AutoAny_Templates::status( $t );
			$group  = ! $status['available'] ? 'other' : ( $status['plugin'] ? 'suggested' : 'general' );
			$groups[ $group ][ $key ] = $t + array( 'needs' => $status['needs'] );
		}
		$added  = AutoAny_Templates::added();
		$unseen = AutoAny_Templates::unseen();
		if ( $groups['suggested'] ) {
			echo '<h2>' . esc_html__( 'Suggested for this site', 'perforks-workflow-automations' ) . '</h2><p>' . esc_html__( 'Ready-made recipes for the plugins active on this site. The list follows the plugins you add or remove. Templates are added paused, so you can review them before they run.', 'perforks-workflow-automations' ) . '</p>';
			self::template_cards( $groups['suggested'], $added, $unseen );
		}
		echo '<h2>' . esc_html( $groups['suggested'] ? __( 'More templates', 'perforks-workflow-automations' ) : __( 'Start from a template', 'perforks-workflow-automations' ) ) . '</h2>';
		if ( ! $groups['suggested'] ) {
			echo '<p>' . esc_html__( 'Templates are added paused, so you can review them before they run.', 'perforks-workflow-automations' ) . '</p>';
		}
		self::template_cards( $groups['general'], $added, array() );
		if ( $groups['other'] ) {
			/* translators: %d: number of templates. */
			echo '<details class="autoany-more-templates"><summary>' . esc_html( sprintf( _n( '%d template for plugins that are not active', '%d templates for plugins that are not active', count( $groups['other'] ), 'perforks-workflow-automations' ), count( $groups['other'] ) ) ) . '</summary>';
			self::template_cards( $groups['other'], $added, array() );
			echo '</details>';
		}
		echo '</div>';
		AutoAny_Templates::mark_seen(); // The administrator has now seen the suggestions: the "new" notice goes away.
	}

	/**
	 * Template cards.
	 *
	 * @param array    $templates Templates (with their "needs").
	 * @param string[] $added     Keys already added.
	 * @param string[] $unseen    Keys not seen before.
	 */
	private static function template_cards( array $templates, array $added, array $unseen ) {
		echo '<div class="autoany-templates">';
		foreach ( $templates as $key => $t ) {
			$available = ! $t['needs'];
			echo '<div class="autoany-card' . ( $available ? '' : ' is-disabled' ) . '"><h3>' . esc_html( $t['name'] );
			if ( in_array( $key, $unseen, true ) ) {
				echo ' <span class="autoany-badge autoany-success">' . esc_html__( 'New', 'perforks-workflow-automations' ) . '</span>';
			}
			echo '</h3><p>' . esc_html( $t['description'] ) . '</p>';
			if ( $available ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( 'autoany_add_template' );
				echo '<input type="hidden" name="action" value="autoany_add_template"><input type="hidden" name="template" value="' . esc_attr( $key ) . '">';
				submit_button( in_array( $key, $added, true ) ? __( 'Add again', 'perforks-workflow-automations' ) : __( 'Add', 'perforks-workflow-automations' ), 'secondary', '', false ); // No name, so no repeated id="submit" on the page.
				if ( in_array( $key, $added, true ) ) {
					echo ' <span class="description">' . esc_html__( 'Already added', 'perforks-workflow-automations' ) . '</span>';
				}
				echo '</form>';
			} else {
				/* translators: %s: plugin names. */
				echo '<p class="description">' . esc_html( sprintf( __( 'Needs %s.', 'perforks-workflow-automations' ), implode( ', ', $t['needs'] ) ) ) . '</p>';
			}
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * Notices on the Plugins screen, the Dashboard and this plugin's screens:
	 * - active recipes that will fail because a plugin they use is no longer active;
	 * - new suggested recipes after a plugin was activated (until they are seen or dismissed).
	 */
	public static function site_notices() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		$ours   = false !== strpos( $id, 'perforks-workflow-automations' );
		if ( ! $ours && ! in_array( $id, array( 'plugins', 'dashboard' ), true ) ) {
			return;
		}
		if ( ! AutoAny_DB::ready() ) {
			$missing = AutoAny_DB::missing();
			$error   = (string) get_option( 'autoany_db_error', '' );
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Perforks Workflow Automations:', 'perforks-workflow-automations' ) . '</strong> '
				. esc_html(
					sprintf(
						/* translators: %s: table names. */
						__( 'The plugin could not create its database tables (%s), so no recipe runs and nothing is logged. Check that the database user may create tables; the plugin tries again on every page load.', 'perforks-workflow-automations' ),
						implode( ', ', $missing )
					)
				)
				. ( '' !== $error ? ' ' . esc_html(
					/* translators: %s: database error. */
					sprintf( __( 'Database error: %s', 'perforks-workflow-automations' ), $error )
				) : '' )
				. '</p></div>';
		}
		$broken = array();
		foreach ( AutoAny_Recipes::all() as $r ) {
			if ( 'publish' !== $r['status'] ) {
				continue;
			}
			$needs = AutoAny_Templates::needs( $r['data'] )['needs'];
			if ( $needs ) {
				$broken[] = '<a href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations-edit&recipe=' . (int) $r['id'] ) ) . '">' . esc_html( $r['name'] ) . '</a> (' . esc_html( implode( ', ', $needs ) ) . ')';
			}
		}
		if ( $broken ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Perforks Workflow Automations:', 'perforks-workflow-automations' ) . '</strong> ' . esc_html( _n( 'This active recipe uses a plugin that is not active, so it will fail until the plugin is back or the recipe is changed:', 'These active recipes use a plugin that is not active, so they will fail until the plugin is back or the recipes are changed:', count( $broken ), 'perforks-workflow-automations' ) ) . ' ' . implode( '; ', $broken ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each item escaped above.
		}
		if ( 'toplevel_page_perforks-workflow-automations' === $id ) {
			return; // The suggestions are on this screen.
		}
		$unseen = AutoAny_Templates::unseen();
		if ( $unseen && 'dashboard' !== $id ) { // On the Plugins screen and this plugin's other screens, not on the Dashboard.
			echo '<div class="notice notice-info"><p><strong>' . esc_html__( 'Perforks Workflow Automations:', 'perforks-workflow-automations' ) . '</strong> ';
			/* translators: %d: number of suggested recipes. */
			echo esc_html( sprintf( _n( '%d new ready-made recipe fits the plugins on this site.', '%d new ready-made recipes fit the plugins on this site.', count( $unseen ), 'perforks-workflow-automations' ), count( $unseen ) ) );
			echo ' <a class="button button-small" href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations' ) ) . '">' . esc_html__( 'See them', 'perforks-workflow-automations' ) . '</a> ';
			echo '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=autoany_suggestions_seen' ), 'autoany_suggestions_seen' ) ) . '">' . esc_html__( 'Not now', 'perforks-workflow-automations' ) . '</a></p></div>';
		}
	}

	/**
	 * "Not now" on the suggestions notice.
	 */
	public static function handle_suggestions_seen() {
		self::guard();
		check_admin_referer( 'autoany_suggestions_seen' );
		AutoAny_Templates::mark_seen();
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Small form button for a recipe action.
	 *
	 * @param int    $id      Recipe.
	 * @param string $do      Action.
	 * @param string $label   Label.
	 * @param string $class   Button class.
	 * @param string $confirm Confirmation text.
	 */
	private static function action_button( $id, $do, $label, $class = '', $confirm = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $confirm ? ' data-autoany-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>';
		wp_nonce_field( 'autoany_recipe_action' );
		echo '<input type="hidden" name="action" value="autoany_recipe_action"><input type="hidden" name="recipe" value="' . (int) $id . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		echo '<button type="submit" class="button button-small ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Recipe editor: visual builder (assets/builder.js) on top of the JSON field the server validates.
	 */
	public static function page_edit() {
		if ( ! AutoAny_Hooks::scans() ) {
			AutoAny_Hooks::queue_changed( true ); // The hook suggestions of the editor come from this list.
		}
		$id     = isset( $_GET['recipe'] ) ? absint( $_GET['recipe'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only.
		$recipe = $id ? AutoAny_Recipes::get( $id ) : null;
		// The form kept after a failed save, only on the screen of the recipe it belongs to. A draft of another
		// recipe is left alone (it expires by itself), and a new recipe started from Discover is not replaced by it.
		$key     = 'autoany_draft_' . get_current_user_id();
		$draft   = get_transient( $key );
		$prefill = isset( $_GET['hook'] ) || isset( $_GET['step_hook'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only.
		if ( is_array( $draft ) && isset( $draft['recipe'], $draft['name'], $draft['json'] ) && (int) $draft['recipe'] === $id && ! ( 0 === $id && $prefill ) ) {
			delete_transient( $key );
		} else {
			$draft = false;
		}
		if ( $id && ! $recipe ) {
			$id = 0; // The recipe was deleted meanwhile (or the id is not a recipe): saving creates it again.
		}
		$name   = $draft ? $draft['name'] : ( $recipe ? $recipe['name'] : '' );
		$fresh  = $recipe ? null : self::prefill_from_hook();
		$json   = $draft ? $draft['json'] : wp_json_encode( $recipe ? $recipe['data'] : ( $fresh ? $fresh : AutoAny_Recipes::blank() ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		// After a failed save the Active box shows what was posted, not the stored status.
		$status = ( $draft && isset( $draft['active'] ) ) ? ( $draft['active'] ? 'publish' : 'draft' ) : ( $recipe ? $recipe['status'] : 'draft' );

		echo '<div class="wrap autoany"><h1>' . esc_html( $recipe ? __( 'Edit recipe', 'perforks-workflow-automations' ) : __( 'Add recipe', 'perforks-workflow-automations' ) ) . '</h1>';
		self::print_notice();
		if ( $recipe && isset( $recipe['trusted'] ) && ! $recipe['trusted'] ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'This recipe was not saved on this screen, or the site\'s security keys changed, so it does not run. Review it and save it to use it again.', 'perforks-workflow-automations' ) . '</p></div>';
		}
		echo '<form id="autoany-recipe-form" class="autoany-recipe-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'autoany_save_recipe' );
		echo '<input type="hidden" name="action" value="autoany_save_recipe"><input type="hidden" name="recipe" value="' . (int) $id . '">';
		echo '<p class="autoany-name"><label for="autoany-name"><strong>' . esc_html__( 'Name', 'perforks-workflow-automations' ) . '</strong></label><input id="autoany-name" type="text" class="large-text" name="name" required value="' . esc_attr( $name ) . '" placeholder="' . esc_attr__( 'e.g. Weekly updates with backup', 'perforks-workflow-automations' ) . '"></p>';
		// The visual builder mounts here and keeps the JSON field below in sync; without JavaScript the JSON field is the editor.
		echo '<div id="autoany-builder" class="autoany-builder"><p class="autoany-loading">' . esc_html__( 'Loading the builder…', 'perforks-workflow-automations' ) . '</p></div>';
		echo '<p class="autoany-json-fallback"><label for="autoany-json"><strong>' . esc_html__( 'Recipe (JSON)', 'perforks-workflow-automations' ) . '</strong></label><textarea id="autoany-json" name="json" rows="24" class="large-text code" spellcheck="false">' . esc_textarea( $json ) . '</textarea></p>';
		echo '<div class="autoany-savebar"><label><input type="checkbox" id="autoany-active" name="active" value="1" ' . checked( 'publish', $status, false ) . '> <strong>' . esc_html__( 'Active', 'perforks-workflow-automations' ) . '</strong></label>';
		echo '<label id="autoany-confirm" class="autoany-confirm"><input type="checkbox" name="confirm_dangerous" value="1"> ' . esc_html__( 'I understand that this recipe may update plugins, change settings or run other plugins\' actions on its own.', 'perforks-workflow-automations' ) . '</label>';
		submit_button( __( 'Save recipe', 'perforks-workflow-automations' ), 'primary', 'save', false );
		echo '</div></form>';
		echo '<details class="autoany-details autoany-ref-details"><summary>' . esc_html__( 'JSON reference (advanced)', 'perforks-workflow-automations' ) . '</summary><div class="autoany-edit-ref">';
		self::reference();
		echo '</div></details></div>';
	}

	/**
	 * Everything the visual builder needs: definitions without callbacks, and the lists it offers.
	 *
	 * @return array
	 */
	private static function builder_data() {
		$strip = function ( array $defs, array $keys ) {
			$out = array();
			foreach ( $defs as $id => $def ) {
				$item = array(
					'id'        => $id,
					'available' => AutoAny_Registry::available( $def ),
				);
				foreach ( $keys as $key ) {
					$item[ $key ] = isset( $def[ $key ] ) ? $def[ $key ] : null;
				}
				$item['fields'] = (object) $item['fields'];
				$out[]          = $item;
			}
			return $out;
		};

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = array();
		foreach ( get_plugins() as $file => $data ) {
			if ( plugin_basename( AUTOANY_FILE ) !== $file ) {
				$plugins[] = array(
					'value' => $file,
					'label' => $data['Name'],
				);
			}
		}
		$themes = array();
		foreach ( wp_get_themes() as $slug => $theme ) {
			$themes[] = array(
				'value' => $slug,
				'label' => $theme->get( 'Name' ),
			);
		}
		$cron = array();
		foreach ( AutoAny_Discovery::cron_events() as $e ) {
			$cron[] = array(
				'value' => $e['hook'],
				'label' => $e['hook'] . ' — ' . ( $e['owners'] ? implode( ', ', $e['owners'] ) : __( 'inactive plugin', 'perforks-workflow-automations' ) ) . ' (' . $e['schedule'] . ')',
			);
		}
		$hooks = array();
		foreach ( AutoAny_Discovery::recorded_by_plugin() as $plugin => $list ) {
			foreach ( $list as $hook ) {
				$hooks[] = array(
					'value' => $hook,
					'label' => $plugin,
				);
			}
		}
		$abilities = array();
		if ( function_exists( 'wp_get_abilities' ) ) {
			foreach ( wp_get_abilities() as $ability ) {
				$abilities[] = array(
					'value'       => $ability->get_name(),
					'label'       => $ability->get_label(),
					'description' => $ability->get_description(),
					'schema'      => $ability->get_input_schema(),
				);
			}
		}
		$post_types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt ) {
			if ( 'attachment' !== $pt->name ) {
				$post_types[] = array(
					'value' => $pt->name,
					'label' => $pt->labels->singular_name,
				);
			}
		}
		global $wp_locale;
		$weekdays = array();
		for ( $d = 0; $d < 7; $d++ ) {
			$weekdays[] = array(
				'value' => (string) $d,
				'label' => $wp_locale->get_weekday( $d ),
			);
		}
		$statuses = array();
		if ( function_exists( 'wc_get_order_statuses' ) ) {
			foreach ( wc_get_order_statuses() as $key => $label ) {
				$statuses[] = array(
					'value' => preg_replace( '/^wc-/', '', $key ),
					'label' => $label,
				);
			}
		}
		$forms = array();
		if ( class_exists( 'WPCF7_ContactForm' ) ) {
			foreach ( get_posts(
				array(
					'post_type'      => 'wpcf7_contact_form',
					'posts_per_page' => 100,
					'no_found_rows'  => true,
				)
			) as $form ) {
				$forms[] = array(
					'value' => (string) $form->ID,
					'label' => $form->post_title,
				);
			}
		}

		$post_statuses = array();
		foreach ( get_post_stati( array( 'show_in_admin_status_list' => true ), 'objects' ) as $status ) {
			$post_statuses[] = array(
				'value' => $status->name,
				'label' => $status->label,
			);
		}
		$roles = array();
		foreach ( wp_roles()->get_names() as $role => $name ) {
			$roles[] = array(
				'value' => $role,
				'label' => translate_user_role( $name ),
			);
		}
		$taxonomies = array();
		foreach ( get_taxonomies( array( 'show_ui' => true ), 'objects' ) as $tax ) {
			$taxonomies[] = array(
				'value' => $tax->name,
				'label' => $tax->labels->singular_name,
			);
		}
		$rest_routes = array();
		foreach ( array_keys( rest_get_server()->get_routes() ) as $route ) {
			$shown = self::route_template( $route );
			if ( '' !== $shown && '/' !== $shown && 0 !== strpos( $shown, '/perforks-workflow-automations' ) && ! isset( $rest_routes[ $shown ] ) && count( $rest_routes ) < 600 ) {
				$rest_routes[ $shown ] = array(
					'value' => $shown,
					'label' => $shown,
				);
			}
		}
		$rest_routes = array_values( $rest_routes );
		$wpforms = array();
		if ( function_exists( 'wpforms' ) ) {
			foreach ( get_posts(
				array(
					'post_type'      => 'wpforms',
					'posts_per_page' => 100,
					'no_found_rows'  => true,
				)
			) as $form ) {
				$wpforms[] = array(
					'value' => (string) $form->ID,
					'label' => $form->post_title,
				);
			}
		}
		$mammoth = array();
		if ( class_exists( 'Mammoth_Forms' ) && method_exists( 'Mammoth_Forms', 'all' ) ) {
			foreach ( (array) Mammoth_Forms::all() as $form ) {
				$mammoth[] = array(
					'value' => (string) $form['id'],
					'label' => (string) $form['title'],
				);
			}
		}

		$menus = array();
		foreach ( wp_get_nav_menus() as $menu ) {
			$menus[] = array(
				'value' => (string) $menu->term_id,
				'label' => $menu->name,
			);
		}
		$page_templates = array(
			array(
				'value' => 'default',
				'label' => __( 'Default template', 'perforks-workflow-automations' ),
			),
		);
		foreach ( wp_get_theme()->get_page_templates() as $file => $name ) {
			$page_templates[] = array(
				'value' => (string) $file,
				'label' => (string) $name,
			);
		}

		return array(
			'triggers'  => $strip( AutoAny_Registry::triggers(), array( 'label', 'group', 'kind', 'fields', 'tokens', 'requires_label' ) ),
			'actions'   => $strip( AutoAny_Registry::actions(), array( 'label', 'group', 'fields', 'requires_label', 'dangerous' ) ),
			'lists'     => array(
				'plugins'        => $plugins,
				'themes'         => $themes,
				'cron_events'    => $cron,
				'hooks'          => $hooks,
				'abilities'      => $abilities,
				'post_types'     => $post_types,
				'weekdays'       => $weekdays,
				'order_statuses' => $statuses,
				'cf7_forms'      => $forms,
				'post_statuses'  => $post_statuses,
				'roles'          => $roles,
				'taxonomies'     => $taxonomies,
				'rest_routes'    => $rest_routes,
				'wpforms_forms'  => $wpforms,
				'mammoth_forms'  => $mammoth,
				'menus'          => $menus,
				'page_templates' => $page_templates,
			),
			'tokens'    => array( 'site.name', 'site.url', 'site.admin_email', 'date.now', 'date.date', 'date.time', 'recipe.name' ),
			'discover'  => admin_url( 'admin.php?page=perforks-workflow-automations-discover' ),
			'test'      => array(
				'url'   => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'autoany_test' ),
			),
			'hooksApi'  => array(
				'url'   => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'autoany_hooks' ),
			),
			'timezone'  => wp_timezone_string(),
		);
	}

	/**
	 * A REST route pattern as a readable suggestion: "/wp/v2/posts/(?P<id>[\d]+)" becomes "/wp/v2/posts/{id}".
	 *
	 * @param string $route Route pattern.
	 * @return string Readable route, or '' when the pattern has other regex parts left.
	 */
	private static function route_template( $route ) {
		$route = (string) $route;
		$len   = strlen( $route );
		$out   = '';
		$i     = 0;
		while ( $i < $len ) {
			if ( '(?P<' !== substr( $route, $i, 4 ) ) {
				$out .= $route[ $i ];
				++$i;
				continue;
			}
			$end = strpos( $route, '>', $i + 4 );
			if ( false === $end ) {
				return '';
			}
			$name = substr( $route, $i + 4, $end - $i - 4 );
			if ( ! preg_match( '/^\w+$/', $name ) ) {
				return '';
			}
			// Walk to the ")" that closes this group: count nested groups, skip escapes and [...] classes.
			$depth = 1;
			$j     = $end + 1;
			$class = false;
			while ( $j < $len && $depth > 0 ) {
				$c = $route[ $j ];
				if ( '\\' === $c ) {
					$j += 2;
					continue;
				}
				if ( $class ) {
					$class = ']' !== $c;
				} elseif ( '[' === $c ) {
					$class = true;
					if ( isset( $route[ $j + 1 ] ) && '^' === $route[ $j + 1 ] ) {
						++$j;
					}
					if ( isset( $route[ $j + 1 ] ) && ']' === $route[ $j + 1 ] ) {
						++$j; // A "]" first in a class is a literal.
					}
				} elseif ( '(' === $c ) {
					++$depth;
				} elseif ( ')' === $c ) {
					--$depth;
				}
				++$j;
			}
			if ( $depth > 0 ) {
				return '';
			}
			$out .= '{' . $name . '}';
			$i    = $j;
		}
		// Anything regex-like left (optional parts, quantifiers…) cannot be offered as a plain route.
		return preg_match( '/[()\[\]\\\\*+|^$?]/', $out ) ? '' : $out;
	}

	/**
	 * The {{trigger.…}} names a hook's arguments get at run time: the same rule as AutoAny_Hooks::arg_names().
	 * Empty, repeated or reserved names (args, hook, manual, by, or starting with "_") become arg1, arg2…
	 *
	 * @param array $raw Documented parameter names, in order.
	 * @return string[]
	 */
	private static function hook_token_names( array $raw ) {
		$names = array();
		foreach ( array_values( $raw ) as $i => $param ) {
			$name = sanitize_key( (string) $param );
			if ( '' === $name || in_array( $name, array( 'args', 'hook', 'manual', 'by' ), true ) || '_' === $name[0] || preg_match( '/^arg\d+$/', $name ) || in_array( $name, $names, true ) ) {
				$name = 'arg' . ( $i + 1 );
			}
			$names[] = $name;
		}
		return $names;
	}

	/**
	 * Whether a run can be run again: it ended, and it holds the trigger data it ran with (a note row about
	 * dropped events does not).
	 *
	 * @param array $run Run from AutoAny_Log::get_run().
	 * @return bool
	 */
	private static function can_rerun( array $run ) {
		return in_array( $run['status'], array( 'success', 'failed', 'skipped', 'cancelled' ), true )
			&& isset( $run['context']['trigger'] ) && is_array( $run['context']['trigger'] );
	}

	/**
	 * Reference of triggers, actions and tokens next to the editor.
	 */
	private static function reference() {
		echo '<h2>' . esc_html__( 'Format', 'perforks-workflow-automations' ) . '</h2><pre class="autoany-pre">' . esc_html(
			'{
  "trigger": { "id": "core/schedule", "args": { "mode": "interval", "every": 3, "unit": "days", "start": "2026-12-01 04:00" } },
  "conditions": { "match": "all", "rules": [ { "left": "{{trigger.post.type}}", "op": "eq", "right": "page" } ] },
  "steps": [ { "action": "wordfence/scan", "args": {} } ],
  "notify": { "on": "inherit", "emails": "me@example.com" }
}'
		) . '</pre>';
		echo '<p class="description">' . esc_html__( 'Tokens: {{site.name}}, {{site.url}}, {{site.admin_email}}, {{date.now}}, {{trigger.…}}, {{steps.0.message}}. notify.on: inherit | failure | always | never. Condition ops: eq, neq, contains, not_contains, gt, lt, empty, not_empty.', 'perforks-workflow-automations' ) . '</p>';

		foreach ( array(
			'triggers' => AutoAny_Registry::triggers(),
			'actions'  => AutoAny_Registry::actions(),
		) as $kind => $defs ) {
			echo '<h2>' . esc_html( 'triggers' === $kind ? __( 'Triggers', 'perforks-workflow-automations' ) : __( 'Actions', 'perforks-workflow-automations' ) ) . '</h2>';
			$groups = array();
			foreach ( $defs as $id => $def ) {
				$groups[ $def['group'] ][ $id ] = $def;
			}
			foreach ( $groups as $group => $items ) {
				echo '<h3>' . esc_html( $group ) . '</h3><ul class="autoany-ref">';
				foreach ( $items as $id => $def ) {
					$available = AutoAny_Registry::available( $def );
					echo '<li class="' . ( $available ? '' : 'is-disabled' ) . '"><code>' . esc_html( $id ) . '</code> ' . esc_html( $def['label'] );
					if ( ! $available ) {
						/* translators: %s: plugin name. */
						echo ' <em>(' . esc_html( sprintf( __( 'needs %s', 'perforks-workflow-automations' ), $def['requires_label'] ) ) . ')</em>';
					}
					if ( $def['fields'] ) {
						$fields = array();
						foreach ( $def['fields'] as $key => $f ) {
							$fields[] = $key . ( isset( $f['options'] ) ? ' [' . implode( '|', array_keys( $f['options'] ) ) . ']' : '' );
						}
						/* translators: %s: comma-separated list of argument names. */
						echo '<br><small>' . esc_html( sprintf( __( 'Arguments: %s', 'perforks-workflow-automations' ), implode( ', ', $fields ) ) ) . '</small>';
					}
					if ( ! empty( $def['tokens'] ) ) {
						/* translators: %s: comma-separated list of tokens. */
						echo '<br><small>' . esc_html( sprintf( __( 'Tokens: %s', 'perforks-workflow-automations' ), implode( ', ', $def['tokens'] ) ) ) . '</small>';
					}
					echo '</li>';
				}
				echo '</ul>';
			}
		}
	}

	/**
	 * Logs: every run of every recipe, what happened and why; a summary per recipe; one run step by step.
	 */
	public static function page_log() {
		$run_id = isset( $_GET['run'] ) ? absint( $_GET['run'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only.
		echo '<div class="wrap autoany"><h1>' . esc_html__( 'Logs', 'perforks-workflow-automations' ) . '</h1>';
		self::print_notice();
		self::cron_warning();

		if ( $run_id ) {
			$run = AutoAny_Log::get_run( $run_id );
			if ( ! $run ) {
				echo '<p>' . esc_html__( 'Run not found.', 'perforks-workflow-automations' ) . '</p></div>';
				return;
			}
			$recipe = AutoAny_Recipes::get( (int) $run['recipe_id'] );
			echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations-log' ) ) . '">← ' . esc_html__( 'All runs', 'perforks-workflow-automations' ) . '</a> · <a href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations-log&recipe=' . (int) $run['recipe_id'] ) ) . '">' . esc_html__( 'All runs of this recipe', 'perforks-workflow-automations' ) . '</a></p>';
			echo '<h2>' . esc_html( $recipe ? $recipe['name'] : '#' . $run['recipe_id'] ) . ' ' . self::badge( $run['status'] ) . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
			echo '<p>' . esc_html( $run['trigger_label'] ) . ' · ' . esc_html( self::local( $run['started_at'] ) ) . ' → ' . esc_html( self::local( $run['finished_at'] ) ) . '</p>';
			if ( $recipe && self::can_rerun( $run ) ) {
				if ( 'publish' === $recipe['status'] ) {
					echo '<form method="post" class="autoany-rerun" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-autoany-confirm="' . esc_attr__( 'Run this recipe again now, with the same trigger data? Its steps will really run.', 'perforks-workflow-automations' ) . '">';
					wp_nonce_field( 'autoany_rerun' );
					echo '<input type="hidden" name="action" value="autoany_rerun"><input type="hidden" name="run" value="' . (int) $run['id'] . '">';
					echo '<button type="submit" class="button">' . esc_html__( 'Run again with the same data', 'perforks-workflow-automations' ) . '</button> <span class="description">' . esc_html__( 'Uses the recipe as it is now; data such as an order is read again.', 'perforks-workflow-automations' ) . '</span></form>';
				} else {
					echo '<p class="description">' . esc_html__( 'Activate the recipe to run it again.', 'perforks-workflow-automations' ) . '</p>';
				}
			}
			if ( $run['error'] ) {
				echo '<h3>' . esc_html( 'failed' === $run['status'] ? __( 'Why it failed', 'perforks-workflow-automations' ) : __( 'Reason', 'perforks-workflow-automations' ) ) . '</h3><pre class="autoany-pre autoany-error">' . esc_html( $run['error'] ) . '</pre>';
			}
			echo '<div class="autoany-table-wrap"><table class="widefat striped"><thead><tr><th>#</th><th>' . esc_html__( 'Action', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Result', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Message', 'perforks-workflow-automations' ) . '</th><th>' . esc_html_x( 'ms', 'milliseconds column header', 'perforks-workflow-automations' ) . '</th></tr></thead><tbody>';
			foreach ( AutoAny_Log::steps( $run_id ) as $s ) {
				$def = AutoAny_Registry::get_action( $s['action'] );
				echo '<tr><td>' . ( (int) $s['step_index'] + 1 ) . '</td><td>' . esc_html( $def ? $def['label'] : $s['action'] ) . '</td><td>' . self::badge( $s['status'] ) . '</td><td>' . esc_html( $s['message'] ) . '</td><td>' . (int) $s['duration_ms'] . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes; ints cast.
			}
			echo '</tbody></table></div><h3>' . esc_html__( 'Data', 'perforks-workflow-automations' ) . '</h3><pre class="autoany-pre">' . esc_html( wp_json_encode( $run['context'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) . '</pre></div>';
			return;
		}

		$statuses = array(
			''          => __( 'All results', 'perforks-workflow-automations' ),
			'success'   => __( 'Succeeded', 'perforks-workflow-automations' ),
			'failed'    => __( 'Failed', 'perforks-workflow-automations' ),
			'skipped'   => __( 'Skipped', 'perforks-workflow-automations' ),
			'cancelled' => __( 'Cancelled', 'perforks-workflow-automations' ),
			'waiting'   => __( 'Waiting', 'perforks-workflow-automations' ),
			'running'   => __( 'Running', 'perforks-workflow-automations' ),
			'queued'    => __( 'Queued', 'perforks-workflow-automations' ),
		);
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters of a list.
		$f_recipe = isset( $_GET['recipe'] ) ? absint( $_GET['recipe'] ) : 0;
		$f_status = isset( $_GET['result'] ) ? sanitize_key( wp_unslash( $_GET['result'] ) ) : '';
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		if ( ! isset( $statuses[ $f_status ] ) ) {
			$f_status = '';
		}
		$per     = 50;
		$total   = AutoAny_Log::count( $f_recipe, $f_status );
		$pages   = max( 1, (int) ceil( $total / $per ) );
		$paged   = min( $paged, $pages );
		$recipes = array();
		foreach ( AutoAny_Recipes::all() as $r ) {
			$recipes[ (int) $r['id'] ] = $r['name'];
		}
		$name = function ( $rid ) use ( $recipes ) {
			/* translators: %d: recipe id. */
			return isset( $recipes[ $rid ] ) ? $recipes[ $rid ] : sprintf( __( 'Deleted recipe #%d', 'perforks-workflow-automations' ), $rid );
		};
		$keep = (int) AutoAny_Settings::get( 'log_days' );

		// Per recipe.
		$summary = AutoAny_Log::summary();
		if ( ! $summary ) {
			echo '<p>' . esc_html__( 'Nothing has run yet.', 'perforks-workflow-automations' ) . '</p></div>';
			return;
		}
		echo '<h2>' . esc_html__( 'Per recipe', 'perforks-workflow-automations' ) . '</h2>';
		/* translators: %d: number of days. */
		echo '<p class="description">' . esc_html( sprintf( _n( 'Runs of the last %d day (change it in Settings).', 'Runs of the last %d days (change it in Settings).', max( 1, $keep ), 'perforks-workflow-automations' ), max( 1, $keep ) ) ) . '</p>';
		echo '<div class="autoany-table-wrap"><table class="widefat striped autoany-table"><thead><tr><th>' . esc_html__( 'Recipe', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Runs', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Succeeded', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Failed', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Skipped', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Last run', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Last failure and why', 'perforks-workflow-automations' ) . '</th></tr></thead><tbody>';
		// Recipes that were deleted are counted together on one line.
		$gone = array(
			'counts'       => array(),
			'total'        => 0,
			'last'         => null,
			'last_failure' => null,
		);
		foreach ( $summary as $rid => $row ) {
			if ( isset( $recipes[ $rid ] ) ) {
				continue;
			}
			foreach ( $row['counts'] as $st => $n ) {
				$gone['counts'][ $st ] = ( isset( $gone['counts'][ $st ] ) ? $gone['counts'][ $st ] : 0 ) + $n;
			}
			$gone['total'] += $row['total'];
			unset( $summary[ $rid ] );
		}
		foreach ( $summary as $rid => $row ) {
			$c    = $row['counts'];
			$link = admin_url( 'admin.php?page=perforks-workflow-automations-log&recipe=' . (int) $rid );
			echo '<tr><td><a href="' . esc_url( $link ) . '"><strong>' . esc_html( $name( $rid ) ) . '</strong></a></td>';
			echo '<td>' . (int) $row['total'] . '</td>';
			echo '<td>' . ( isset( $c['success'] ) ? '<a href="' . esc_url( $link . '&result=success' ) . '">' . (int) $c['success'] . '</a>' : '0' ) . '</td>';
			echo '<td>' . ( isset( $c['failed'] ) ? '<a href="' . esc_url( $link . '&result=failed' ) . '"><strong class="autoany-text-failed">' . (int) $c['failed'] . '</strong></a>' : '0' ) . '</td>';
			echo '<td>' . ( isset( $c['skipped'] ) ? '<a href="' . esc_url( $link . '&result=skipped' ) . '">' . (int) $c['skipped'] . '</a>' : '0' ) . '</td>';
			$last = $row['last'];
			echo '<td>' . ( $last ? self::badge( $last['status'] ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations-log&run=' . (int) $last['id'] ) ) . '">' . esc_html( self::local( $last['started_at'] ) ) . '</a>' : '—' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
			$fail = $row['last_failure'];
			echo '<td>' . ( $fail ? '<a href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations-log&run=' . (int) $fail['id'] ) ) . '">' . esc_html( self::local( $fail['started_at'] ) ) . '</a>: ' . esc_html( wp_trim_words( (string) $fail['error'], 20 ) ) : '—' ) . '</td></tr>';
		}
		if ( $gone['total'] ) {
			$g = $gone['counts'];
			echo '<tr><td><em>' . esc_html__( 'Recipes that were deleted', 'perforks-workflow-automations' ) . '</em></td><td>' . (int) $gone['total'] . '</td><td>' . (int) ( isset( $g['success'] ) ? $g['success'] : 0 ) . '</td><td>' . (int) ( isset( $g['failed'] ) ? $g['failed'] : 0 ) . '</td><td>' . (int) ( isset( $g['skipped'] ) ? $g['skipped'] : 0 ) . '</td><td>—</td><td>—</td></tr>';
		}
		echo '</tbody></table></div>';

		// Filters.
		echo '<h2>' . esc_html__( 'All runs', 'perforks-workflow-automations' ) . '</h2>';
		echo '<form method="get" class="autoany-log-filters"><input type="hidden" name="page" value="perforks-workflow-automations-log">';
		echo '<label class="screen-reader-text" for="autoany-f-recipe">' . esc_html__( 'Recipe', 'perforks-workflow-automations' ) . '</label><select id="autoany-f-recipe" name="recipe"><option value="0">' . esc_html__( 'All recipes', 'perforks-workflow-automations' ) . '</option>';
		foreach ( array_keys( $summary ) as $rid ) {
			echo '<option value="' . (int) $rid . '"' . selected( $f_recipe, (int) $rid, false ) . '>' . esc_html( $name( $rid ) ) . '</option>';
		}
		echo '</select> <label class="screen-reader-text" for="autoany-f-result">' . esc_html__( 'Result', 'perforks-workflow-automations' ) . '</label><select id="autoany-f-result" name="result">';
		foreach ( $statuses as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $f_status, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <button type="submit" class="button">' . esc_html__( 'Filter', 'perforks-workflow-automations' ) . '</button>';
		if ( $f_recipe || '' !== $f_status ) {
			echo ' <a href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations-log' ) ) . '">' . esc_html__( 'Clear', 'perforks-workflow-automations' ) . '</a>';
		}
		echo '</form>';

		$runs = AutoAny_Log::find( $f_recipe, $f_status, $per, ( $paged - 1 ) * $per );
		if ( ! $runs ) {
			echo '<p>' . esc_html__( 'No runs match these filters.', 'perforks-workflow-automations' ) . '</p></div>';
			return;
		}
		echo '<div class="autoany-table-wrap"><table class="widefat striped autoany-table"><thead><tr><th>' . esc_html__( 'Started', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Recipe', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Trigger', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Result', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'What happened and why', 'perforks-workflow-automations' ) . '</th></tr></thead><tbody>';
		foreach ( $runs as $run ) {
			$rid = (int) $run['recipe_id'];
			echo '<tr><td><a href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations-log&run=' . (int) $run['id'] ) ) . '">' . esc_html( self::local( $run['started_at'] ) ) . '</a></td><td>' . esc_html( $name( $rid ) ) . '</td><td>' . esc_html( $run['trigger_label'] ) . '</td><td>' . self::badge( $run['status'] ) . '</td><td>' . esc_html( self::run_reason( $run ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
		}
		echo '</tbody></table></div>';
		if ( $pages > 1 ) {
			$base = admin_url( 'admin.php?page=perforks-workflow-automations-log' . ( $f_recipe ? '&recipe=' . $f_recipe : '' ) . ( '' !== $f_status ? '&result=' . $f_status : '' ) );
			echo '<p class="autoany-pages">';
			if ( $paged > 1 ) {
				echo '<a class="button" href="' . esc_url( $base . '&paged=' . ( $paged - 1 ) ) . '">← ' . esc_html__( 'Newer', 'perforks-workflow-automations' ) . '</a> ';
			}
			/* translators: 1: page number, 2: number of pages. */
			echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'perforks-workflow-automations' ), $paged, $pages ) );
			if ( $paged < $pages ) {
				echo ' <a class="button" href="' . esc_url( $base . '&paged=' . ( $paged + 1 ) ) . '">' . esc_html__( 'Older', 'perforks-workflow-automations' ) . ' →</a>';
			}
			echo '</p>';
		}
		echo '</div>';
	}

	/**
	 * One line on what a run did, or why it did not: the error for a failed, skipped or cancelled run, the last
	 * step's message for a run that succeeded.
	 *
	 * @param array $run Run row.
	 * @return string
	 */
	private static function run_reason( array $run ) {
		$error = trim( (string) $run['error'] );
		switch ( $run['status'] ) {
			case 'failed':
			case 'skipped':
			case 'cancelled':
				if ( '' !== $error ) {
					return wp_trim_words( $error, 30 );
				}
				$steps = AutoAny_Log::step_summary( (int) $run['id'] );
				return '' !== $steps['message'] ? wp_trim_words( $steps['message'], 30 ) : __( 'No reason was recorded.', 'perforks-workflow-automations' );
			case 'success':
				$steps = AutoAny_Log::step_summary( (int) $run['id'] );
				if ( ! $steps['count'] ) {
					return __( 'Ran; the recipe has no steps.', 'perforks-workflow-automations' );
				}
				/* translators: 1: number of steps, 2: message of the last step. */
				return wp_trim_words( sprintf( _n( '%1$d step done. %2$s', '%1$d steps done. Last: %2$s', $steps['count'], 'perforks-workflow-automations' ), $steps['count'], $steps['message'] ), 30 );
			case 'waiting':
				return __( 'Waiting in a "Wait" step; it continues by itself.', 'perforks-workflow-automations' );
			case 'queued':
				return __( 'In the queue; it starts within a minute.', 'perforks-workflow-automations' );
			case 'running':
				return __( 'Running now.', 'perforks-workflow-automations' );
		}
		return $error;
	}

	/**
	 * Discover: what every installed plugin offers for automation.
	 */
	public static function page_discover() {
		echo '<div class="wrap autoany"><h1>' . esc_html__( 'Discover', 'perforks-workflow-automations' ) . '</h1>';
		self::print_notice();
		echo '<p>' . esc_html__( 'Everything below comes from the plugins installed on this site. Use the names in recipes with the "Any plugin" triggers and actions.', 'perforks-workflow-automations' ) . '</p>';

		// Every hook in the code of WordPress, the plugins and the theme.
		self::discover_code_hooks();

		// Hook recorder.
		$left = AutoAny_Discovery::recording_left();
		echo '<h2>' . esc_html__( '1. Events of any plugin (record them)', 'perforks-workflow-automations' ) . '</h2><p>' . esc_html__( 'Start recording, then do the thing you want to automate once (submit a form, complete an order, approve a booking…). Every action hook that plugins fire meanwhile appears here and can be used with the trigger "When any hook of any plugin runs".', 'perforks-workflow-automations' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'autoany_recording' );
		echo '<input type="hidden" name="action" value="autoany_recording">';
		if ( $left ) {
			$minutes = (int) ceil( $left / 60 );
			/* translators: %d: minutes. */
			echo '<p><strong>' . esc_html( sprintf( _n( 'Recording… %d minute left.', 'Recording… %d minutes left.', $minutes, 'perforks-workflow-automations' ), $minutes ) ) . '</strong> ';
			echo '<button class="button" name="do" value="stop">' . esc_html__( 'Stop', 'perforks-workflow-automations' ) . '</button></p>';
		} else {
			echo '<p><button class="button button-primary" name="do" value="start">' . esc_html__( 'Record for 10 minutes', 'perforks-workflow-automations' ) . '</button> <button class="button" name="do" value="clear">' . esc_html__( 'Clear list', 'perforks-workflow-automations' ) . '</button></p>';
		}
		echo '</form>';
		$recorded = AutoAny_Discovery::recorded_by_plugin();
		if ( $recorded ) {
			foreach ( $recorded as $plugin => $hooks ) {
				echo '<details class="autoany-details"><summary><strong>' . esc_html( $plugin ) . '</strong> (' . count( $hooks ) . ')</summary><p>';
				foreach ( $hooks as $hook ) {
					// Each recorded hook starts a recipe with the trigger "When any hook of any plugin runs".
					echo '<a href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations-edit&hook=' . rawurlencode( $hook ) ) ) . '"><code>' . esc_html( $hook ) . '</code></a> ';
				}
				echo '</p></details>';
			}
		}

		// Cron events.
		echo '<h2>' . esc_html__( '2. Scheduled tasks of every plugin', 'perforks-workflow-automations' ) . '</h2><p>' . esc_html__( 'Use them with the action "Run a scheduled task of any plugin now" to run them on your own schedule (e.g. a sitemap rebuild, a sync or a backup task).', 'perforks-workflow-automations' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Task', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Plugin', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Its own schedule', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Next run', 'perforks-workflow-automations' ) . '</th></tr></thead><tbody>';
		foreach ( AutoAny_Discovery::cron_events() as $e ) {
			echo '<tr><td><code>' . esc_html( $e['hook'] ) . '</code></td><td>' . esc_html( $e['owners'] ? implode( ', ', $e['owners'] ) : __( '(inactive plugin)', 'perforks-workflow-automations' ) ) . '</td><td>' . esc_html( $e['schedule'] ) . '</td><td>' . esc_html( wp_date( 'Y-m-d H:i', $e['next'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';

		// Abilities.
		echo '<h2>' . esc_html__( '3. Abilities (WordPress 6.9+)', 'perforks-workflow-automations' ) . '</h2>';
		if ( function_exists( 'wp_get_abilities' ) ) {
			$abilities = wp_get_abilities();
			if ( $abilities ) {
				echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Ability', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Description', 'perforks-workflow-automations' ) . '</th></tr></thead><tbody>';
				foreach ( $abilities as $ability ) {
					echo '<tr><td><code>' . esc_html( $ability->get_name() ) . '</code></td><td>' . esc_html( $ability->get_label() . ' — ' . $ability->get_description() ) . '</td></tr>';
				}
				echo '</tbody></table>';
			} else {
				echo '<p>' . esc_html__( 'No plugin has registered abilities yet.', 'perforks-workflow-automations' ) . '</p>';
			}
		} else {
			echo '<p>' . esc_html__( 'This WordPress version has no Abilities API.', 'perforks-workflow-automations' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Discover: the hooks found in the code, with search and "use it" links.
	 */
	private static function discover_code_hooks() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only search form.
		$q      = isset( $_GET['hq'] ) ? sanitize_text_field( wp_unslash( $_GET['hq'] ) ) : '';
		$type   = isset( $_GET['ht'] ) ? sanitize_key( $_GET['ht'] ) : '';
		$source = isset( $_GET['hs'] ) ? sanitize_text_field( wp_unslash( $_GET['hs'] ) ) : '';
		$paged  = isset( $_GET['hp'] ) ? max( 1, absint( $_GET['hp'] ) ) : 1;
		// phpcs:enable
		$scans = AutoAny_Hooks::scans();
		if ( ! $scans ) {
			AutoAny_Hooks::queue_changed( true );
			$scans = AutoAny_Hooks::scans();
		}
		$total_hooks = array_sum( wp_list_pluck( $scans, 'count' ) );
		$busy        = array_filter(
			$scans,
			function ( $s ) {
				return 'done' !== $s['status'];
			}
		);

		echo '<h2 id="autoany-code-hooks">' . esc_html__( 'Every hook in the code', 'perforks-workflow-automations' ) . '</h2>';
		/* translators: %s: number of hooks. */
		echo '<p>' . esc_html( sprintf( __( 'Perforks Workflow Automations reads the code of WordPress, of every installed plugin and of the active theme, and lists every hook they fire: %s so far. Pick one to start a recipe when it runs ("action" hooks can also be run as a step). The list updates by itself when a plugin is added or updated.', 'perforks-workflow-automations' ), number_format_i18n( $total_hooks ) ) ) . '</p>';
		if ( $busy ) {
			/* translators: %d: number of sources. */
			echo '<p class="autoany-scan-busy"><span class="spinner is-active"></span> ' . esc_html( sprintf( _n( 'Reading the code of %d source in the background…', 'Reading the code of %d sources in the background…', count( $busy ), 'perforks-workflow-automations' ), count( $busy ) ) ) . '</p>';
		}

		echo '<details class="autoany-details"><summary>' . esc_html__( 'What was read', 'perforks-workflow-automations' ) . '</summary><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Source', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Version', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Hooks', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'Read', 'perforks-workflow-automations' ) . '</th></tr></thead><tbody>';
		foreach ( $scans as $key => $s ) {
			$when = 'done' === $s['status'] && $s['scanned'] ? wp_date( 'Y-m-d H:i', $s['scanned'] ) : ( 'running' === $s['status'] ? __( 'reading…', 'perforks-workflow-automations' ) : __( 'waiting…', 'perforks-workflow-automations' ) );
			echo '<tr><td>' . esc_html( $s['name'] ) . '</td><td>' . esc_html( $s['version'] ) . '</td><td><a href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations-discover&hs=' . rawurlencode( $key ) . '#autoany-code-hooks' ) ) . '">' . esc_html( number_format_i18n( $s['count'] ) ) . '</a></td><td>' . esc_html( $when ) . '</td></tr>';
		}
		echo '</tbody></table><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="autoany-inline-form">';
		wp_nonce_field( 'autoany_hook_scan' );
		echo '<input type="hidden" name="action" value="autoany_hook_scan"><button class="button">' . esc_html__( 'Read all the code again', 'perforks-workflow-automations' ) . '</button></form></details>';

		// Search form.
		echo '<form method="get" class="autoany-hook-search"><input type="hidden" name="page" value="perforks-workflow-automations-discover">';
		echo '<label class="screen-reader-text" for="autoany-hook-q">' . esc_html__( 'Search hooks', 'perforks-workflow-automations' ) . '</label><input type="search" id="autoany-hook-q" name="hq" value="' . esc_attr( $q ) . '" placeholder="' . esc_attr__( 'Search hooks: e.g. order paid, form submit, backup…', 'perforks-workflow-automations' ) . '" class="regular-text"> ';
		echo '<label class="screen-reader-text" for="autoany-hook-type">' . esc_html__( 'Hook type', 'perforks-workflow-automations' ) . '</label><select id="autoany-hook-type" name="ht"><option value="">' . esc_html__( 'Actions and filters', 'perforks-workflow-automations' ) . '</option><option value="action"' . selected( 'action', $type, false ) . '>' . esc_html__( 'Actions (something happened)', 'perforks-workflow-automations' ) . '</option><option value="filter"' . selected( 'filter', $type, false ) . '>' . esc_html__( 'Filters (a value is being prepared)', 'perforks-workflow-automations' ) . '</option></select> ';
		echo '<label class="screen-reader-text" for="autoany-hook-source">' . esc_html__( 'Source of the hook', 'perforks-workflow-automations' ) . '</label><select id="autoany-hook-source" name="hs"><option value="">' . esc_html__( 'Everything', 'perforks-workflow-automations' ) . '</option>';
		foreach ( $scans as $key => $s ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, $source, false ) . '>' . esc_html( $s['name'] ) . '</option>';
		}
		echo '</select> <button class="button">' . esc_html__( 'Search', 'perforks-workflow-automations' ) . '</button></form>';

		if ( '' === $q && '' === $source && '' === $type ) {
			return;
		}
		$per = 50;
		$res = AutoAny_Hooks::search( $q, $type, $source, $per, ( $paged - 1 ) * $per );
		/* translators: %s: number of hooks. */
		echo '<p>' . esc_html( sprintf( _n( '%s hook found.', '%s hooks found.', $res['total'], 'perforks-workflow-automations' ), number_format_i18n( $res['total'] ) ) ) . '</p>';
		if ( ! $res['items'] ) {
			return;
		}
		echo '<div class="autoany-table-wrap"><table class="widefat striped autoany-hooks-table"><thead><tr><th>' . esc_html__( 'Hook', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'From', 'perforks-workflow-automations' ) . '</th><th>' . esc_html__( 'What it is', 'perforks-workflow-automations' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'perforks-workflow-automations' ) . '</span></th></tr></thead><tbody>';
		foreach ( $res['items'] as $h ) {
			echo '<tr><td><code>' . esc_html( $h['name'] ) . '</code><br><span class="autoany-badge autoany-badge-' . esc_attr( $h['type'] ) . '">' . esc_html( 'filter' === $h['type'] ? __( 'filter', 'perforks-workflow-automations' ) : __( 'action', 'perforks-workflow-automations' ) ) . '</span>';
			if ( $h['dynamic'] ) {
				echo ' <span class="autoany-badge">' . esc_html__( 'name varies', 'perforks-workflow-automations' ) . '</span>';
			}
			if ( $h['deprecated'] ) {
				echo ' <span class="autoany-badge autoany-badge-old">' . esc_html__( 'deprecated', 'perforks-workflow-automations' ) . '</span>';
			}
			echo '</td><td>' . esc_html( $h['owner'] ) . '<br><small class="description">' . esc_html( $h['file'] ) . '</small></td><td>';
			if ( '' !== $h['summary'] ) {
				echo esc_html( $h['summary'] );
			}
			if ( $h['params'] ) {
				// The token names the run time gives these arguments; a recipe captures at most 10.
				$params = array_slice( $h['params'], 0, 10 );
				$tokens = self::hook_token_names( wp_list_pluck( $params, 1 ) );
				echo '<ul class="autoany-params">';
				foreach ( $params as $i => $p ) {
					echo '<li><code>{{trigger.' . esc_html( $tokens[ $i ] ) . '}}</code> ' . esc_html( trim( $p[0] . ' ' . $p[2] ) ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</td><td class="autoany-hook-use">';
			if ( ! $h['dynamic'] ) {
				echo '<a class="button button-small" href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations-edit&hook=' . rawurlencode( $h['name'] ) ) ) . '">' . esc_html__( 'When it runs…', 'perforks-workflow-automations' ) . '</a>';
				if ( 'action' === $h['type'] ) {
					echo ' <a class="button button-small" href="' . esc_url( admin_url( 'admin.php?page=perforks-workflow-automations-edit&step_hook=' . rawurlencode( $h['name'] ) ) ) . '">' . esc_html__( 'Run it as a step', 'perforks-workflow-automations' ) . '</a>';
				}
			} else {
				echo '<span class="description">' . esc_html__( 'Replace the {…} part with a real value to use it.', 'perforks-workflow-automations' ) . '</span>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		$pages = (int) ceil( $res['total'] / $per );
		if ( $pages > 1 ) {
			echo '<p class="autoany-pager">';
			for ( $p = 1; $p <= min( $pages, 40 ); $p++ ) {
				$url = add_query_arg(
					array(
						'page' => 'perforks-workflow-automations-discover',
						'hq'   => $q,
						'ht'   => $type,
						'hs'   => $source,
						'hp'   => $p,
					),
					admin_url( 'admin.php' )
				);
				echo $p === $paged ? '<strong>' . (int) $p . '</strong> ' : '<a href="' . esc_url( $url . '#autoany-code-hooks' ) . '">' . (int) $p . '</a> ';
			}
			echo '</p>';
		}
	}

	/**
	 * Read all the code again.
	 */
	public static function handle_hook_scan() {
		self::guard();
		check_admin_referer( 'autoany_hook_scan' );
		AutoAny_Hooks::queue( 'all' );
		self::notice( 'success', __( 'Reading the code again in the background; refresh this page in a minute.', 'perforks-workflow-automations' ) );
		self::back( 'perforks-workflow-automations-discover' );
	}

	/**
	 * Builder: search hooks, or get one by exact name.
	 */
	public static function ajax_hooks() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'perforks-workflow-automations' ) ), 403 );
		}
		check_ajax_referer( 'autoany_hooks' );
		$exact = isset( $_POST['exact'] ) ? sanitize_text_field( wp_unslash( $_POST['exact'] ) ) : '';
		if ( '' !== $exact ) {
			wp_send_json_success( array( 'hook' => AutoAny_Hooks::details( $exact ) ) );
		}
		$q    = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		$type = isset( $_POST['type'] ) ? sanitize_key( $_POST['type'] ) : '';
		wp_send_json_success( AutoAny_Hooks::search( $q, $type, '', 25 ) );
	}

	/**
	 * A new recipe started from Discover: "when this hook runs" or "run this hook".
	 *
	 * Only fills the unsaved form; nothing is stored. Each hook is used only when AutoAny_Recipes::sanitize()
	 * accepts it, so a hook that may not start or be run by a recipe is simply left out.
	 *
	 * @return array|null Recipe data, or null.
	 */
	private static function prefill_from_hook() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only pre-fills an unsaved form.
		$hook = isset( $_GET['hook'] ) ? sanitize_text_field( wp_unslash( $_GET['hook'] ) ) : '';
		$step = isset( $_GET['step_hook'] ) ? sanitize_text_field( wp_unslash( $_GET['step_hook'] ) ) : '';
		// phpcs:enable
		if ( '' === $hook && '' === $step ) {
			return null;
		}
		$data = AutoAny_Recipes::blank();
		if ( '' !== $hook ) {
			$info           = AutoAny_Hooks::info( $hook );
			$try            = $data;
			$try['trigger'] = array(
				'id'   => 'core/any_hook',
				'args' => array(
					'hook'          => $hook,
					'accepted_args' => max( 1, min( 10, $info ? (int) $info['args'] : 1 ) ),
				),
			);
			$clean          = AutoAny_Recipes::sanitize( $try );
			if ( ! is_wp_error( $clean ) ) {
				$data = $clean;
			}
		}
		if ( '' !== $step ) {
			$try            = $data;
			$try['steps'][] = array(
				'action'            => 'core/fire_hook',
				'args'              => array(
					'hook' => $step,
					'args' => '',
				),
				'continue_on_error' => false,
			);
			$clean          = AutoAny_Recipes::sanitize( $try );
			if ( ! is_wp_error( $clean ) ) {
				$data = $clean;
			}
		}
		return $data;
	}

	/**
	 * Settings.
	 */
	public static function page_settings() {
		$s = AutoAny_Settings::all();
		echo '<div class="wrap autoany"><h1>' . esc_html__( 'Settings', 'perforks-workflow-automations' ) . '</h1>';
		self::print_notice();
		self::cron_warning();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'autoany_save_settings' );
		echo '<input type="hidden" name="action" value="autoany_save_settings"><table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="autoany-emails">' . esc_html__( 'Notification emails', 'perforks-workflow-automations' ) . '</label></th><td><textarea id="autoany-emails" name="notify_emails" rows="3" class="large-text">' . esc_textarea( implode( "\n", (array) $s['notify_emails'] ) ) . '</textarea><p class="description">' . esc_html__( 'One or more addresses (one per line or comma separated). They receive an email when an automation fails. Each recipe can add more recipients.', 'perforks-workflow-automations' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="autoany-on">' . esc_html__( 'Send an email', 'perforks-workflow-automations' ) . '</label></th><td><select id="autoany-on" name="notify_on">';
		foreach ( array(
			'failure' => __( 'Only when something fails', 'perforks-workflow-automations' ),
			'always'  => __( 'After every run', 'perforks-workflow-automations' ),
			'never'   => __( 'Never', 'perforks-workflow-automations' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $s['notify_on'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="autoany-throttle">' . esc_html__( 'Repeat errors (minutes)', 'perforks-workflow-automations' ) . '</label></th><td><input id="autoany-throttle" type="number" min="0" max="1440" name="throttle_minutes" value="' . (int) $s['throttle_minutes'] . '" class="small-text" aria-describedby="autoany-throttle-desc"><p class="description" id="autoany-throttle-desc">' . esc_html__( 'How many minutes to wait before the same error of the same recipe is emailed again. 0 = email every time.', 'perforks-workflow-automations' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="autoany-days">' . esc_html__( 'Keep the run log (days)', 'perforks-workflow-automations' ) . '</label></th><td><input id="autoany-days" type="number" min="1" max="365" name="log_days" value="' . (int) $s['log_days'] . '" class="small-text"></td></tr>';
		echo '</table>';
		submit_button( __( 'Save settings', 'perforks-workflow-automations' ) );
		echo '</form><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'autoany_test_email' );
		echo '<input type="hidden" name="action" value="autoany_test_email">';
		submit_button( __( 'Send a test email', 'perforks-workflow-automations' ), 'secondary', '', false ); // No name: the Save button above already has id="submit".
		echo '</form></div>';
	}

	/**
	 * Warn when WP-Cron is disabled or overdue.
	 */
	private static function cron_warning() {
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'WP-Cron is disabled on this site (DISABLE_WP_CRON). Make sure a real server cron calls wp-cron.php every few minutes, otherwise schedules will not run.', 'perforks-workflow-automations' ) . '</p></div>';
			return;
		}
		if ( ! class_exists( 'ActionScheduler' ) ) {
			return;
		}
		$late = as_get_scheduled_actions(
			array(
				'group'        => AUTOANY_GROUP,
				'status'       => ActionScheduler_Store::STATUS_PENDING,
				'date'         => gmdate( 'Y-m-d H:i:s', time() - 30 * MINUTE_IN_SECONDS ),
				'date_compare' => '<=',
				'per_page'     => 1,
			),
			'ids'
		);
		if ( $late ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Some automations are more than 30 minutes late. WP-Cron only runs when the site has visitors; for exact timing add a real server cron job that calls wp-cron.php every 5 minutes.', 'perforks-workflow-automations' ) . '</p></div>';
		}
	}

	/* ------------------------------------------------------------------ handlers */

	/**
	 * Save a recipe from the editor.
	 */
	public static function handle_save_recipe() {
		self::guard();
		check_admin_referer( 'autoany_save_recipe' );
		$id   = isset( $_POST['recipe'] ) ? absint( $_POST['recipe'] ) : 0;
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$parsed = AutoAny_Recipes::sanitize_json( isset( $_POST['json'] ) ? wp_unslash( $_POST['json'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_json() decodes the text and sanitizes every value.
		$data   = $parsed['data'];
		$json   = $parsed['json'];
		$active = ! empty( $_POST['active'] );
		$keep   = function ( $message ) use ( $id, $name, $json, $active ) {
			set_transient(
				'autoany_draft_' . get_current_user_id(),
				array(
					'recipe' => $id,
					'name'   => $name,
					'json'   => $json,
					'active' => $active,
				),
				300
			);
			self::notice( 'error', $message );
			self::back( 'perforks-workflow-automations-edit', $id ? array( 'recipe' => $id ) : array() );
		};

		if ( '' === $name ) {
			$keep( __( 'Give the recipe a name.', 'perforks-workflow-automations' ) );
		}
		if ( is_wp_error( $data ) ) {
			$keep( $data->get_error_message() );
		}
		$dangerous = self::dangerous_labels( $data );
		if ( $dangerous && $active && empty( $_POST['confirm_dangerous'] ) ) {
			/* translators: %s: action labels. */
			$keep( sprintf( __( 'This recipe contains steps that change the site (%s). Tick the confirmation box to activate it.', 'perforks-workflow-automations' ), implode( ', ', $dangerous ) ) );
		}
		$saved = AutoAny_Recipes::save( $id, $name, $data, $active ? 'publish' : 'draft' );
		if ( is_wp_error( $saved ) ) {
			$keep( $saved->get_error_message() );
		}
		self::notice( 'success', __( 'Recipe saved.', 'perforks-workflow-automations' ) );
		self::back( 'perforks-workflow-automations-edit', array( 'recipe' => $saved ) );
	}

	/**
	 * Run / pause / activate / duplicate / delete.
	 */
	public static function handle_recipe_action() {
		self::guard();
		check_admin_referer( 'autoany_recipe_action' );
		$id     = isset( $_POST['recipe'] ) ? absint( $_POST['recipe'] ) : 0;
		$do     = isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : '';
		$recipe = AutoAny_Recipes::get( $id );
		if ( ! $recipe ) {
			self::notice( 'error', __( 'Recipe not found.', 'perforks-workflow-automations' ) );
			self::back( 'perforks-workflow-automations' );
		}
		switch ( $do ) {
			case 'run':
				if ( 'publish' !== $recipe['status'] ) {
					self::notice( 'error', __( 'Activate the recipe first.', 'perforks-workflow-automations' ) );
					break;
				}
				$queued = AutoAny_Plugin::queue_run(
					$id,
					array(
						'manual' => true,
						'by'     => wp_get_current_user()->display_name,
					)
				);
				if ( ! $queued ) {
					self::notice( 'error', __( 'The run could not be queued. Check that background jobs work on this site (Tools > Scheduled Actions).', 'perforks-workflow-automations' ) );
					break;
				}
				self::notice( 'success', __( 'Queued. It runs in the background within a minute; see the Logs.', 'perforks-workflow-automations' ) );
				break;
			case 'pause':
				AutoAny_Recipes::set_active( $id, false );
				self::notice( 'success', __( 'Recipe paused.', 'perforks-workflow-automations' ) );
				break;
			case 'activate':
				if ( self::dangerous_labels( $recipe['data'] ) ) {
					self::notice( 'warning', __( 'This recipe changes the site on its own. Open it, review it and activate it from the editor.', 'perforks-workflow-automations' ) );
					self::back( 'perforks-workflow-automations-edit', array( 'recipe' => $id ) );
				}
				if ( ! AutoAny_Recipes::set_active( $id, true ) ) {
					self::notice( 'error', __( 'This recipe was not saved on this screen, or the site\'s security keys changed. Open it, review it and save it to use it again.', 'perforks-workflow-automations' ) );
					self::back( 'perforks-workflow-automations-edit', array( 'recipe' => $id ) );
				}
				self::notice( 'success', __( 'Recipe activated.', 'perforks-workflow-automations' ) );
				break;
			case 'duplicate':
				if ( empty( $recipe['trusted'] ) ) {
					// A copy would be signed without anyone having reviewed it.
					self::notice( 'error', __( 'This recipe was not saved on this screen, or the site\'s security keys changed. Open it, review it and save it to use it again.', 'perforks-workflow-automations' ) );
					self::back( 'perforks-workflow-automations-edit', array( 'recipe' => $id ) );
				}
				/* translators: %s: name or title of the original. */
				$copy = AutoAny_Recipes::save( 0, sprintf( __( '%s (copy)', 'perforks-workflow-automations' ), $recipe['name'] ), $recipe['data'], 'draft' );
				if ( is_wp_error( $copy ) ) {
					self::notice( 'error', $copy->get_error_message() );
					break;
				}
				self::notice( 'success', __( 'Recipe duplicated (paused).', 'perforks-workflow-automations' ) );
				break;
			case 'delete':
				AutoAny_Recipes::delete( $id );
				self::notice( 'success', __( 'Recipe deleted.', 'perforks-workflow-automations' ) );
				break;
		}
		self::back( 'perforks-workflow-automations' );
	}

	/**
	 * Run a recipe again with the trigger data of an earlier run.
	 */
	public static function handle_rerun() {
		self::guard();
		check_admin_referer( 'autoany_rerun' );
		$run_id = isset( $_POST['run'] ) ? absint( $_POST['run'] ) : 0;
		$run    = $run_id ? AutoAny_Log::get_run( $run_id ) : null;
		$recipe = $run ? AutoAny_Recipes::get( (int) $run['recipe_id'] ) : null;
		if ( ! $run || ! $recipe ) {
			self::notice( 'error', __( 'Run not found.', 'perforks-workflow-automations' ) );
			self::back( 'perforks-workflow-automations-log' );
		}
		if ( ! self::can_rerun( $run ) ) {
			self::notice( 'error', __( 'This run has no trigger data to run again with.', 'perforks-workflow-automations' ) );
			self::back( 'perforks-workflow-automations-log', array( 'run' => $run_id ) );
		}
		if ( 'publish' !== $recipe['status'] ) {
			self::notice( 'error', __( 'Activate the recipe first.', 'perforks-workflow-automations' ) );
			self::back( 'perforks-workflow-automations-log', array( 'run' => $run_id ) );
		}
		$trigger           = $run['context']['trigger'];
		$trigger['_rerun'] = $run_id;
		$trigger['_by']    = wp_get_current_user()->display_name;
		if ( ! AutoAny_Plugin::queue_run( (int) $recipe['id'], $trigger ) ) {
			self::notice( 'error', __( 'The run could not be queued. Check that background jobs work on this site (Tools > Scheduled Actions).', 'perforks-workflow-automations' ) );
			self::back( 'perforks-workflow-automations-log', array( 'run' => $run_id ) );
		}
		self::notice( 'success', __( 'Queued. It runs in the background within a minute; it appears at the top of the Logs.', 'perforks-workflow-automations' ) );
		self::back( 'perforks-workflow-automations-log' );
	}

	/**
	 * Test run from the builder: resolve the trigger data, conditions and every step without running anything.
	 */
	public static function ajax_test() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'perforks-workflow-automations' ) ), 403 );
		}
		check_ajax_referer( 'autoany_test' );
		$id   = isset( $_POST['recipe'] ) ? absint( $_POST['recipe'] ) : 0;
		$parsed = AutoAny_Recipes::sanitize_json( isset( $_POST['json'] ) ? wp_unslash( $_POST['json'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_json() decodes the text and sanitizes every value.
		$data   = $parsed['data'];
		if ( is_wp_error( $data ) ) {
			wp_send_json_error( array( 'message' => $data->get_error_message() ) );
		}
		wp_send_json_success( self::dry_run( $id, $data ) );
	}

	/**
	 * What a recipe would do now. Nothing is executed or saved.
	 *
	 * @param int   $id   Recipe id (0 = unsaved).
	 * @param array $data Sanitized recipe.
	 * @return array
	 */
	public static function dry_run( $id, array $data ) {
		$tdef    = AutoAny_Registry::get_trigger( $data['trigger']['id'] );
		$trigger = null;
		$source  = '';
		$saved   = $id ? AutoAny_Recipes::get( $id ) : null;
		if ( $saved && $saved['data']['trigger']['id'] === $data['trigger']['id'] ) {
			foreach ( AutoAny_Log::recent( 30, $id ) as $row ) {
				if ( in_array( $row['status'], array( 'queued', 'cancelled' ), true ) ) {
					continue; // Not a run that really happened.
				}
				$run = AutoAny_Log::get_run( (int) $row['id'] );
				$ctx = $run && isset( $run['context']['trigger'] ) ? $run['context']['trigger'] : null;
				if ( is_array( $ctx ) ) {
					unset( $ctx['_rerun'], $ctx['_by'], $ctx['_chain'] );
				}
				if ( is_array( $ctx ) && $ctx && empty( $ctx['manual'] ) ) {
					$trigger = $ctx;
					/* translators: 1: run id, 2: date. */
					$source = sprintf( __( 'Data from the last real run (#%1$d, %2$s).', 'perforks-workflow-automations' ), (int) $run['id'], self::local( $run['started_at'] ) );
					break;
				}
			}
		}
		if ( null === $trigger ) {
			$trigger = array();
			foreach ( ( $tdef && ! empty( $tdef['tokens'] ) ) ? $tdef['tokens'] : array() as $token ) {
				if ( false !== strpos( $token, '<' ) ) {
					continue; // A placeholder in the documentation ("trigger.<argument name>"), not real data.
				}
				$path = explode( '.', preg_replace( '/^trigger\./', '', $token ) );
				$ref  = &$trigger;
				foreach ( $path as $part ) {
					if ( ! isset( $ref[ $part ] ) || ! is_array( $ref[ $part ] ) ) {
						$ref[ $part ] = array();
					}
					$ref = &$ref[ $part ];
				}
				$ref = '[' . implode( '.', $path ) . ']';
				unset( $ref );
			}
			if ( $tdef && 'schedule' === $tdef['kind'] ) {
				$trigger['scheduled_for'] = wp_date( 'Y-m-d H:i' );
			}
			$source = $trigger ? __( 'No real run yet, so sample values in [brackets] stand in for the trigger data.', 'perforks-workflow-automations' ) : __( 'This trigger provides no data.', 'perforks-workflow-automations' );
		}

		$recipe  = array(
			'id'   => $id,
			'name' => $saved ? $saved['name'] : '',
		);
		$context = AutoAny_Runner::base_context( $recipe, $trigger );

		$rules = array();
		foreach ( $data['conditions']['rules'] as $rule ) {
			$left    = AutoAny_Tokens::replace( $rule['left'], $context );
			$right   = AutoAny_Tokens::replace( $rule['right'], $context );
			$rules[] = array(
				'text' => trim( $left . ' ' . $rule['op'] . ' ' . ( in_array( $rule['op'], array( 'empty', 'not_empty' ), true ) ? '' : $right ) ),
				'pass' => AutoAny_Runner::conditions_pass(
					array(
						'match' => 'all',
						'rules' => array( $rule ),
					),
					$context
				),
			);
		}
		$would = AutoAny_Runner::conditions_pass( $data['conditions'], $context );

		$steps = array();
		foreach ( $data['steps'] as $i => $step ) {
			$def  = AutoAny_Registry::get_action( $step['action'] );
			$item = array(
				'label'     => $def ? $def['label'] : $step['action'],
				'problems'  => array(),
				'args'      => array(),
				'dangerous' => $def && ! empty( $def['dangerous'] ),
			);
			if ( ! $def ) {
				$item['problems'][] = __( 'Unknown action.', 'perforks-workflow-automations' );
			} else {
				if ( ! AutoAny_Registry::available( $def ) ) {
					/* translators: %s: plugin name. */
					$item['problems'][] = sprintf( __( '%s is not active, so this step would fail.', 'perforks-workflow-automations' ), $def['requires_label'] ? $def['requires_label'] : __( 'A required plugin', 'perforks-workflow-automations' ) );
				}
				$args = AutoAny_Tokens::apply( (array) $step['args'], $def['fields'], $context );
				foreach ( $def['fields'] as $key => $field ) {
					if ( isset( $field['show_if'] ) && ! self::shown( $field['show_if'], (array) $step['args'] ) ) {
						continue;
					}
					$value = isset( $args[ $key ] ) ? $args[ $key ] : '';
					if ( ! empty( $field['required'] ) && ( '' === $value || array() === $value || null === $value ) ) {
						/* translators: %s: field label. */
						$item['problems'][] = sprintf( __( '"%s" is empty.', 'perforks-workflow-automations' ), $field['label'] );
					}
					if ( 'token' === $key && '' !== (string) $value ) {
						$value = '••••••'; // Never echo secrets back.
					}
					if ( is_bool( $value ) ) {
						$value = $value ? __( 'Yes', 'perforks-workflow-automations' ) : __( 'No', 'perforks-workflow-automations' );
					} elseif ( ! is_scalar( $value ) && null !== $value ) {
						$value = wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
					}
					$item['args'][] = array(
						'label' => $field['label'],
						'value' => (string) $value,
					);
				}
			}
			// Later steps can use this one's result; in a test it does not exist yet.
			$context['steps'][ $i ] = array( 'message' => '[steps.' . $i . '.message]' );
			$steps[]                = $item;
		}

		return array(
			'source'  => $source,
			'trigger' => $trigger,
			'match'   => $data['conditions']['match'],
			'rules'   => $rules,
			'would'   => $would,
			'steps'   => $steps,
		);
	}

	/**
	 * Whether a field with show_if is visible for these args.
	 *
	 * @param array $show_if Field => allowed values.
	 * @param array $args    Step args.
	 * @return bool
	 */
	private static function shown( array $show_if, array $args ) {
		foreach ( $show_if as $other => $allowed ) {
			$current = isset( $args[ $other ] ) ? $args[ $other ] : null;
			if ( ! in_array( $current, (array) $allowed, false ) ) { // phpcs:ignore WordPress.PHP.StrictInArray.FoundNonStrictFalse -- true/1 and "x"/"x" both count.
				return false;
			}
		}
		return true;
	}

	/**
	 * Add a template.
	 */
	public static function handle_add_template() {
		self::guard();
		check_admin_referer( 'autoany_add_template' );
		$key    = isset( $_POST['template'] ) ? sanitize_key( $_POST['template'] ) : '';
		$result = AutoAny_Templates::create( $key );
		if ( is_wp_error( $result ) ) {
			self::notice( 'error', $result->get_error_message() );
			self::back( 'perforks-workflow-automations' );
		}
		self::notice( 'success', __( 'Template added as a paused recipe. Review it and tick Active.', 'perforks-workflow-automations' ) );
		self::back( 'perforks-workflow-automations-edit', array( 'recipe' => $result ) );
	}

	/**
	 * Save settings.
	 */
	public static function handle_save_settings() {
		self::guard();
		check_admin_referer( 'autoany_save_settings' );
		$input = array(
			'notify_emails'    => isset( $_POST['notify_emails'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notify_emails'] ) ) : '',
			'notify_on'        => isset( $_POST['notify_on'] ) ? sanitize_key( $_POST['notify_on'] ) : 'failure',
			'throttle_minutes' => isset( $_POST['throttle_minutes'] ) ? absint( $_POST['throttle_minutes'] ) : 60,
			'log_days'         => isset( $_POST['log_days'] ) ? absint( $_POST['log_days'] ) : 30,
		);
		$saved = AutoAny_Settings::save( $input );
		if ( '' !== trim( $input['notify_emails'] ) && empty( $saved['notify_emails'] ) ) {
			self::notice( 'error', __( 'None of the email addresses is valid.', 'perforks-workflow-automations' ) );
		} else {
			self::notice( 'success', __( 'Settings saved.', 'perforks-workflow-automations' ) );
		}
		self::back( 'perforks-workflow-automations-settings' );
	}

	/**
	 * Send a test email.
	 */
	public static function handle_test_email() {
		self::guard();
		check_admin_referer( 'autoany_test_email' );
		$result = AutoAny_Notifier::send_test();
		if ( is_wp_error( $result ) ) {
			self::notice( 'error', $result->get_error_message() );
		} else {
			self::notice( 'success', __( 'Test email sent.', 'perforks-workflow-automations' ) );
		}
		self::back( 'perforks-workflow-automations-settings' );
	}

	/**
	 * Start/stop/clear hook recording.
	 */
	public static function handle_recording() {
		self::guard();
		check_admin_referer( 'autoany_recording' );
		$do = isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : '';
		if ( 'start' === $do ) {
			AutoAny_Discovery::start_recording( 10 );
			self::notice( 'success', __( 'Recording for 10 minutes. Now do the thing you want to automate, then come back here.', 'perforks-workflow-automations' ) );
		} elseif ( 'stop' === $do ) {
			AutoAny_Discovery::stop_recording();
			self::notice( 'success', __( 'Recording stopped.', 'perforks-workflow-automations' ) );
		} elseif ( 'clear' === $do ) {
			delete_option( AutoAny_Discovery::RECORDED );
			self::notice( 'success', __( 'List cleared.', 'perforks-workflow-automations' ) );
		}
		self::back( 'perforks-workflow-automations-discover' );
	}
}
