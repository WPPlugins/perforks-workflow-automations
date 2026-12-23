<?php
/**
 * Reads the code of WordPress, of every installed plugin and of the active theme, and lists every hook it fires
 * (do_action / apply_filters), with the number of arguments and what the docblock says about them.
 *
 * The code is only read (PHP tokenizer), never run. Scanning happens in the background, in slices, so big plugins
 * such as WooCommerce never slow down a page. The result feeds the "any hook" trigger, the "run a hook" action,
 * the builder and the Discover screen.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Static hook scanner.
 */
final class AutoAny_Hooks {

	const SCANS     = 'autoany_hook_scans';   // source => [ name, version, count, scanned, status ].
	const WORK      = 'autoany_hookscan_';    // + md5(source): state of a scan in progress.
	const JOB       = 'autoany_scan_hooks';   // Action Scheduler hook.
	const SLICE     = 15;                     // Seconds per background slice.
	const MAX_FILES = 6000;
	const MAX_BYTES = 400000;                 // Bigger files are not read: tokenising them can use up the memory.
	const BIG_BYTES = 100000;                 // Above this, the progress is saved before the file is read.

	/**
	 * Calls that fire a hook: function name => [ type, whether arguments come as one array ].
	 *
	 * @var array
	 */
	private static $calls = array(
		'do_action'                => array( 'action', false ),
		'do_action_ref_array'      => array( 'action', true ),
		'do_action_deprecated'     => array( 'action', true ),
		'apply_filters'            => array( 'filter', false ),
		'apply_filters_ref_array'  => array( 'filter', true ),
		'apply_filters_deprecated' => array( 'filter', true ),
	);

	/**
	 * Wire up.
	 */
	public static function init() {
		add_action( self::JOB, array( __CLASS__, 'run_job' ), 10, 1 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'queue_changed' ), 20, 0 );
		add_action( 'activated_plugin', array( __CLASS__, 'queue_changed' ), 20, 0 );
		add_action( 'switch_theme', array( __CLASS__, 'queue_changed' ), 20, 0 );
		// A plugin or theme deleted from its screen: its hooks leave the list now, not at the next daily check.
		add_action( 'deleted_plugin', array( __CLASS__, 'on_deleted' ), 20, 0 );
		add_action( 'deleted_theme', array( __CLASS__, 'queue_changed' ), 20, 0 );
		add_action( 'autoany_cleanup', array( __CLASS__, 'queue_changed' ), 20, 0 ); // Daily: catch updates made outside WordPress (FTP, git).
	}

	/* ------------------------------------------------------------------ sources */

	/**
	 * Everything that can be scanned: core, every installed plugin, the active theme (and its parent).
	 *
	 * @return array source key => [ name, version, dir, kind, file? ]
	 */
	public static function sources() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out = array(
			'core' => array(
				'name'    => 'WordPress',
				'version' => get_bloginfo( 'version' ),
				'dirs'    => array( ABSPATH . WPINC, ABSPATH . 'wp-admin/includes' ),
				'kind'    => 'core',
			),
		);
		foreach ( get_plugins() as $file => $data ) {
			if ( plugin_basename( AUTOANY_FILE ) === $file ) {
				continue;
			}
			$dir                        = dirname( WP_PLUGIN_DIR . '/' . $file );
			$out[ 'plugin:' . $file ] = array(
				'name'    => $data['Name'],
				'version' => (string) $data['Version'],
				'dirs'    => array( '.' === dirname( $file ) ? WP_PLUGIN_DIR . '/' . $file : $dir ),
				'kind'    => 'plugin',
				'file'    => $file,
				'active'  => is_plugin_active( $file ),
			);
		}
		$themes = array_unique( array( get_stylesheet(), get_template() ) );
		foreach ( $themes as $slug ) {
			$theme = wp_get_theme( $slug );
			if ( $theme->exists() ) {
				$out[ 'theme:' . $slug ] = array(
					'name'    => $theme->get( 'Name' ),
					'version' => (string) $theme->get( 'Version' ),
					'dirs'    => array( $theme->get_stylesheet_directory() ),
					'kind'    => 'theme',
				);
			}
		}
		return $out;
	}

	/**
	 * Scan state of every source.
	 *
	 * @return array
	 */
	public static function scans() {
		$scans = get_option( self::SCANS, array() );
		return is_array( $scans ) ? $scans : array();
	}

	/**
	 * A plugin was deleted: update the list now.
	 */
	public static function on_deleted() {
		// WordPress empties its list of installed plugins only after this hook; without this the deleted one would still count.
		if ( function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache( false );
		}
		self::queue_changed();
	}

	/**
	 * Queue a scan for every source whose version changed (or that was never scanned), and forget removed ones.
	 *
	 * A scan whose job is gone (it died, or the plugin was deactivated meanwhile) gets a new job, which continues
	 * from the progress that was saved.
	 *
	 * @param bool $start True from a screen that needs the list: start the first scan if none was made yet.
	 */
	public static function queue_changed( $start = false ) {
		// Nothing is read until an administrator opens a screen that uses the list (Discover or the recipe editor):
		// activating the plugin, or another plugin, must not start reading the code of the whole site.
		if ( true !== $start && ! self::scans() ) {
			return;
		}
		$sources = self::sources();
		$scans   = self::scans();
		foreach ( $sources as $key => $src ) {
			$known = isset( $scans[ $key ] ) ? $scans[ $key ] : null;
			if ( ! $known || (string) $known['version'] !== (string) $src['version'] || 'done' !== $known['status'] ) {
				if ( $known && in_array( $known['status'], array( 'running', 'queued' ), true ) && function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::JOB, array( $key ), AUTOANY_GROUP ) ) {
					// Marked as being read, but no job is waiting or running for it: start one. The saved progress is kept.
					as_enqueue_async_action( self::JOB, array( $key ), AUTOANY_GROUP );
				} elseif ( ! $known || 'running' !== $known['status'] ) {
					self::queue( $key );
				}
			}
		}
		$removed = array_diff( array_keys( $scans ), array_keys( $sources ) );
		if ( $removed ) {
			global $wpdb;
			foreach ( $removed as $key ) {
				unset( $scans[ $key ] );
				$wpdb->delete( AutoAny_DB::hooks(), array( 'source' => $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			}
			update_option( self::SCANS, $scans, false );
		}
	}

	/**
	 * Queue a (re)scan of one source, or of all with 'all'.
	 *
	 * @param string $key Source key or 'all'.
	 * @return int Number of scans queued.
	 */
	public static function queue( $key ) {
		$sources = self::sources();
		$keys    = 'all' === $key ? array_keys( $sources ) : ( isset( $sources[ $key ] ) ? array( $key ) : array() );
		$scans   = self::scans();
		foreach ( $keys as $k ) {
			delete_option( self::WORK . md5( $k ) );
			$scans[ $k ] = array(
				'name'    => $sources[ $k ]['name'],
				'version' => $sources[ $k ]['version'],
				'count'   => isset( $scans[ $k ]['count'] ) ? $scans[ $k ]['count'] : 0,
				'scanned' => isset( $scans[ $k ]['scanned'] ) ? $scans[ $k ]['scanned'] : 0,
				'status'  => 'queued',
			);
			if ( function_exists( 'as_enqueue_async_action' ) && ! as_has_scheduled_action( self::JOB, array( $k ), AUTOANY_GROUP ) ) {
				as_enqueue_async_action( self::JOB, array( $k ), AUTOANY_GROUP );
			}
		}
		update_option( self::SCANS, $scans, false );
		return count( $keys );
	}

	/**
	 * Background job: scan one source for SLICE seconds, then continue in a new job if needed.
	 *
	 * @param string $key Source key.
	 */
	public static function run_job( $key ) {
		$done = self::scan( (string) $key, self::SLICE );
		if ( ! $done && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::JOB, array( (string) $key ), AUTOANY_GROUP );
		}
	}

	/**
	 * Scan a source (or continue a scan). With $budget = 0 it runs to the end (WP-CLI).
	 *
	 * Rows are written under a temporary source key and swapped in at the end, so lookups keep working during a rescan.
	 *
	 * @param string $key    Source key.
	 * @param int    $budget Seconds.
	 * @return bool Finished.
	 */
	public static function scan( $key, $budget = 0 ) {
		global $wpdb;
		$sources = self::sources();
		if ( ! isset( $sources[ $key ] ) || ! AutoAny_DB::ready() ) {
			return true;
		}
		$src   = $sources[ $key ];
		$table = AutoAny_DB::hooks();
		$tmp   = '~' . $key;
		$wkey  = self::WORK . md5( $key );
		$work  = get_option( $wkey );
		$start = microtime( true );
		if ( ! is_array( $work ) || ! isset( $work['pos'], $work['version'] ) || (string) $src['version'] !== $work['version'] ) {
			// Nothing to continue, or the source was updated since (its list of files is not the same): start from the first file.
			$work = array(
				'pos'     => 0,
				'version' => (string) $src['version'],
			);
			$wpdb->delete( $table, array( 'source' => $tmp ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		}

		// What this scan already stored: name => [ id, has summary, occurrences ].
		$seen = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, summary, occurrences FROM %i WHERE source = %s', $table, $tmp ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$seen[ $row['name'] ] = array( (int) $row['id'], self::documented( (string) $row['summary'] ), (int) $row['occurrences'] );
		}
		$dirty = array();
		self::set_status( $key, $src, 'running', count( $seen ) );

		$files = self::files( $src['dirs'] );
		$count = count( $files );
		$base  = wp_normalize_path( 'core' === $src['kind'] ? ABSPATH : ( 'theme' === $src['kind'] ? get_theme_root() : WP_PLUGIN_DIR ) );
		while ( $work['pos'] < $count ) {
			$file = $files[ $work['pos'] ];
			++$work['pos'];
			$size = is_file( $file ) ? (int) filesize( $file ) : 0;
			if ( $size > self::BIG_BYTES && $size <= self::MAX_BYTES ) {
				// Reading a big file can use up the memory. Save the progress as if it was read already, so that a job
				// that dies here continues with the next file instead of dying on this one again.
				self::save_occurrences( $dirty );
				$dirty = array();
				update_option( $wkey, $work, false );
			}
			$rel = ltrim( substr( wp_normalize_path( $file ), strlen( $base ) ), '/' );
			foreach ( self::scan_file( $file ) as $hook ) {
				$name = $hook['name'];
				if ( 0 === strpos( $name, 'autoany_' ) ) {
					continue;
				}
				$row = array(
					'source'     => $tmp,
					'name'       => $name,
					'type'       => $hook['t'],
					'args'       => (int) $hook['n'],
					'params'     => wp_json_encode( $hook['p'] ),
					'summary'    => $hook['s'],
					'file'       => substr( $rel . ':' . $hook['line'], 0, 255 ),
					'dynamic'    => $hook['d'] ? 1 : 0,
					'deprecated' => $hook['x'] ? 1 : 0,
				);
				if ( ! isset( $seen[ $name ] ) ) {
					// Stored as 0 until the counters are flushed together with the position: after a crash the files
					// since the last saved position are read again, and must not be counted twice.
					$row['occurrences'] = 0;
					$wpdb->insert( $table, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
					if ( $wpdb->insert_id ) {
						$seen[ $name ]              = array( (int) $wpdb->insert_id, self::documented( $hook['s'] ), 1 );
						$dirty[ $seen[ $name ][0] ] = 1;
					}
					continue;
				}
				++$seen[ $name ][2];
				$dirty[ $seen[ $name ][0] ] = $seen[ $name ][2];
				if ( ! $seen[ $name ][1] && self::documented( $hook['s'] ) ) {
					// Keep the best documented place where the hook is fired.
					unset( $row['source'] );
					$wpdb->update( $table, $row, array( 'id' => $seen[ $name ][0] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
					$seen[ $name ][1] = true;
				}
			}
			if ( $budget && ( microtime( true ) - $start ) > $budget ) {
				self::save_occurrences( $dirty );
				update_option( $wkey, $work, false );
				self::set_status( $key, $src, 'running', count( $seen ) );
				return false;
			}
		}
		self::save_occurrences( $dirty );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET occurrences = 1 WHERE source = %s AND occurrences = 0', $table, $tmp ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.

		$wpdb->delete( $table, array( 'source' => $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$wpdb->update( $table, array( 'source' => $key ), array( 'source' => $tmp ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		delete_option( $wkey );
		self::$info = array();
		self::set_status( $key, $src, 'done', count( $seen ), time() );
		return true;
	}

	/**
	 * Whether a summary is the hook's own documentation. "This action is documented in wp-includes/post.php" only
	 * points elsewhere: the place it points to, once read, has the real summary and argument names.
	 *
	 * @param string $summary Summary.
	 * @return bool
	 */
	private static function documented( $summary ) {
		return '' !== (string) $summary && ! preg_match( '/^This (action|filter|hook) is documented in\b/i', (string) $summary );
	}

	/**
	 * Write the occurrence counters collected in memory.
	 *
	 * @param int[] $dirty id => occurrences.
	 */
	private static function save_occurrences( array $dirty ) {
		global $wpdb;
		foreach ( $dirty as $id => $occurrences ) {
			$wpdb->update( AutoAny_DB::hooks(), array( 'occurrences' => (int) $occurrences ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		}
	}

	/**
	 * Store the status of a source.
	 *
	 * @param string $key     Source.
	 * @param array  $src     Source data.
	 * @param string $status  queued|running|done.
	 * @param int    $count   Hooks found.
	 * @param int    $scanned Time finished.
	 */
	private static function set_status( $key, array $src, $status, $count, $scanned = 0 ) {
		$scans         = self::scans();
		$scans[ $key ] = array(
			'name'    => $src['name'],
			'version' => $src['version'],
			'count'   => (int) $count,
			'scanned' => $scanned ? $scanned : ( isset( $scans[ $key ]['scanned'] ) ? $scans[ $key ]['scanned'] : 0 ),
			'status'  => $status,
		);
		update_option( self::SCANS, $scans, false );
	}

	/**
	 * PHP files of a source, without dependencies, tests and build tools.
	 *
	 * @param string[] $dirs Folders (or a single file).
	 * @return string[]
	 */
	public static function files( array $dirs ) {
		$skip  = array( 'vendor', 'node_modules', 'tests', 'test', '.git', 'bin', 'languages', 'stubs' );
		$files = array();
		foreach ( $dirs as $dir ) {
			if ( is_file( $dir ) ) {
				$files[] = $dir;
				continue;
			}
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$stack = array( $dir );
			while ( $stack && count( $files ) < self::MAX_FILES ) {
				$current = array_pop( $stack );
				$items   = @scandir( $current ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable folders are skipped.
				if ( ! $items ) {
					continue;
				}
				foreach ( $items as $item ) {
					if ( '.' === $item || '..' === $item ) {
						continue;
					}
					$path = $current . '/' . $item;
					if ( is_dir( $path ) ) {
						if ( ! in_array( strtolower( $item ), $skip, true ) && ! is_link( $path ) ) {
							$stack[] = $path;
						}
					} elseif ( '.php' === strtolower( substr( $item, -4 ) ) ) {
						$files[] = $path;
					}
				}
			}
		}
		sort( $files );
		return array_slice( $files, 0, self::MAX_FILES );
	}

	/* ------------------------------------------------------------------ the parser */

	/**
	 * Hooks fired in one PHP file.
	 *
	 * @param string $file File.
	 * @return array[] [ name, line, t (action|filter), n (args), p (params), s (summary), d (dynamic), x (deprecated) ]
	 */
	public static function scan_file( $file ) {
		if ( ! is_readable( $file ) || filesize( $file ) > self::MAX_BYTES ) {
			return array();
		}
		$code = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local PHP file as text.
		if ( false === $code || ( false === stripos( $code, 'do_action' ) && false === stripos( $code, 'apply_filters' ) ) ) {
			return array();
		}
		return self::scan_code( $code );
	}

	/**
	 * Hooks fired in a piece of PHP code.
	 *
	 * @param string $code PHP code.
	 * @return array[]
	 */
	public static function scan_code( $code ) {
		try {
			$tokens = token_get_all( $code );
		} catch ( Throwable $e ) {
			return array();
		}
		$out   = array();
		$count = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$tok = $tokens[ $i ];
			if ( ! is_array( $tok ) || ! in_array( $tok[0], self::name_tokens(), true ) ) {
				continue;
			}
			$fn = strtolower( ltrim( $tok[1], '\\' ) );
			if ( ! isset( self::$calls[ $fn ] ) ) {
				continue;
			}
			// A method or a function definition with that name is not the WordPress function.
			$prev = self::prev_index( $tokens, $i );
			if ( null !== $prev && is_array( $tokens[ $prev ] ) && T_NS_SEPARATOR === $tokens[ $prev ][0] ) {
				// PHP 7 has no token for a whole name: "\do_action" is the WordPress function, "Foo\do_action" is not.
				$prev = self::prev_index( $tokens, $prev );
				if ( null !== $prev && is_array( $tokens[ $prev ] ) && in_array( $tokens[ $prev ][0], array( T_STRING, T_NAMESPACE ), true ) ) {
					continue;
				}
			}
			if ( null !== $prev && ( in_array( $tokens[ $prev ], array( '->', '::' ), true ) || ( is_array( $tokens[ $prev ] ) && in_array( $tokens[ $prev ][0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) ? T_NULLSAFE_OBJECT_OPERATOR : -1 ), true ) ) ) ) {
				continue;
			}
			$open = self::next_index( $tokens, $i );
			if ( null === $open || '(' !== $tokens[ $open ] ) {
				continue;
			}
			$args = self::split_args( $tokens, $open );
			if ( ! $args ) {
				continue;
			}
			list( $name, $dynamic ) = self::hook_name( $args[0] );
			if ( '' === $name ) {
				continue;
			}
			list( $type, $as_array ) = self::$calls[ $fn ];
			if ( $as_array ) {
				$n = isset( $args[1] ) ? self::array_length( $args[1] ) : 0;
			} else {
				$n = count( $args ) - 1;
			}
			$doc    = self::docblock( $tokens, $i );
			$parsed = self::parse_doc( $doc );
			if ( ! $parsed['params'] && ! $as_array && count( $args ) > 1 ) {
				// No documentation: name the arguments after the code that passes them ($order_id, $order->get_id() → id).
				$guess = array();
				foreach ( array_slice( $args, 1 ) as $arg ) {
					$guess[] = array( '', self::guess_name( $arg ), '' );
				}
				if ( array_filter( wp_list_pluck( $guess, 1 ) ) ) {
					$parsed['params'] = $guess;
				}
			}
			if ( $parsed['params'] && ( null === $n || $n < count( $parsed['params'] ) ) ) {
				$n = count( $parsed['params'] );
			}
			$out[] = array(
				'name' => $name,
				'line' => (int) $tok[2],
				't'    => $type,
				'n'    => null === $n ? 1 : (int) $n,
				'p'    => $parsed['params'],
				's'    => $parsed['summary'],
				'd'    => $dynamic,
				'x'    => false !== strpos( $fn, 'deprecated' ) || $parsed['deprecated'],
			);
		}
		return $out;
	}

	/**
	 * Token types that can hold a function name (PHP 8 adds qualified names).
	 *
	 * @return int[]
	 */
	private static function name_tokens() {
		static $types = null;
		if ( null === $types ) {
			$types = array( T_STRING );
			foreach ( array( 'T_NAME_FULLY_QUALIFIED', 'T_NAME_QUALIFIED' ) as $const ) {
				if ( defined( $const ) ) {
					$types[] = constant( $const );
				}
			}
		}
		return $types;
	}

	/**
	 * Index of the previous meaningful token.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $i      Index.
	 * @return int|null
	 */
	private static function prev_index( array $tokens, $i ) {
		for ( $j = $i - 1; $j >= 0; $j-- ) {
			if ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			return $j;
		}
		return null;
	}

	/**
	 * Index of the next meaningful token.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $i      Index.
	 * @return int|null
	 */
	private static function next_index( array $tokens, $i ) {
		$count = count( $tokens );
		for ( $j = $i + 1; $j < $count; $j++ ) {
			if ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			return $j;
		}
		return null;
	}

	/**
	 * Arguments of a call, as lists of meaningful tokens, starting at the "(".
	 *
	 * @param array $tokens Tokens.
	 * @param int   $open   Index of "(".
	 * @return array[]
	 */
	private static function split_args( array $tokens, $open ) {
		$args  = array();
		$cur   = array();
		$depth = 0;
		$count = count( $tokens );
		for ( $j = $open; $j < $count && $j < $open + 4000; $j++ ) {
			$t = $tokens[ $j ];
			$s = is_array( $t ) ? ( T_ENCAPSED_AND_WHITESPACE === $t[0] ? '' : $t[1] ) : $t; // The text of a "…" string is never a bracket or a comma.
			if ( in_array( $s, array( '(', '[', '{', '#[' ), true ) || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				// "#[" is the start of a PHP 8 attribute (one token); its "]" closes it.
				++$depth;
				if ( 1 === $depth ) {
					continue;
				}
			} elseif ( in_array( $s, array( ')', ']', '}' ), true ) ) {
				--$depth;
				if ( 0 === $depth ) {
					if ( $cur ) {
						$args[] = $cur;
					}
					return $args;
				}
			} elseif ( ',' === $s && 1 === $depth ) {
				$args[] = $cur;
				$cur    = array();
				continue;
			}
			if ( is_array( $t ) && in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$cur[] = $t;
		}
		return array();
	}

	/**
	 * Hook name from the tokens of the first argument. Dynamic parts become {…}.
	 *
	 * @param array $toks Tokens.
	 * @return array [ name, dynamic ]
	 */
	private static function hook_name( array $toks ) {
		$name    = '';
		$dynamic = false;
		$in_str  = false;
		$index   = 0; // Depth inside [ ]: a key such as $status['to'] picks a value, it is not a piece of the name.
		foreach ( $toks as $t ) {
			if ( '"' === $t ) {
				$in_str = ! $in_str;
				continue;
			}
			if ( '[' === $t ) {
				++$index;
			} elseif ( ']' === $t ) {
				--$index;
			}
			if ( $index < 1 && is_array( $t ) && T_CONSTANT_ENCAPSED_STRING === $t[0] ) {
				$name .= stripslashes( substr( $t[1], 1, -1 ) );
			} elseif ( $index < 1 && is_array( $t ) && T_ENCAPSED_AND_WHITESPACE === $t[0] ) {
				$name .= $t[1];
			} elseif ( '.' === $t || '{' === $t || '}' === $t || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				continue; // Glue and braces of "{$var}" carry no name.
			} else {
				if ( '{' !== substr( $name, -1 ) && '}' !== substr( $name, -1 ) ) {
					$name .= '{' . ( is_array( $t ) && T_VARIABLE === $t[0] ? ltrim( $t[1], '$' ) : '…' ) . '}';
				}
				$dynamic = true;
			}
		}
		$name = trim( $name );
		if ( $dynamic && '' === trim( preg_replace( '/\{[^}]*\}/', '', $name ) ) ) {
			return array( '', true ); // Entirely dynamic: nothing useful to show.
		}
		if ( strlen( $name ) > 191 || preg_match( '/\s/', $name ) ) {
			return array( '', $dynamic );
		}
		return array( $name, $dynamic );
	}

	/**
	 * Number of items in an array literal (array(...) or [...]); null if it is not a literal.
	 *
	 * @param array $toks Tokens of the argument.
	 * @return int|null
	 */
	private static function array_length( array $toks ) {
		if ( ! $toks ) {
			return 0;
		}
		$first = $toks[0];
		$start = null;
		if ( '[' === $first ) {
			$start = 0;
		} elseif ( is_array( $first ) && T_ARRAY === $first[0] && isset( $toks[1] ) && '(' === $toks[1] ) {
			$start = 1;
		}
		if ( null === $start ) {
			return null;
		}
		$depth = 0;
		$items = 0;
		$any   = false;
		$count = count( $toks );
		for ( $j = $start; $j < $count; $j++ ) {
			$s = is_array( $toks[ $j ] ) ? ( T_ENCAPSED_AND_WHITESPACE === $toks[ $j ][0] ? '' : $toks[ $j ][1] ) : $toks[ $j ]; // The text of a "…" string is never a bracket or a comma.
			if ( in_array( $s, array( '(', '[', '{', '${', '#[' ), true ) ) {
				++$depth;
				continue;
			}
			if ( in_array( $s, array( ')', ']', '}' ), true ) ) {
				--$depth;
				if ( 0 === $depth ) {
					break;
				}
				continue;
			}
			if ( 1 === $depth ) {
				if ( ',' === $s ) {
					++$items;
					$any = false;
				} else {
					$any = true;
				}
			}
		}
		return $items + ( $any ? 1 : 0 );
	}

	/**
	 * A readable name for an argument from the code that passes it: $order_id → order_id, $order->get_id() → id,
	 * $post->ID → id, $this → object. Anything else → ''.
	 *
	 * @param array $toks Tokens of the argument.
	 * @return string
	 */
	private static function guess_name( array $toks ) {
		$last_name = '';
		$var       = '';
		$parts     = 0;
		foreach ( $toks as $t ) {
			if ( is_array( $t ) && T_VARIABLE === $t[0] ) {
				$var = ltrim( $t[1], '$' );
				++$parts;
			} elseif ( is_array( $t ) && T_STRING === $t[0] ) {
				if ( in_array( strtolower( $t[1] ), array( 'true', 'false', 'null' ), true ) ) {
					return ''; // A literal passed as is (true, false, null) has no name.
				}
				$last_name = $t[1];
				++$parts;
			} elseif ( is_array( $t ) || ! in_array( $t, array( '->', '(', ')', '&' ), true ) ) {
				// Since PHP 8.1 "&" comes as a token of its own type; before that it is the plain "&" allowed above.
				if ( ! ( is_array( $t ) && ( in_array( $t[0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON ), true ) || '&' === $t[1] ) ) ) {
					return ''; // Literals, operators, arrays: no honest name.
				}
			}
		}
		if ( '' !== $last_name ) {
			$name = ltrim( preg_replace( '/^(get|is|has)(?=[A-Z_])/', '', $last_name ), '_' );
		} else {
			$name = 'this' === $var ? 'object' : $var;
		}
		$name = strtolower( preg_replace( '/([a-z])([A-Z])/', '$1_$2', (string) $name ) );
		return $parts > 0 && preg_match( '/^[a-z_][a-z0-9_]*$/', $name ) ? $name : '';
	}

	/**
	 * The docblock right before the statement that fires the hook.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $i      Index of the call.
	 * @return string
	 */
	private static function docblock( array $tokens, $i ) {
		for ( $j = $i - 1, $steps = 0; $j >= 0 && $steps < 40; $j--, $steps++ ) {
			$t = $tokens[ $j ];
			if ( is_array( $t ) && T_DOC_COMMENT === $t[0] ) {
				return $t[1];
			}
			if ( in_array( $t, array( ';', '{', '}' ), true ) ) {
				return '';
			}
		}
		return '';
	}

	/**
	 * Summary, @param lines and @deprecated from a docblock.
	 *
	 * @param string $doc Docblock.
	 * @return array [ summary, params[ [ type, name, desc ] ], deprecated ]
	 */
	public static function parse_doc( $doc ) {
		$out = array(
			'summary'    => '',
			'params'     => array(),
			'deprecated' => false,
		);
		if ( '' === $doc ) {
			return $out;
		}
		$lines   = preg_split( '/\R/', preg_replace( '#^/\*\*|\*/$#', '', $doc ) );
		$summary = array();
		$current = null;
		foreach ( $lines as $line ) {
			$line = trim( preg_replace( '/^\s*\*\s?/', '', $line ) );
			if ( preg_match( '/^@param\s+(\S+)\s+(\$\S+)\s*(.*)$/', $line, $m ) ) {
				$out['params'][] = array( $m[1], ltrim( rtrim( $m[2], ',' ), '$' ), $m[3] );
				$current         = count( $out['params'] ) - 1;
				continue;
			}
			if ( preg_match( '/^@param\s+(\$\S+)\s*(.*)$/', $line, $m ) ) {
				$out['params'][] = array( '', ltrim( $m[1], '$' ), $m[2] );
				$current         = count( $out['params'] ) - 1;
				continue;
			}
			if ( 0 === strpos( $line, '@deprecated' ) ) {
				$out['deprecated'] = true;
			}
			if ( 0 === strpos( $line, '@' ) ) {
				$current = false;
				continue;
			}
			if ( null === $current ) {
				if ( '' === $line && $summary ) {
					$current = false; // Summary ends at the first blank line.
					continue;
				}
				if ( '' !== $line ) {
					$summary[] = $line;
				}
			} elseif ( false !== $current && '' !== $line ) {
				$out['params'][ $current ][2] = trim( $out['params'][ $current ][2] . ' ' . $line ); // Descriptions that wrap.
			}
		}
		$out['summary'] = mb_substr( trim( implode( ' ', $summary ) ), 0, 300 );
		foreach ( $out['params'] as &$p ) {
			$p[2] = mb_substr( trim( $p[2] ), 0, 200 );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ lookups */

	/**
	 * Per-request cache of info().
	 *
	 * @var array
	 */
	private static $info = array();

	/**
	 * One stored row as an array for the UI.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private static function row_out( array $row ) {
		$scans  = self::scans();
		$params = json_decode( (string) $row['params'], true );
		return array(
			'name'       => $row['name'],
			'type'       => $row['type'],
			'args'       => (int) $row['args'],
			'params'     => is_array( $params ) ? $params : array(),
			'summary'    => (string) $row['summary'],
			'owner'      => isset( $scans[ $row['source'] ] ) ? $scans[ $row['source'] ]['name'] : $row['source'],
			'source'     => $row['source'],
			'file'       => $row['file'],
			'count'      => isset( $row['occurrences'] ) ? (int) $row['occurrences'] : 1,
			'dynamic'    => ! empty( $row['dynamic'] ),
			'deprecated' => ! empty( $row['deprecated'] ),
		);
	}

	/**
	 * Full details of a hook name (a plugin's copy wins over core's when both fire it).
	 *
	 * @param string $hook Hook.
	 * @return array|null
	 */
	public static function details( $hook ) {
		global $wpdb;
		$hook = (string) $hook;
		if ( '' === $hook ) {
			return null;
		}
		if ( ! array_key_exists( $hook, self::$info ) ) {
			$row                  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE name = %s AND source NOT LIKE %s ORDER BY ( source = %s ) ASC, occurrences DESC LIMIT 1', AutoAny_DB::hooks(), $hook, $wpdb->esc_like( '~' ) . '%', 'core' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			self::$info[ $hook ] = $row ? self::row_out( $row ) : null;
		}
		return self::$info[ $hook ];
	}

	/**
	 * Short info about a hook: type, args, parameter names, owner.
	 *
	 * @param string $hook Hook.
	 * @return array|null
	 */
	public static function info( $hook ) {
		$d = self::details( $hook );
		if ( ! $d ) {
			return null;
		}
		$d['params'] = wp_list_pluck( $d['params'], 1 );
		return $d;
	}

	/**
	 * Search hooks by words (in the name, description or owner), type and source.
	 *
	 * @param string $q      Words (all must match).
	 * @param string $type   action|filter|'' (any).
	 * @param string $source Source key or '' (all).
	 * @param int    $limit  Max results.
	 * @param int    $offset Offset.
	 * @return array [ total, items ]
	 */
	public static function search( $q, $type = '', $source = '', $limit = 50, $offset = 0 ) {
		global $wpdb;
		$table = AutoAny_DB::hooks();
		$scans = self::scans();
		$words = array_slice( array_filter( preg_split( '/\s+/', strtolower( trim( (string) $q ) ) ), 'strlen' ), 0, 6 );

		// One fixed query for the light columns; filtering and ranking happen here (a few thousand short rows).
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, source, name, type, summary, dynamic FROM %i WHERE source NOT LIKE %s', $table, $wpdb->esc_like( '~' ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$hits = array();
		foreach ( $rows as $row ) {
			if ( ( '' !== $type && $type !== $row['type'] ) || ( '' !== $source && $source !== $row['source'] ) ) {
				continue;
			}
			$name  = strtolower( $row['name'] );
			$owner = isset( $scans[ $row['source'] ] ) ? strtolower( $scans[ $row['source'] ]['name'] ) : '';
			$hay   = $name . ' ' . strtolower( (string) $row['summary'] ) . ' ' . $owner;
			$score = 0;
			foreach ( $words as $w ) {
				if ( false === strpos( $hay, $w ) ) {
					continue 2;
				}
				if ( false !== strpos( $name, $w ) ) {
					++$score; // Words in the hook name itself rank first.
				}
			}
			$hits[] = array(
				(int) $row['id'],
				$score,
				(int) $row['dynamic'],
				'core' === $row['source'] ? 1 : 0,
				strlen( $row['name'] ),
				$row['name'],
			);
		}
		usort(
			$hits,
			function ( $a, $b ) {
				foreach ( array( array( 1, -1 ), array( 2, 1 ), array( 3, 1 ), array( 4, 1 ) ) as $k ) {
					if ( $a[ $k[0] ] !== $b[ $k[0] ] ) {
						return ( $a[ $k[0] ] < $b[ $k[0] ] ? -1 : 1 ) * $k[1];
					}
				}
				return strcmp( $a[5], $b[5] );
			}
		);
		$items = array();
		foreach ( array_slice( $hits, (int) $offset, (int) $limit ) as $hit ) {
			$full = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $hit[0] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			if ( $full ) {
				$items[] = self::row_out( $full );
			}
		}
		return array(
			'total' => count( $hits ),
			'items' => $items,
		);
	}

	/**
	 * Token-friendly names for a hook's arguments, from its docblock (order_id, order, …). Unknown → arg1, arg2.
	 *
	 * @param string $hook  Hook.
	 * @param int    $count Number of arguments captured.
	 * @return string[]
	 */
	public static function arg_names( $hook, $count ) {
		$info  = self::info( $hook );
		$names = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$name = $info && isset( $info['params'][ $i ] ) ? sanitize_key( $info['params'][ $i ] ) : '';
			// Names the plugin uses for its own flags in the trigger data (manual, by, _chain, _rerun…) are never taken by an argument.
			if ( '' === $name || '_' === $name[0] || preg_match( '/^arg\d+$/', $name ) || in_array( $name, array( 'args', 'hook', 'manual', 'by' ), true ) || in_array( $name, $names, true ) ) {
				$name = 'arg' . ( $i + 1 );
			}
			$names[] = $name;
		}
		return $names;
	}

	/**
	 * Remove everything this scanner stored.
	 */
	public static function forget_all() {
		global $wpdb;
		foreach ( array_keys( self::scans() ) as $key ) {
			delete_option( self::WORK . md5( $key ) );
		}
		delete_option( self::SCANS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', AutoAny_DB::hooks() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		self::$info = array();
	}
}
