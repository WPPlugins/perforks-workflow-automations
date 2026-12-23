<?php
/**
 * Plugin, theme and translation updates — one at a time, each checked and rolled back if it breaks the site.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Load the upgrader API outside wp-admin (cron / background jobs).
 */
function autoany_load_upgrader() {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/theme.php';
	require_once ABSPATH . 'wp-admin/includes/misc.php';
	require_once ABSPATH . 'wp-admin/includes/update.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
}

/**
 * Whether WordPress can write files without asking for FTP details.
 *
 * @param string $cap Capability the step needs (update_plugins, update_themes, …).
 * @return true|WP_Error
 */
function autoany_can_write_files( $cap = '' ) {
	// The owner's own rights apply: on multisite only a super admin can update code, and DISALLOW_FILE_MODS
	// (or a hardening plugin) removes these capabilities for everybody.
	if ( '' !== $cap && ( ! current_user_can( $cap ) || ! wp_is_file_mod_allowed( 'perforks_workflow_automations_' . $cap ) ) ) {
		/* translators: %s: capability. */
		return new WP_Error( 'autoany_cap', sprintf( __( 'The recipe owner is not allowed to do this on this site (%s).', 'perforks-workflow-automations' ), $cap ) );
	}
	if ( 'direct' !== get_filesystem_method() ) {
		return new WP_Error( 'autoany_fs', __( 'WordPress cannot update files directly on this server (it would ask for FTP details), so automatic updates cannot run.', 'perforks-workflow-automations' ) );
	}
	return true;
}

/**
 * Load one page and say what it answered.
 *
 * @param string $url Page URL.
 * @return array url, code, broken (bool: HTTP 5xx, a PHP error on the page or no answer at all), note
 */
function autoany_health_probe_page( $url ) {
	$response = wp_remote_get(
		add_query_arg( 'autoany_check', wp_rand(), $url ),
		array(
			'timeout'     => 30,
			'redirection' => 3,
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
			'headers'     => array( 'Cache-Control' => 'no-cache' ),
		)
	);
	if ( is_wp_error( $response ) ) {
		return array(
			'url'    => $url,
			'code'   => 0,
			'broken' => true,
			'note'   => $response->get_error_message(),
		);
	}
	$code  = (int) wp_remote_retrieve_response_code( $response );
	$body  = (string) wp_remote_retrieve_body( $response );
	$fatal = false !== stripos( $body, 'There has been a critical error on this website' ) || preg_match( '/<b>(Fatal|Parse) error<\/b>|PHP (Fatal|Parse) error/i', $body );
	return array(
		'url'    => $url,
		'code'   => $code,
		'broken' => $code >= 500 || (bool) $fatal,
		'note'   => $fatal ? __( 'PHP error on the page', 'perforks-workflow-automations' ) : '',
	);
}

/**
 * The pages the health check loads.
 *
 * @return array label => URL
 */
function autoany_health_pages() {
	return array(
		'home'  => home_url( '/' ),
		'login' => wp_login_url(),
	);
}

/**
 * Load the home page and the login page; return what each answered.
 *
 * @return array url label => array( url, code, broken (bool), note )
 */
function autoany_health_probe() {
	$out = array();
	foreach ( autoany_health_pages() as $label => $url ) {
		$out[ $label ] = autoany_health_probe_page( $url );
	}
	return $out;
}

/**
 * Whether a page answered normally (HTTP 2xx/3xx, no PHP error) before the update, so that it can be compared afterwards.
 *
 * @param array|null $before Probe before (null: there is no baseline, every page is judged on its own).
 * @param string     $label  Page label.
 * @return bool
 */
function autoany_health_baseline_ok( $before, $label ) {
	if ( ! is_array( $before ) || ! isset( $before[ $label ] ) ) {
		return true;
	}
	$code = (int) $before[ $label ]['code'];
	return empty( $before[ $label ]['broken'] ) && $code >= 200 && $code < 400;
}

/**
 * Compare a probe with the one taken before updating. A page that answered normally before and is broken now
 * (HTTP 5xx, a PHP error on the page or no answer) means "broken". A 4xx answer (login required, firewall,
 * rate limit, not found) is not "broken" on its own, and a page that already failed before never is.
 *
 * @param array      $now    Probe after.
 * @param array|null $before Probe before (null: judge on its own).
 * @return true|WP_Error
 */
function autoany_health_verdict( array $now, $before = null ) {
	foreach ( $now as $label => $page ) {
		if ( $page['broken'] && autoany_health_baseline_ok( $before, $label ) ) {
			/* translators: 1: page URL, 2: HTTP status, 3: extra note. */
			return new WP_Error( 'autoany_health', trim( sprintf( __( '%1$s answered HTTP %2$d %3$s', 'perforks-workflow-automations' ), $page['url'], $page['code'], $page['note'] ) ) );
		}
	}
	return true;
}

/**
 * Check the site after an update. A page that looks broken is loaded again, up to 2 more times with 3 seconds in
 * between, and only counts as broken when it is bad every time: one timeout or a short 503 while the files are
 * still being unpacked must not undo an update whose database changes may already have run.
 *
 * @param array|null $before Probe taken before the update (null: judge on its own).
 * @return true|WP_Error
 */
function autoany_health_after( $before = null ) {
	$now = array();
	foreach ( autoany_health_pages() as $label => $url ) {
		if ( ! autoany_health_baseline_ok( $before, $label ) ) {
			continue; // This page cannot cause a rollback, so it is not loaded at all.
		}
		$page = autoany_health_probe_page( $url );
		for ( $again = 0; $again < 2 && $page['broken']; $again++ ) {
			sleep( 3 );
			$page = autoany_health_probe_page( $url );
		}
		$now[ $label ] = $page;
		if ( $page['broken'] ) {
			break; // Confirmed: no need to wait for the other pages.
		}
	}
	return autoany_health_verdict( $now, $before );
}

/**
 * Say which pages could not protect an update because they did not answer normally before it.
 *
 * @param array $before Probe taken before the update.
 * @return string Empty when every page answered normally.
 */
function autoany_health_baseline_note( array $before ) {
	$pages = array();
	foreach ( $before as $label => $page ) {
		if ( ! autoany_health_baseline_ok( $before, $label ) ) {
			$pages[] = trim( $page['url'] . ': ' . trim( ( $page['code'] ? 'HTTP ' . $page['code'] : '' ) . ' ' . $page['note'] ), ': ' );
		}
	}
	if ( ! $pages ) {
		return '';
	}
	if ( count( $pages ) === count( $before ) ) {
		/* translators: %s: pages, each with the HTTP status or the error it answered. */
		return sprintf( __( 'The site could not be checked after updating because it did not answer normally before (%s). No health check protected this run.', 'perforks-workflow-automations' ), implode( '; ', $pages ) );
	}
	/* translators: %s: pages, each with the HTTP status or the error it answered. */
	return sprintf( __( 'Part of the site could not be checked after updating because it did not answer normally before (%s). Only the other pages were checked.', 'perforks-workflow-automations' ), implode( '; ', $pages ) );
}

/**
 * Backwards-compatible single check (no baseline).
 *
 * @return true|WP_Error
 */
function autoany_health_check() {
	return autoany_health_verdict( autoany_health_probe() );
}

/**
 * Version of a plugin or theme on disk.
 *
 * @param string $type 'plugin'|'theme'.
 * @param string $id   Plugin file / stylesheet.
 * @return string
 */
function autoany_item_version( $type, $id ) {
	if ( 'theme' === $type ) {
		wp_clean_themes_cache( false ); // Not the list of offered updates: the upgrader still needs it.
		$theme = wp_get_theme( $id );
		return $theme->exists() ? (string) $theme->get( 'Version' ) : '';
	}
	$file = WP_PLUGIN_DIR . '/' . $id;
	if ( ! file_exists( $file ) ) {
		return '';
	}
	$data = get_file_data( $file, array( 'Version' => 'Version' ) );
	return (string) $data['Version'];
}

/**
 * The version WordPress offers for a plugin or theme ('' when it offers none).
 *
 * @param mixed  $offers Value of the update_plugins / update_themes site transient.
 * @param string $id     Plugin file / stylesheet.
 * @return string
 */
function autoany_offered_version( $offers, $id ) {
	$response = is_object( $offers ) && isset( $offers->response ) ? (array) $offers->response : array();
	$info     = isset( $response[ $id ] ) ? (array) $response[ $id ] : array();
	return isset( $info['new_version'] ) ? (string) $info['new_version'] : '';
}

/**
 * Versions that broke this site and were rolled back, as "plugin:<file>" / "theme:<stylesheet>" => version
 * (proven: the rollback repaired the site) or array( 'version' => …, 'until' => timestamp ) (not proven: the site
 * still had errors after the rollback, so the version is only skipped for a few days).
 *
 * @return array
 */
function autoany_bad_updates() {
	$bad = get_option( 'autoany_bad_updates', array() );
	return is_array( $bad ) ? $bad : array();
}

/**
 * The remembered bad version of one plugin or theme.
 *
 * @param array  $bad  Value of autoany_bad_updates().
 * @param string $type 'plugin'|'theme'.
 * @param string $id   Plugin file / stylesheet.
 * @return array version ('' when nothing is remembered), until (0 = proven, no expiry)
 */
function autoany_bad_update_entry( array $bad, $type, $id ) {
	$entry = isset( $bad[ $type . ':' . $id ] ) ? $bad[ $type . ':' . $id ] : '';
	if ( is_array( $entry ) ) {
		return array(
			'version' => isset( $entry['version'] ) ? (string) $entry['version'] : '',
			'until'   => isset( $entry['until'] ) ? (int) $entry['until'] : 0,
		);
	}
	return array(
		'version' => (string) $entry,
		'until'   => 0,
	);
}

/**
 * Remember the version of a plugin or theme that had to be rolled back, or forget what was remembered for it.
 *
 * @param string $type    'plugin'|'theme'.
 * @param string $id      Plugin file / stylesheet.
 * @param string $version Version that broke the site; '' forgets the entry.
 * @param bool   $proven  Whether the rollback repaired the site. An unproven version is only skipped for 3 days.
 */
function autoany_mark_bad_update( $type, $id, $version = '', $proven = true ) {
	$bad   = autoany_bad_updates();
	$key   = $type . ':' . $id;
	$value = $version;
	if ( '' !== $version && ! $proven ) {
		$value = array(
			'version' => $version,
			'until'   => time() + 3 * DAY_IN_SECONDS,
		);
	}
	$was = isset( $bad[ $key ] ) ? $bad[ $key ] : '';
	if ( $was === $value || ( '' === $version && ! isset( $bad[ $key ] ) ) ) {
		return;
	}
	if ( '' === $version ) {
		unset( $bad[ $key ] );
	} else {
		$bad[ $key ] = $value;
	}
	if ( $bad ) {
		update_option( 'autoany_bad_updates', $bad, false );
	} else {
		delete_option( 'autoany_bad_updates' );
	}
}

/**
 * Tell where the copy of the previous version stays when it could not be put back.
 *
 * @param array $backup Backup record.
 * @return string
 */
function autoany_rollback_kept_note( array $backup ) {
	/* translators: %s: folder path. */
	return sprintf( __( 'The copy of the previous version is kept for one day in %s.', 'perforks-workflow-automations' ), dirname( $backup['zip'] ) );
}

/**
 * Activate a plugin again the way it was active before. Outside WP-Cron the upgrader deactivates it silently while
 * it swaps the files (on multisite also network-wide), and only the caller can switch it back on.
 *
 * @param string $id      Plugin file.
 * @param bool   $network Whether it was active for the whole network.
 * @return string Why it could not be activated again; '' when it is active.
 */
function autoany_reactivate_plugin( $id, $network ) {
	if ( ! file_exists( WP_PLUGIN_DIR . '/' . $id ) ) {
		return __( 'its files are missing', 'perforks-workflow-automations' );
	}
	if ( $network ? is_plugin_active_for_network( $id ) : is_plugin_active( $id ) ) {
		return '';
	}
	$result = activate_plugin( $id, '', $network, true );
	return is_wp_error( $result ) ? wp_strip_all_tags( $result->get_error_message() ) : '';
}

/**
 * Take or release the lock that WordPress' own background updater holds for its whole run ("auto_updater"), so a
 * recipe and WordPress never replace files at the same time (both also empty wp-content/upgrade/ before unpacking).
 * The lock lives in the main site's options, where WordPress looks for it. A lock still held when PHP stops (fatal
 * error, timeout) is released on shutdown.
 *
 * @param string $action 'take' (waits up to about 90 seconds), 'release' or 'release_all'.
 * @return bool For 'take': whether this process holds the lock now. Otherwise true.
 */
function autoany_update_lock( $action = 'take' ) {
	static $depth = 0;
	if ( 'take' === $action && $depth > 0 ) {
		++$depth; // Already held by this process.
		return true;
	}
	if ( 'take' !== $action ) {
		if ( $depth < 1 ) {
			return true;
		}
		$depth = 'release_all' === $action ? 0 : $depth - 1;
		if ( $depth > 0 ) {
			return true;
		}
	}
	$switched = is_multisite() && ! is_main_site();
	if ( $switched ) {
		switch_to_blog( get_main_site_id() );
	}
	$held = true;
	if ( 'take' === $action ) {
		$held = false;
		for ( $try = 0; $try < 18 && ! $held; $try++ ) {
			$held = WP_Upgrader::create_lock( 'auto_updater', HOUR_IN_SECONDS );
			if ( ! $held && $try < 17 ) {
				sleep( 5 );
			}
		}
		if ( $held ) {
			$depth = 1;
			add_action( 'shutdown', 'autoany_update_lock_release_all', 1, 0 );
		}
	} else {
		WP_Upgrader::release_lock( 'auto_updater' );
	}
	if ( $switched ) {
		restore_current_blog();
	}
	return $held;
}

/**
 * Shutdown safety net: release the update lock if this process still holds it.
 */
function autoany_update_lock_release_all() {
	autoany_update_lock( 'release_all' );
}

/**
 * Run an update step while holding the update lock.
 *
 * @param callable $work Returns the step result.
 * @return mixed|WP_Error
 */
function autoany_with_update_lock( $work ) {
	if ( ! autoany_update_lock( 'take' ) ) {
		return new WP_Error( 'autoany_locked', __( 'Another update (WordPress automatic updates or another recipe) is running on this site, so nothing was updated this time.', 'perforks-workflow-automations' ) );
	}
	try {
		return call_user_func( $work );
	} finally {
		autoany_update_lock( 'release' );
	}
}

/**
 * Update plugins or themes one by one: back up, update, check the site, roll back if it broke.
 *
 * @param string   $type  'plugin'|'theme'.
 * @param string[] $items Plugin files or theme stylesheets.
 * @param array    $args  Step args (health, rollback).
 * @return array|WP_Error
 */
function autoany_update_items( $type, array $items, array $args ) {
	return autoany_with_update_lock(
		function () use ( $type, $items, $args ) {
			return autoany_update_items_locked( $type, $items, $args );
		}
	);
}

/**
 * The work of autoany_update_items(), run while the update lock is held.
 *
 * @param string   $type  'plugin'|'theme'.
 * @param string[] $items Plugin files or theme stylesheets.
 * @param array    $args  Step args (health, rollback).
 * @return array|WP_Error
 */
function autoany_update_items_locked( $type, array $items, array $args ) {
	$check    = ! empty( $args['health'] );
	$rollback = $check && ! empty( $args['rollback'] );
	$before   = $check ? autoany_health_probe() : null;
	$updated  = array();
	$rolled   = array();
	$failed   = array();
	$notes    = array();
	$bad      = autoany_bad_updates();
	$offers   = get_site_transient( 'theme' === $type ? 'update_themes' : 'update_plugins' ); // Read once: a finished update may refresh it.

	$unchecked = $check ? autoany_health_baseline_note( $before ) : '';
	if ( '' !== $unchecked ) {
		$notes[] = $unchecked;
	}
	AutoAny_Rollback::cleanup_old();

	foreach ( $items as $id ) {
		$offered   = autoany_offered_version( $offers, $id );
		$bad_entry = autoany_bad_update_entry( $bad, $type, $id );
		if ( '' !== $bad_entry['version'] && '' !== $offered ) {
			if ( $bad_entry['version'] === $offered && 0 === $bad_entry['until'] ) {
				/* translators: 1: plugin/theme, 2: version. */
				$notes[] = sprintf( __( '%1$s: version %2$s broke this site before and was rolled back, so it is skipped until a newer version is released.', 'perforks-workflow-automations' ), $id, $offered );
				continue;
			}
			if ( $bad_entry['version'] === $offered && time() < $bad_entry['until'] ) {
				/* translators: 1: plugin/theme, 2: version, 3: date and time. */
				$notes[] = sprintf( __( '%1$s: version %2$s was rolled back while the site had errors that the rollback did not fix, so it is skipped until %3$s and then tried again. You can still update it by hand.', 'perforks-workflow-automations' ), $id, $offered, wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $bad_entry['until'] ) );
				continue;
			}
			autoany_mark_bad_update( $type, $id ); // A different version is offered now, or the unproven entry has expired.
		}
		$info = is_object( $offers ) && isset( $offers->response[ $id ] ) ? (array) $offers->response[ $id ] : array(); // Plugins: object, themes: array.
		if ( isset( $offers->response[ $id ] ) && empty( $info['package'] ) ) {
			/* translators: %s: plugin file or theme folder. */
			$notes[] = sprintf( __( '%s: WordPress cannot download this update automatically (a licence may be needed), so it is skipped.', 'perforks-workflow-automations' ), $id );
			continue;
		}
		if ( ( ! empty( $info['requires_php'] ) && ! is_php_version_compatible( $info['requires_php'] ) ) || ( ! empty( $info['requires'] ) && ! is_wp_version_compatible( $info['requires'] ) ) ) {
			/* translators: 1: plugin/theme, 2: version. */
			$notes[] = sprintf( __( '%1$s: version %2$s needs a newer PHP or WordPress than this site has, so it is skipped.', 'perforks-workflow-automations' ), $id, $offered );
			continue;
		}
		$old    = autoany_item_version( $type, $id );
		$backup = null;
		if ( $rollback ) {
			$backup = AutoAny_Rollback::backup( $type, $id );
			if ( is_wp_error( $backup ) ) {
				/* translators: 1: plugin/theme, 2: reason. */
				$failed[] = sprintf( __( '%1$s not updated: no rollback copy could be made (%2$s)', 'perforks-workflow-automations' ), $id, $backup->get_error_message() );
				continue;
			}
		}
		$was_active  = 'plugin' === $type && is_plugin_active( $id );
		$was_network = $was_active && is_multisite() && is_plugin_active_for_network( $id );

		$upgrader = 'theme' === $type ? new Theme_Upgrader( new Automatic_Upgrader_Skin() ) : new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
		$result   = $upgrader->upgrade( $id, array( 'clear_update_cache' => false ) ); // The next items still need the offered updates; they are cleared after the loop.
		$new      = autoany_item_version( $type, $id );

		if ( is_wp_error( $result ) || ! $result ) {
			// A failed install skips upgrader_post_install, which would undo what upgrader_pre_install did: switch
			// maintenance mode off (turned on for an active plugin in WP-Cron and for the active theme) and put
			// WordPress' own temporary copy back now instead of at shutdown.
			if ( ( $was_active && wp_doing_cron() ) || ( 'theme' === $type && get_stylesheet() === $id ) ) {
				$upgrader->maintenance_mode( false );
			}
			$upgrader->restore_temp_backup(); // The shutdown call then finds nothing left to do.
			$new = autoany_item_version( $type, $id );

			$reason = is_wp_error( $result ) ? $result->get_error_message() : '';
			if ( '' === $reason && is_wp_error( $upgrader->skin->result ) ) {
				$reason = $upgrader->skin->result->get_error_message();
			}
			if ( '' === $reason && method_exists( $upgrader->skin, 'get_upgrade_messages' ) ) {
				$messages = array_filter( array_map( 'wp_strip_all_tags', (array) $upgrader->skin->get_upgrade_messages() ) );
				$reason   = $messages ? (string) end( $messages ) : '';
			}
			if ( '' === $reason ) {
				$reason = __( 'the update did not install', 'perforks-workflow-automations' );
			}
			// WordPress restores its own temporary copy on a failed install; ours is the safety net if that did not
			// bring the previous version back.
			$kept = '';
			if ( $backup && $new !== $old ) {
				$restored = AutoAny_Rollback::restore( $backup );
				if ( is_wp_error( $restored ) ) {
					$kept   = ' ' . $restored->get_error_message() . ' ' . autoany_rollback_kept_note( $backup );
					$backup = null; // Do not delete the copy: it is the only one left of the previous version.
				}
				$new = autoany_item_version( $type, $id );
			}
			if ( $was_active ) {
				$inactive = autoany_reactivate_plugin( $id, $was_network ); // Only now: activation needs the files back in place.
				if ( '' !== $inactive ) {
					/* translators: %s: reason. */
					$kept .= ' ' . sprintf( __( 'The plugin is now inactive: %s', 'perforks-workflow-automations' ), $inactive );
				}
			}
			/* translators: 1: plugin/theme, 2: reason, 3: version still installed. */
			$failed[] = sprintf( __( '%1$s: update failed (%2$s), still on %3$s', 'perforks-workflow-automations' ), $id, $reason, $new ? $new : '?' ) . $kept;
			AutoAny_Rollback::discard( $backup );
			continue;
		}

		// The upgrader may deactivate during the swap; keep the site as it was. A new version that cannot be
		// activated (it needs a newer PHP or WordPress, say) is handled like one that broke the site.
		$verdict = true;
		if ( $was_active ) {
			$inactive = autoany_reactivate_plugin( $id, $was_network );
			if ( '' !== $inactive ) {
				/* translators: %s: reason. */
				$verdict = new WP_Error( 'autoany_reactivate', sprintf( __( 'the plugin could not be activated again: %s', 'perforks-workflow-automations' ), $inactive ) );
			}
		}
		if ( true === $verdict && $check ) {
			$verdict = autoany_health_after( $before );
		}

		if ( is_wp_error( $verdict ) ) {
			if ( $backup ) {
				$restored = AutoAny_Rollback::restore( $backup );
				$after    = $restored;
				if ( ! is_wp_error( $restored ) && $was_active ) {
					$inactive = autoany_reactivate_plugin( $id, $was_network );
					if ( '' !== $inactive ) {
						/* translators: %s: reason. */
						$after = new WP_Error( 'autoany_reactivate', sprintf( __( 'The plugin is now inactive: %s', 'perforks-workflow-automations' ), $inactive ) );
					}
				}
				if ( ! is_wp_error( $after ) ) {
					$after = autoany_health_after( $before );
				}
				$rolled[] = array(
					'id'      => $id,
					'from'    => $new,
					'to'      => autoany_item_version( $type, $id ),
					'reason'  => $verdict->get_error_message(),
					'fixed'   => ! is_wp_error( $after ),
					'restore' => is_wp_error( $restored ) ? $restored->get_error_message() . ' ' . autoany_rollback_kept_note( $backup ) : ( is_wp_error( $after ) && 'autoany_reactivate' === $after->get_error_code() ? $after->get_error_message() : '' ),
				);
				// Remember the version, so that a recipe that runs every day does not install and roll it back every
				// day. When the site still has errors after the rollback the version is not proven guilty, so it is
				// only skipped for a few days.
				autoany_mark_bad_update( $type, $id, '' !== $offered ? $offered : $new, ! is_wp_error( $after ) );
				if ( is_wp_error( $restored ) ) {
					$backup = null; // Do not delete the copy: it is the only one left of the previous version.
				}
				if ( is_wp_error( $after ) ) {
					// The site is still broken after the rollback: take a new baseline, so that the next items
					// are not blamed (and rolled back, and remembered as bad) for a problem that is not theirs.
					$before    = autoany_health_probe();
					$unchecked = autoany_health_baseline_note( $before );
					if ( '' !== $unchecked && ! in_array( $unchecked, $notes, true ) ) {
						$notes[] = $unchecked;
					}
				}
			} else {
				/* translators: 1: plugin/theme, 2: versions, 3: reason. */
				$failed[] = sprintf( __( '%1$s %2$s may have broken the site: %3$s', 'perforks-workflow-automations' ), $id, $old . ' → ' . $new, $verdict->get_error_message() );
			}
			AutoAny_Rollback::discard( $backup );
			continue;
		}

		AutoAny_Rollback::discard( $backup );
		autoany_mark_bad_update( $type, $id ); // It works now: forget an earlier bad version.
		$updated[] = $id . ' ' . $old . ' → ' . $new;
	}

	if ( 'plugin' === $type ) {
		wp_clean_plugins_cache();
	} else {
		wp_clean_themes_cache();
	}

	$lines      = array();
	$files_only = __( 'Only the files were restored: changes that the update made to the database are not undone.', 'perforks-workflow-automations' );
	if ( $updated ) {
		/* translators: 1: count, 2: list. */
		$lines[] = sprintf( __( 'Updated %1$d: %2$s', 'perforks-workflow-automations' ), count( $updated ), implode( ', ', $updated ) );
	}
	foreach ( $rolled as $r ) {
		$lines[] = $r['fixed']
			/* translators: 1: item, 2: broken version, 3: restored version, 4: reason. */
			? sprintf( __( 'ROLLED BACK %1$s: version %2$s broke the site (%4$s); %3$s is back and the site works again.', 'perforks-workflow-automations' ), $r['id'], $r['from'], $r['to'], $r['reason'] ) . ' ' . $files_only
			/* translators: 1: item, 2: broken version, 3: reason, 4: restore error or note. */
			: sprintf( __( 'ROLLED BACK %1$s from %2$s (%3$s), but the site still has errors — check it now. %4$s', 'perforks-workflow-automations' ), $r['id'], $r['from'], $r['reason'], $r['restore'] );
	}
	$lines = array_merge( $lines, $failed, $notes );

	$data = array(
		'updated'     => $updated,
		'rolled_back' => wp_list_pluck( $rolled, 'id' ),
		'failed'      => $failed,
	);
	if ( $rolled || $failed ) {
		return new WP_Error( 'autoany_update_problems', implode( "\n", $lines ), $data );
	}
	$data['message'] = $lines ? implode( "\n", $lines ) : __( 'Nothing to update.', 'perforks-workflow-automations' );
	return $data;
}

/**
 * The updates WordPress currently offers, as "id@version" => label.
 *
 * @param string $type    'plugin'|'theme'|'core'.
 * @param mixed  $value   The update transient value.
 * @return array
 */
function autoany_offered_updates( $type, $value ) {
	$out = array();
	if ( ! is_object( $value ) ) {
		return $out;
	}
	if ( 'core' === $type ) {
		$installed = (string) get_bloginfo( 'version' );
		foreach ( isset( $value->updates ) ? (array) $value->updates : array() as $offer ) {
			// "upgrade" is an offer for a manual update, "autoupdate" a minor release the site may install on its own.
			if ( isset( $offer->response, $offer->current ) && in_array( $offer->response, array( 'upgrade', 'autoupdate' ), true ) && version_compare( (string) $offer->current, $installed, '>' ) ) {
				$out[ 'wordpress@' . $offer->current ] = 'WordPress ' . $offer->current;
			}
		}
		return $out;
	}
	foreach ( isset( $value->response ) ? (array) $value->response : array() as $id => $info ) {
		$info    = (array) $info;
		$version = isset( $info['new_version'] ) ? (string) $info['new_version'] : '';
		if ( '' === $version ) {
			continue;
		}
		if ( 'plugin' === $type ) {
			$file = WP_PLUGIN_DIR . '/' . $id;
			$name = file_exists( $file ) ? get_file_data( $file, array( 'Name' => 'Plugin Name' ) )['Name'] : $id;
		} else {
			$name = wp_get_theme( $id )->get( 'Name' );
		}
		$out[ $id . '@' . $version ] = ( $name ? $name : $id ) . ' ' . autoany_item_version( $type, $id ) . ' → ' . $version;
	}
	return $out;
}

/**
 * When WordPress stores fresh update information, announce the updates not seen before.
 * Each new version is announced once (hook: autoany_updates_found).
 *
 * @param mixed  $value     Transient value.
 * @param int    $ttl       Expiration (unused).
 * @param string $transient Transient name.
 */
function autoany_detect_new_updates( $value, $ttl = 0, $transient = '' ) {
	$map  = array(
		'update_plugins' => 'plugin',
		'update_themes'  => 'theme',
		'update_core'    => 'core',
	);
	$type = isset( $map[ $transient ] ) ? $map[ $transient ] : '';
	if ( '' === $type || ! is_object( $value ) || ( 'core' !== $type && ! isset( $value->response ) ) ) {
		return;
	}
	$offered = autoany_offered_updates( $type, $value );
	$seen    = get_option( 'autoany_seen_updates', array() );
	$seen    = is_array( $seen ) ? $seen : array();
	$before  = isset( $seen[ $type ] ) ? (array) $seen[ $type ] : null;
	$new     = null === $before ? array() : array_diff_key( $offered, array_flip( $before ) ); // First run only remembers.

	$seen[ $type ] = array_keys( $offered );
	update_option( 'autoany_seen_updates', $seen, false );

	if ( $new ) {
		/**
		 * New updates appeared.
		 *
		 * @param string   $type  plugin|theme|core.
		 * @param string[] $items Labels such as "Yoast SEO 28.9 → 29.0".
		 */
		do_action( 'autoany_updates_found', $type, array_values( $new ) );
	}
}
foreach ( array( 'update_plugins', 'update_themes', 'update_core' ) as $autoany_transient ) {
	add_action( 'set_site_transient_' . $autoany_transient, 'autoany_detect_new_updates', 10, 3 );
}
unset( $autoany_transient );

/**
 * The WordPress release the core step should install, or null.
 *
 * get_core_updates() drops the "autoupdate" offers, and the newest release of the site's own branch (a security or
 * maintenance release) is often offered only that way, so those come from the update transient. A major release is
 * only taken when it is also offered for a manual update, which respects releases dismissed in the dashboard.
 *
 * @param string $current Installed version.
 * @param bool   $major   Whether major releases are wanted too.
 * @return object|null
 */
function autoany_core_offer( $current, $major ) {
	$branch     = implode( '.', array_slice( explode( '.', $current ), 0, 2 ) );
	$candidates = array();
	$manual     = array(); // Versions offered (and not dismissed) for a manual update.
	foreach ( (array) get_core_updates() as $candidate ) {
		if ( isset( $candidate->response, $candidate->current ) && 'upgrade' === $candidate->response ) {
			$candidates[]                           = $candidate;
			$manual[ (string) $candidate->current ] = true;
		}
	}
	$from_api = get_site_transient( 'update_core' );
	if ( isset( $from_api->updates ) && is_array( $from_api->updates ) ) {
		foreach ( $from_api->updates as $candidate ) {
			if ( isset( $candidate->response, $candidate->current ) && 'autoupdate' === $candidate->response ) {
				$candidates[] = $candidate;
			}
		}
	}
	$offer = null;
	foreach ( $candidates as $candidate ) {
		if ( ! isset( $candidate->current, $candidate->packages ) || version_compare( $candidate->current, $current, '<=' ) ) {
			continue;
		}
		$is_minor = 0 === strpos( $candidate->current, $branch . '.' );
		if ( ! $is_minor && ( ! $major || ! isset( $manual[ (string) $candidate->current ] ) ) ) {
			continue;
		}
		// On equal versions prefer the "autoupdate" offer: it carries the rollback package that attempt_rollback uses.
		if ( ! $offer || version_compare( $candidate->current, $offer->current, '>' )
			|| ( version_compare( $candidate->current, $offer->current, '=' ) && 'autoupdate' === $candidate->response && 'autoupdate' !== $offer->response ) ) {
			$offer = $candidate;
		}
	}
	return $offer;
}

/**
 * The work of the "Update WordPress itself" step, run while the update lock is held.
 *
 * @param array $args Step args (major, health).
 * @return array|WP_Error
 */
function autoany_update_core_locked( array $args ) {
	wp_version_check( array(), true );
	$current = get_bloginfo( 'version' );
	$offer   = autoany_core_offer( $current, ! empty( $args['major'] ) );
	if ( ! $offer ) {
		/* translators: %s: version. */
		return array( 'message' => sprintf( __( 'WordPress %s is up to date (for the chosen kind of releases).', 'perforks-workflow-automations' ), $current ) );
	}
	$before   = $args['health'] ? autoany_health_probe() : null;
	$upgrader = new Core_Upgrader( new Automatic_Upgrader_Skin() );
	$result   = $upgrader->upgrade( $offer, array( 'attempt_rollback' => true ) );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( ! $result ) {
		return new WP_Error( 'autoany_core_fs', __( 'WordPress could not access its own files to update itself (the WordPress folder is not writable by the server), so nothing was updated.', 'perforks-workflow-automations' ) );
	}
	$message = sprintf(
		/* translators: 1: old version, 2: new version. */
		__( 'WordPress %1$s → %2$s', 'perforks-workflow-automations' ),
		$current,
		$offer->current
	);
	if ( $args['health'] ) {
		$verdict = autoany_health_after( $before );
		if ( is_wp_error( $verdict ) ) {
			/* translators: 1: what was done, 2: problem. */
			return new WP_Error( 'autoany_core_health', sprintf( __( '%1$s, but the site now has errors: %2$s — check it now.', 'perforks-workflow-automations' ), $message, $verdict->get_error_message() ) );
		}
		$unchecked = autoany_health_baseline_note( $before );
		if ( '' !== $unchecked ) {
			$message .= "\n" . $unchecked;
		}
	}
	return array( 'message' => $message );
}

/**
 * The work of the "Update translations" step, run while the update lock is held. Each pack gets a fresh upgrader:
 * inside one bulk run a failed pack would repeat the result of the pack before it.
 *
 * @return array|WP_Error
 */
function autoany_update_translations_locked() {
	wp_update_plugins();
	wp_update_themes();
	$updates = wp_get_translation_updates();
	if ( empty( $updates ) ) {
		return array( 'message' => __( 'All translations are up to date.', 'perforks-workflow-automations' ) );
	}
	$ok     = 0;
	$reason = '';
	foreach ( $updates as $update ) {
		$upgrader = new Language_Pack_Upgrader( new Automatic_Upgrader_Skin() );
		$result   = $upgrader->upgrade( $update, array( 'clear_update_cache' => false ) );
		if ( is_array( $result ) && $result ) {
			++$ok;
			continue;
		}
		if ( is_wp_error( $result ) ) {
			$reason = $result->get_error_message();
		} else {
			$messages = array_filter( array_map( 'wp_strip_all_tags', (array) $upgrader->skin->get_upgrade_messages() ) );
			$reason   = $messages ? (string) end( $messages ) : $reason;
		}
		if ( false === $result ) {
			break; // The file system cannot be reached: the other packs would fail the same way.
		}
	}
	wp_clean_update_cache();
	if ( $ok < count( $updates ) ) {
		/* translators: 1: number updated, 2: number offered, 3: last reason (may be empty). */
		return new WP_Error( 'autoany_translations', trim( sprintf( __( 'Updated %1$d of %2$d translation packs. %3$s', 'perforks-workflow-automations' ), $ok, count( $updates ), $reason ) ) );
	}
	return array(
		/* translators: %d: count. */
		'message' => sprintf( __( 'Updated %d translation packs.', 'perforks-workflow-automations' ), $ok ),
	);
}

add_action(
	'autoany_register',
	function () {
		$group = __( 'Updates', 'perforks-workflow-automations' );

		AutoAny_Registry::trigger(
			'updates/available',
			array(
				'label'         => __( 'A new update is available', 'perforks-workflow-automations' ),
				'group'         => $group,
				'hook'          => 'autoany_updates_found',
				'accepted_args' => 2,
				'fields'        => array(
					'type' => array(
						'type'    => 'select',
						'label'   => __( 'For', 'perforks-workflow-automations' ),
						'default' => 'any',
						'options' => array(
							'any'    => __( 'Plugins, themes or WordPress', 'perforks-workflow-automations' ),
							'plugin' => __( 'Plugins', 'perforks-workflow-automations' ),
							'theme'  => __( 'Themes', 'perforks-workflow-automations' ),
							'core'   => __( 'WordPress itself', 'perforks-workflow-automations' ),
						),
					),
				),
				'context'       => function ( $hook_args, $args ) {
					list( $type, $items ) = array_pad( $hook_args, 2, array() );
					if ( 'any' !== $args['type'] && $args['type'] !== $type ) {
						return false;
					}
					return array(
						'type'  => (string) $type,
						'items' => implode( ', ', (array) $items ),
						'count' => count( (array) $items ),
					);
				},
				'tokens'        => array( 'trigger.type', 'trigger.items', 'trigger.count' ),
			)
		);

		AutoAny_Registry::action(
			'updates/core',
			array(
				'label'     => __( 'Update WordPress itself', 'perforks-workflow-automations' ),
				'group'     => $group,
				'dangerous' => true,
				'fields'    => array(
					'major'  => array(
						'type'  => 'bool',
						'label' => __( 'Also major versions (off = only security and maintenance releases)', 'perforks-workflow-automations' ),
					),
					'health' => array(
						'type'    => 'bool',
						'label'   => __( 'Check the site after the update', 'perforks-workflow-automations' ),
						'default' => true,
					),
				),
				'run'       => function ( $args ) {
					autoany_load_upgrader();
					$can = autoany_can_write_files( 'update_core' );
					if ( is_wp_error( $can ) ) {
						return $can;
					}
					if ( ! current_user_can( 'update_core' ) ) {
						return new WP_Error( 'autoany_core_cap', __( 'The recipe owner may not update WordPress.', 'perforks-workflow-automations' ) );
					}
					return autoany_with_update_lock(
						function () use ( $args ) {
							return autoany_update_core_locked( $args );
						}
					);
				},
			)
		);

		$selection_fields = array(
			'mode'     => array(
				'tokens'  => false,
				'type'    => 'select',
				'label'   => __( 'Which', 'perforks-workflow-automations' ),
				'default' => 'all',
				'options' => array(
					'all'    => __( 'All with an update', 'perforks-workflow-automations' ),
					'only'   => __( 'Only these', 'perforks-workflow-automations' ),
					'except' => __( 'All except these', 'perforks-workflow-automations' ),
				),
			),
			'list'     => array(
				'tokens'  => false,
				'type'    => 'list',
				'label'   => __( 'Plugins or themes', 'perforks-workflow-automations' ),
				'suggest' => 'plugins_or_themes',
				'show_if' => array( 'mode' => array( 'only', 'except' ) ),
			),
			'health'   => array(
				'type'    => 'bool',
				'label'   => __( 'Check the site after each update', 'perforks-workflow-automations' ),
				'default' => true,
			),
			'rollback' => array(
				'type'    => 'bool',
				'label'   => __( 'Roll back an update that breaks the site', 'perforks-workflow-automations' ),
				'default' => true,
				'show_if' => array( 'health' => array( true ) ),
			),
		);

		$pick = function ( array $available, array $args ) {
			$list = (array) $args['list'];
			if ( 'only' === $args['mode'] ) {
				return array_values( array_intersect( $available, $list ) );
			}
			if ( 'except' === $args['mode'] ) {
				return array_values( array_diff( $available, $list ) );
			}
			return $available;
		};

		AutoAny_Registry::action(
			'updates/plugins',
			array(
				'label'     => __( 'Update plugins', 'perforks-workflow-automations' ),
				'group'     => $group,
				'dangerous' => true,
				'fields'    => $selection_fields,
				'run'       => function ( $args ) use ( $pick ) {
					autoany_load_upgrader();
					$can = autoany_can_write_files( 'update_plugins' );
					if ( is_wp_error( $can ) ) {
						return $can;
					}
					return autoany_with_update_lock(
						function () use ( $args, $pick ) {
							wp_update_plugins();
							$transient = get_site_transient( 'update_plugins' );
							$plugins   = $pick( isset( $transient->response ) ? array_keys( (array) $transient->response ) : array(), $args );
							if ( empty( $plugins ) ) {
								return array(
									'message' => __( 'All plugins are up to date.', 'perforks-workflow-automations' ),
									'updated' => array(),
								);
							}
							return autoany_update_items( 'plugin', $plugins, $args );
						}
					);
				},
			)
		);

		AutoAny_Registry::action(
			'updates/themes',
			array(
				'label'     => __( 'Update themes', 'perforks-workflow-automations' ),
				'group'     => $group,
				'dangerous' => true,
				'fields'    => $selection_fields,
				'run'       => function ( $args ) use ( $pick ) {
					autoany_load_upgrader();
					$can = autoany_can_write_files( 'update_themes' );
					if ( is_wp_error( $can ) ) {
						return $can;
					}
					return autoany_with_update_lock(
						function () use ( $args, $pick ) {
							wp_update_themes();
							$transient = get_site_transient( 'update_themes' );
							$themes    = $pick( isset( $transient->response ) ? array_keys( (array) $transient->response ) : array(), $args );
							if ( empty( $themes ) ) {
								return array( 'message' => __( 'All themes are up to date.', 'perforks-workflow-automations' ) );
							}
							return autoany_update_items( 'theme', $themes, $args );
						}
					);
				},
			)
		);

		AutoAny_Registry::action(
			'updates/translations',
			array(
				'label' => __( 'Update translations', 'perforks-workflow-automations' ),
				'group' => $group,
				'run'   => function () {
					autoany_load_upgrader();
					$can = autoany_can_write_files( 'update_languages' );
					if ( is_wp_error( $can ) ) {
						return $can;
					}
					return autoany_with_update_lock( 'autoany_update_translations_locked' );
				},
			)
		);
	}
);
