<?php
/**
 * Finds and deletes what BackWPup left on the site: its folders in
 * wp-content and uploads (see Domain\BackWPupFiles for the names) and the
 * folders set in its jobs. Nothing here needs BackWPup to be installed.
 *
 * Folders named after BackWPup belong to it completely. A folder that is only
 * set in a job may hold other files, so there only archives and BackWPup logs
 * count, and the folder itself is never deleted.
 *
 * @package RMD\BackupWordpress
 */

namespace RMD\BackupWordpress\Legacy;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RMD\BackupWordpress\Domain\BackWPupFiles;
use RMD\BackupWordpress\Storage;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

// Plain file system calls, as in Storage: archives are large and never go through WP_Filesystem.
// phpcs:disable WordPress.WP.AlternativeFunctions

final class BackWPup {

	/** Files shown per folder; the rest is only counted. */
	public const MAX_ROWS = 500;

	/** A restore folder can hold a whole unpacked site; stop counting there. */
	private const MAX_SCAN = 50000;

	public static function is_active(): bool {
		return defined( 'BACKWPUP_PLUGIN_FILE' ) || class_exists( '\BackWPup', false );
	}

	/**
	 * Folders with their files, archives first, newest first.
	 *
	 * @return list<array{id: string, path: string, owned: bool, files: list<array{key: string, path: string, type: string, size: int, modified: int}>, count: int, size: int, incomplete: bool}>
	 */
	public static function folders(): array {
		$folders = [];
		foreach ( self::roots() as $path => $owned ) {
			$scan = self::scan( $path, $owned );
			if ( ! $owned && [] === $scan['files'] ) {
				continue;
			}
			$order = array_flip( BackWPupFiles::TYPES );
			usort(
				$scan['files'],
				static fn( array $a, array $b ): int => [ $order[ $a['type'] ], $b['modified'], $a['path'] ] <=> [ $order[ $b['type'] ], $a['modified'], $b['path'] ]
			);
			$folders[] = [
				'id'         => self::id( $path ),
				'path'       => $path,
				'owned'      => $owned,
				'files'      => array_slice( $scan['files'], 0, self::MAX_ROWS ),
				'count'      => count( $scan['files'] ),
				'size'       => (int) array_sum( array_column( $scan['files'], 'size' ) ),
				'incomplete' => $scan['incomplete'],
			];
		}
		return $folders;
	}

	/**
	 * Deletes files of a folder. Only files the scan itself finds can be
	 * deleted; they are named by the keys from folders().
	 *
	 * @param list<string> $keys
	 * @return array{deleted: int, size: int, failed: list<string>}
	 */
	public static function delete_files( string $folder_id, array $keys ): array {
		$result = [
			'deleted' => 0,
			'size'    => 0,
			'failed'  => [],
		];
		$root   = self::root( $folder_id );
		if ( null === $root ) {
			return $result;
		}

		$keys = array_flip( $keys );
		foreach ( self::scan( $root['path'], $root['owned'] )['files'] as $file ) {
			if ( ! isset( $keys[ $file['key'] ] ) ) {
				continue;
			}
			$path = $root['path'] . '/' . $file['path'];
			if ( ! unlink( $path ) ) {
				$result['failed'][] = $file['path'];
				continue;
			}
			++$result['deleted'];
			$result['size'] += $file['size'];
			if ( $root['owned'] ) {
				self::remove_empty_parents( dirname( $path ), $root['path'] );
			}
		}
		return $result;
	}

	/**
	 * Deletes a folder named after BackWPup with everything in it.
	 */
	public static function delete_folder( string $folder_id ): void {
		$root = self::root( $folder_id );
		if ( null === $root || ! $root['owned'] ) {
			throw new RuntimeException( esc_html__( 'This folder cannot be deleted.', 'rmd-backup-wordpress' ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}

		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $root['path'], FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			/** @var \SplFileInfo $item */
			$ok = $item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
			if ( ! $ok ) {
				self::fail_delete( $item->getPathname() );
			}
		}
		if ( ! rmdir( $root['path'] ) ) {
			self::fail_delete( $root['path'] );
		}
	}

	/**
	 * Path for display: below the WordPress folder if possible.
	 */
	public static function display_path( string $path ): string {
		$base = untrailingslashit( wp_normalize_path( ABSPATH ) );
		return self::is_inside( $path, $base ) ? substr( $path, strlen( $base ) + 1 ) : $path;
	}

	/**
	 * Existing folders: path => whether BackWPup owns the whole folder.
	 *
	 * @return array<string, bool>
	 */
	private static function roots(): array {
		$roots = [];
		foreach ( self::parents() as $parent ) {
			$entries = is_dir( $parent ) ? scandir( $parent ) : false;
			foreach ( false === $entries ? [] : $entries as $name ) {
				$path = $parent . '/' . $name;
				if ( BackWPupFiles::is_folder_name( $name ) && is_dir( $path ) && ! is_link( $path ) ) {
					$roots[ $path ] = true;
				}
			}
		}

		foreach ( self::configured() as $path ) {
			if ( isset( $roots[ $path ] ) || ! is_dir( $path ) || is_link( $path ) || self::is_protected( $path ) ) {
				continue;
			}
			foreach ( array_keys( $roots, true, true ) as $owned ) {
				if ( self::is_inside( $path, $owned ) ) {
					continue 2;
				}
			}
			$roots[ $path ] = false;
		}
		return $roots;
	}

	/**
	 * Folders BackWPup created its own folders in.
	 *
	 * @return list<string>
	 */
	private static function parents(): array {
		$uploads = wp_upload_dir( null, false );
		$parents = [
			untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ),
			untrailingslashit( wp_normalize_path( WP_CONTENT_DIR . '/uploads' ) ),
			untrailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) ),
		];
		return array_values( array_unique( $parents ) );
	}

	/**
	 * Backup folders of the jobs and the log folder from BackWPup's options.
	 * Relative paths start in wp-content, as in BackWPup.
	 *
	 * @return list<string>
	 */
	private static function configured(): array {
		$raw  = [ get_site_option( 'backwpup_cfg_logfolder' ) ];
		$jobs = get_site_option( 'backwpup_jobs' );
		foreach ( is_array( $jobs ) ? $jobs : [] as $job ) {
			$raw[] = is_array( $job ) ? ( $job['backupdir'] ?? '' ) : '';
		}

		$content = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		$paths   = [];
		foreach ( $raw as $path ) {
			if ( ! is_string( $path ) || '' === trim( $path ) ) {
				continue;
			}
			$path = wp_normalize_path( trim( $path ) );
			if ( '/' === $path || str_contains( $path, '..' ) ) {
				continue;
			}
			if ( ! str_starts_with( $path, '/' ) && ! preg_match( '#^[a-zA-Z]:/#', $path ) ) {
				$path = $content . '/' . $path;
			}
			$paths[] = untrailingslashit( $path );
		}
		return array_values( array_unique( $paths ) );
	}

	/**
	 * A job may point anywhere. Folders of WordPress itself, of plugins and
	 * themes and of this plugin are never offered for cleaning up.
	 */
	private static function is_protected( string $path ): bool {
		$storage  = Storage::root();
		$uploads  = wp_upload_dir( null, false );
		$keep     = [
			untrailingslashit( wp_normalize_path( ABSPATH ) ),
			untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ),
			untrailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) ),
			untrailingslashit( wp_normalize_path( get_theme_root() ) ),
			untrailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) ),
			$storage,
		];
		$keep_all = [
			untrailingslashit( wp_normalize_path( ABSPATH . 'wp-admin' ) ),
			untrailingslashit( wp_normalize_path( ABSPATH . WPINC ) ),
			untrailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) ),
			untrailingslashit( wp_normalize_path( get_theme_root() ) ),
			$storage,
		];
		foreach ( $keep as $folder ) {
			if ( self::same( $path, $folder ) || self::is_inside( $folder, $path ) ) {
				return true;
			}
		}
		foreach ( $keep_all as $folder ) {
			if ( self::is_inside( $path, $folder ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array{path: string, owned: bool}|null
	 */
	private static function root( string $folder_id ): ?array {
		foreach ( self::roots() as $path => $owned ) {
			if ( self::id( $path ) === $folder_id ) {
				return [
					'path'  => $path,
					'owned' => $owned,
				];
			}
		}
		return null;
	}

	/**
	 * Files of a folder without the protection files (.htaccess, index.php, …)
	 * and without symbolic links. Owned folders are read with their subfolders.
	 *
	 * @return array{files: list<array{key: string, path: string, type: string, size: int, modified: int}>, incomplete: bool}
	 */
	private static function scan( string $root, bool $owned ): array {
		$files      = [];
		$incomplete = false;
		$folder     = basename( $root );

		if ( $owned ) {
			$items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::LEAVES_ONLY,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);
		} else {
			$items = new FilesystemIterator( $root, FilesystemIterator::SKIP_DOTS );
		}

		foreach ( $items as $item ) {
			/** @var \SplFileInfo $item */
			if ( $item->isLink() || ! $item->isFile() ) {
				continue;
			}
			$relative = substr( wp_normalize_path( $item->getPathname() ), strlen( $root ) + 1 );
			$type     = BackWPupFiles::type( $relative, $owned ? $folder : '' );
			if ( BackWPupFiles::PROTECTION === $type || ( ! $owned && ! BackWPupFiles::is_backup_file( $relative ) ) ) {
				continue;
			}
			if ( count( $files ) >= self::MAX_SCAN ) {
				$incomplete = true;
				break;
			}
			$files[] = [
				'key'      => md5( $relative ),
				'path'     => $relative,
				'type'     => $type,
				'size'     => (int) $item->getSize(),
				'modified' => (int) $item->getMTime(),
			];
		}
		return [
			'files'      => $files,
			'incomplete' => $incomplete,
		];
	}

	/**
	 * Removes folders that became empty, up to (not including) the root.
	 */
	private static function remove_empty_parents( string $dir, string $root ): void {
		$dir = untrailingslashit( wp_normalize_path( $dir ) );
		while ( self::is_inside( $dir, $root ) ) {
			$entries = scandir( $dir );
			if ( false === $entries || [] !== array_diff( $entries, [ '.', '..' ] ) || ! rmdir( $dir ) ) {
				return;
			}
			$dir = dirname( $dir );
		}
	}

	private static function id( string $path ): string {
		return substr( md5( strtolower( $path ) ), 0, 12 );
	}

	private static function same( string $a, string $b ): bool {
		return strtolower( $a ) === strtolower( $b );
	}

	private static function is_inside( string $path, string $folder ): bool {
		return str_starts_with( strtolower( $path ), strtolower( $folder ) . '/' );
	}

	private static function fail_delete( string $path ): never {
		throw new RuntimeException(
			esc_html(
				sprintf(
					/* translators: %s: file path */
					__( 'Could not delete %s.', 'rmd-backup-wordpress' ),
					$path
				)
			)
		);
	}
}
