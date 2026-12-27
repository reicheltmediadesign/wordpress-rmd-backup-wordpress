<?php
/**
 * Names BackWPup used for its folders and files over the years, to find what
 * it left behind:
 *
 * - up to 4.0.3: uploads/backwpup-<hash>-backups, -logs and -temp (very old
 *   versions directly in wp-content),
 * - since 4.0.4: uploads/backwpup/<hash>/backups, logs and temp,
 * - restores: uploads/backwpup-restore and backwpup-restore-<token>.
 *
 * So every folder called "backwpup" or "backwpup-…" belongs to BackWPup,
 * whatever the hash or suffix is.
 *
 * @package RMD\BackupWordpress
 */

namespace RMD\BackupWordpress\Domain;

final class BackWPupFiles {

	public const ARCHIVE    = 'archive';
	public const LOG        = 'log';
	public const TEMP       = 'temp';
	public const RESTORE    = 'restore';
	public const OTHER      = 'other';
	public const PROTECTION = 'protection';

	/** Order in lists: the large files first. */
	public const TYPES = [ self::ARCHIVE, self::LOG, self::TEMP, self::RESTORE, self::OTHER ];

	/** Files BackWPup puts into its folders against web access and backups of backups. */
	private const PROTECTION_FILES = [ '.htaccess', 'web.config', 'index.php', 'index.html', '.donotbackup' ];

	public static function is_folder_name( string $name ): bool {
		return 1 === preg_match( '/^backwpup(-[^\/\\\\]*)?$/i', $name );
	}

	/**
	 * Kind of a file from its path below a BackWPup folder.
	 *
	 * @param string $relative Path below the folder, with forward slashes.
	 * @param string $folder   Name of the folder itself, e.g. "backwpup-1a2b3c-temp".
	 */
	public static function type( string $relative, string $folder = '' ): string {
		$segments = explode( '/', strtolower( $relative ) );
		$name     = (string) array_pop( $segments );
		$folder   = strtolower( $folder );
		array_unshift( $segments, $folder );

		if ( in_array( $name, self::PROTECTION_FILES, true ) ) {
			return self::PROTECTION;
		}
		foreach ( $segments as $segment ) {
			if ( str_starts_with( $segment, 'backwpup-restore' ) ) {
				return self::RESTORE;
			}
		}
		if ( in_array( 'temp', $segments, true ) || str_ends_with( $folder, '-temp' ) ) {
			return self::TEMP;
		}
		if ( 1 === preg_match( '/^backwpup_log_.*\.html(\.gz)?$/', $name ) ) {
			return self::LOG;
		}
		if ( 1 === preg_match( '/\.(zip|tar|tar\.gz|tar\.bz2)$/', $name ) ) {
			return self::ARCHIVE;
		}
		return self::OTHER;
	}

	/**
	 * Whether a file in a folder that BackWPup only used as a target (set in a
	 * job, so other files may live there) is safe to attribute to BackWPup.
	 */
	public static function is_backup_file( string $name ): bool {
		return in_array( self::type( $name ), [ self::ARCHIVE, self::LOG ], true );
	}
}
