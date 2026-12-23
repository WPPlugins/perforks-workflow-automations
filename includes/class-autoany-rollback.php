<?php
/**
 * Rollback copies of plugins and themes taken right before an update.
 *
 * Copies are stored as zip files (never as loose PHP files, which could be reached from the web) in
 * uploads/perforks-workflow-automations-rollback/, with random names and a deny-all .htaccess, and are deleted after each update
 * (a copy that could not be put back is kept for a day, so that it can still be restored by hand).
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Back up, restore and discard copies of a plugin or theme.
 */
final class AutoAny_Rollback {

	/**
	 * Storage folder path.
	 *
	 * @return string
	 */
	public static function path() {
		$uploads = wp_upload_dir( null, false );
		return trailingslashit( $uploads['basedir'] ) . 'perforks-workflow-automations-rollback';
	}

	/**
	 * Storage folder (created on demand).
	 *
	 * @return string|WP_Error
	 */
	public static function dir() {
		$dir = self::path();
		if ( wp_is_stream( $dir ) ) {
			// Uploads kept on remote storage (s3://, gs://, … from an offload plugin): zip files cannot be written there.
			return new WP_Error( 'autoany_rb_stream', __( 'Rollback copies need an uploads folder on this server, but this site keeps its uploads on remote storage. Switch off "Roll back an update that breaks the site" for this step to update without a copy.', 'perforks-workflow-automations' ) );
		}
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'autoany_rb_dir', __( 'Could not create the folder for rollback copies in wp-content.', 'perforks-workflow-automations' ) );
		}
		$guards = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "Require all denied\nDeny from all\n",
			'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $guards as $name => $content ) {
			$file = $dir . '/' . $name;
			if ( ! file_exists( $file ) && false === file_put_contents( $file, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Small guard file in our own folder.
				return new WP_Error( 'autoany_rb_guard', __( 'Could not protect the folder for rollback copies.', 'perforks-workflow-automations' ) );
			}
		}
		return $dir;
	}

	/**
	 * Copy a plugin (folder or single file) or a theme folder into a zip.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $id   Plugin file (folder/file.php or file.php) or theme stylesheet.
	 * @return array|WP_Error Backup record.
	 */
	public static function backup( $type, $id ) {
		$dir = self::dir();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		if ( 'theme' === $type ) {
			$parent = get_theme_root( $id );
			$entry  = $id;
		} else {
			$parent = WP_PLUGIN_DIR;
			$entry  = false !== strpos( $id, '/' ) ? strtok( $id, '/' ) : $id; // Folder, or the single file itself.
		}
		$source = trailingslashit( $parent ) . $entry;
		if ( '' === $entry || ! file_exists( $source ) ) {
			/* translators: %s: plugin or theme. */
			return new WP_Error( 'autoany_rb_missing', sprintf( __( 'Nothing to back up for %s.', 'perforks-workflow-automations' ), $id ) );
		}
		$zip = $dir . '/' . sanitize_file_name( $type . '-' . $entry ) . '-' . wp_generate_password( 16, false ) . '.zip';
		$ok  = self::zip( $source, $entry, $zip );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		return array(
			'type'   => $type,
			'id'     => $id,
			'parent' => $parent,
			'entry'  => $entry,
			'zip'    => $zip,
		);
	}

	/**
	 * Put back the copy. It is unpacked into a temporary folder next to the installed version and swapped in only
	 * once it is complete, so a failed unzip (disk full, damaged copy) never costs the site both versions.
	 *
	 * @param array $backup Backup record.
	 * @return true|WP_Error
	 */
	public static function restore( array $backup ) {
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! WP_Filesystem() || ! $wp_filesystem ) {
			return new WP_Error( 'autoany_rb_fs', __( 'WordPress could not access the file system to roll back.', 'perforks-workflow-automations' ) );
		}
		if ( ! file_exists( $backup['zip'] ) ) {
			return new WP_Error( 'autoany_rb_zip', __( 'The rollback copy is missing.', 'perforks-workflow-automations' ) );
		}
		$target = trailingslashit( $backup['parent'] ) . $backup['entry'];
		$temp   = $target . '.autoany-restore-' . strtolower( wp_generate_password( 12, false ) );
		$result = self::swap_in( $backup, $target, $temp );
		// Always tidy up, except when neither version could be put in place: then this folder holds the only copies.
		if ( ! is_wp_error( $result ) || 'autoany_rb_stranded' !== $result->get_error_code() ) {
			$wp_filesystem->delete( $temp, true ); // A leftover is not loaded by WordPress and must not turn a finished restore into an error.
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( 'plugin' === $backup['type'] ) {
			wp_clean_plugins_cache( false );
		} else {
			wp_clean_themes_cache( false ); // Keep the list of offered updates: other themes of the same run still need it.
		}
		// Only this plugin's or theme's files, not the whole opcode cache of the PHP pool.
		if ( self::is_folder( $backup ) ) {
			wp_opcache_invalidate_directory( $target );
		} else {
			wp_opcache_invalidate( $target, true );
		}
		return true;
	}

	/**
	 * Unpack the copy into $temp/new, check it, park the installed version in $temp/old and move the copy into place.
	 * Nothing installed is touched before the copy is complete; if the copy cannot be moved in, the parked version goes back.
	 *
	 * @param array  $backup Backup record.
	 * @param string $target Installed plugin folder, single plugin file or theme folder.
	 * @param string $temp   Temporary folder next to $target (must not exist yet).
	 * @return true|WP_Error
	 */
	private static function swap_in( array $backup, $target, $temp ) {
		global $wp_filesystem;
		$fresh  = $temp . '/new';
		$parked = $temp . '/old';
		if ( ! $wp_filesystem->mkdir( $temp ) ) {
			return new WP_Error( 'autoany_rb_temp', __( 'Could not create a temporary folder for the rollback.', 'perforks-workflow-automations' ) );
		}
		$unzipped = unzip_file( $backup['zip'], $fresh );
		if ( is_wp_error( $unzipped ) ) {
			return $unzipped;
		}
		// The main plugin file (for a single-file plugin, the file itself) or the theme's style.css must have come out of the copy.
		$main = $fresh . '/' . ( 'theme' === $backup['type'] ? $backup['entry'] . '/style.css' : $backup['id'] );
		if ( true !== $unzipped || ! $wp_filesystem->is_file( $main ) ) {
			return new WP_Error( 'autoany_rb_zip', __( 'The rollback copy is incomplete.', 'perforks-workflow-automations' ) );
		}
		// Park the broken version instead of deleting it file by file. A folder is renamed, or (where renaming a folder
		// fails, as on some shared or network folders) copied completely before the original is removed; if that does
		// not work, the installed version is left as it is.
		$had = $wp_filesystem->exists( $target );
		if ( $had && ! self::move( $backup, $target, $parked ) ) {
			return new WP_Error( 'autoany_rb_delete', __( 'Could not remove the broken version.', 'perforks-workflow-automations' ) );
		}
		// Overwrite: a parked copy whose original could not be removed completely leaves a remainder in $target.
		if ( ! self::move( $backup, $fresh . '/' . $backup['entry'], $target, true ) ) {
			if ( $had && ! self::move( $backup, $parked, $target, true ) ) {
				/* translators: %s: folder path. */
				return new WP_Error( 'autoany_rb_stranded', sprintf( __( 'Could not put any version back in place. Both versions are kept in %s.', 'perforks-workflow-automations' ), $temp ) );
			}
			return new WP_Error( 'autoany_rb_move', __( 'Could not move the previous version back into place.', 'perforks-workflow-automations' ) );
		}
		return true;
	}

	/**
	 * Whether the backed-up entry is a folder (a theme or a plugin folder) rather than a single-file plugin.
	 *
	 * @param array $backup Backup record.
	 * @return bool
	 */
	private static function is_folder( array $backup ) {
		return 'theme' === $backup['type'] || $backup['entry'] !== $backup['id'];
	}

	/**
	 * Move the entry of a backup. Folders go through move_dir(), which falls back to copying when a folder cannot be
	 * renamed; a single plugin file through the file system's move().
	 *
	 * @param array  $backup    Backup record.
	 * @param string $from      Source path.
	 * @param string $to        Destination path.
	 * @param bool   $overwrite Replace whatever is at $to.
	 * @return bool
	 */
	private static function move( array $backup, $from, $to, $overwrite = false ) {
		global $wp_filesystem;
		if ( self::is_folder( $backup ) ) {
			return true === move_dir( $from, $to, $overwrite );
		}
		return (bool) $wp_filesystem->move( $from, $to, $overwrite );
	}

	/**
	 * Delete a copy.
	 *
	 * @param array|null $backup Backup record.
	 */
	public static function discard( $backup ) {
		if ( is_array( $backup ) && ! empty( $backup['zip'] ) && file_exists( $backup['zip'] ) ) {
			wp_delete_file( $backup['zip'] );
		}
	}

	/**
	 * Remove copies left behind by a run that crashed (older than a day).
	 */
	public static function cleanup_old() {
		$dir = self::path();
		foreach ( (array) glob( $dir . '/*.zip' ) as $file ) {
			if ( $file && filemtime( $file ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
		self::cleanup_restore_folders();
	}

	/**
	 * Remove temporary "<name>.autoany-restore-<random>" folders that a restore left behind (for example when PHP
	 * timed out), but only when the plugin or theme they belong to is in place again: otherwise the folder may hold
	 * the only copy and is kept for the administrator.
	 */
	private static function cleanup_restore_folders() {
		$parents = array( WP_PLUGIN_DIR );
		if ( function_exists( 'get_theme_root' ) ) {
			$parents[] = get_theme_root();
		}
		$found = array();
		foreach ( array_unique( array_filter( $parents ) ) as $parent ) {
			foreach ( (array) glob( untrailingslashit( $parent ) . '/*.autoany-restore-*', GLOB_ONLYDIR ) as $folder ) {
				$target = $folder ? substr( $folder, 0, (int) strrpos( $folder, '.autoany-restore-' ) ) : '';
				if ( $folder && '' !== $target && file_exists( $target ) && filemtime( $folder ) < time() - DAY_IN_SECONDS ) {
					$found[] = $folder;
				}
			}
		}
		if ( ! $found ) {
			return;
		}
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! WP_Filesystem() || ! $wp_filesystem ) {
			return;
		}
		foreach ( $found as $folder ) {
			$wp_filesystem->delete( $folder, true );
		}
	}

	/**
	 * Zip a file or folder, keeping $entry as the top-level name.
	 *
	 * @param string $source Absolute path.
	 * @param string $entry  Name inside the zip.
	 * @param string $zip    Zip file to create.
	 * @return true|WP_Error
	 */
	private static function zip( $source, $entry, $zip ) {
		$files = array();
		if ( is_dir( $source ) ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $source, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
			foreach ( $it as $item ) {
				$rel             = $entry . '/' . str_replace( '\\', '/', substr( $item->getPathname(), strlen( $source ) + 1 ) );
				$files[ $rel ] = $item->isDir() ? null : $item->getPathname();
			}
		} else {
			$files[ $entry ] = $source;
		}

		if ( class_exists( 'ZipArchive' ) ) {
			$archive = new ZipArchive();
			if ( true !== $archive->open( $zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				return new WP_Error( 'autoany_rb_zip', __( 'Could not create the rollback copy.', 'perforks-workflow-automations' ) );
			}
			foreach ( $files as $name => $path ) {
				if ( null === $path ) {
					$archive->addEmptyDir( $name );
				} elseif ( ! $archive->addFile( $path, $name ) ) {
					$archive->close();
					wp_delete_file( $zip );
					/* translators: %s: file. */
					return new WP_Error( 'autoany_rb_zip', sprintf( __( 'Could not copy %s for rollback.', 'perforks-workflow-automations' ), $name ) );
				}
			}
			if ( ! $archive->close() ) {
				wp_delete_file( $zip );
				return new WP_Error( 'autoany_rb_zip', __( 'Could not write the rollback copy (disk full?).', 'perforks-workflow-automations' ) );
			}
			return true;
		}

		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$archive = new PclZip( $zip );
		$list    = array();
		foreach ( $files as $name => $path ) {
			if ( null !== $path ) {
				$list[] = array(
					PCLZIP_ATT_FILE_NAME          => $path,
					PCLZIP_ATT_FILE_NEW_FULL_NAME => $name,
				);
			}
		}
		if ( 0 === $archive->create( $list ) ) {
			return new WP_Error( 'autoany_rb_zip', __( 'Could not create the rollback copy.', 'perforks-workflow-automations' ) . ' ' . $archive->errorInfo( true ) );
		}
		return true;
	}
}

// Copies left behind by a crashed run are also removed by the daily cleanup, not only by the next update step.
add_action( 'autoany_cleanup', array( 'AutoAny_Rollback', 'cleanup_old' ) );
