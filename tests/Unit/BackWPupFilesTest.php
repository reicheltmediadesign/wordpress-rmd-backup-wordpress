<?php
declare(strict_types=1);

namespace RMD\BackupWordpress\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RMD\BackupWordpress\Domain\BackWPupFiles;

final class BackWPupFilesTest extends TestCase {

	public function test_folder_names(): void {
		foreach ( [ 'backwpup', 'BackWPup', 'backwpup-1a2b3c-backups', 'backwpup-1a2b3c-logs', 'backwpup-1a2b3-temp', 'backwpup-restore', 'backwpup-restore-0123456789abcdef0123' ] as $name ) {
			self::assertTrue( BackWPupFiles::is_folder_name( $name ), $name );
		}
		foreach ( [ '', 'backwpupx', 'my-backwpup', 'backwpup_old', 'backwpup-a/b', 'backups', 'rmd-backup-wordpress' ] as $name ) {
			self::assertFalse( BackWPupFiles::is_folder_name( $name ), $name );
		}
	}

	public function test_types_in_old_layout(): void {
		self::assertSame( BackWPupFiles::ARCHIVE, BackWPupFiles::type( 'backwpup_ABC123_2019-05-01_03-00-12.zip', 'backwpup-1a2b3c-backups' ) );
		self::assertSame( BackWPupFiles::ARCHIVE, BackWPupFiles::type( '2023-01-31_03-00-12_QJ5ZVNUL01.tar.gz', 'backwpup-1a2b3c-backups' ) );
		self::assertSame( BackWPupFiles::ARCHIVE, BackWPupFiles::type( 'old.TAR.BZ2', 'backwpup-1a2b3c-backups' ) );
		self::assertSame( BackWPupFiles::LOG, BackWPupFiles::type( 'backwpup_log_1a2b3c_2019-05-01_03-00-12.html', 'backwpup-1a2b3c-logs' ) );
		self::assertSame( BackWPupFiles::LOG, BackWPupFiles::type( 'backwpup_log_1a2b3c_2019-05-01_03-00-12.html.gz', 'backwpup-1a2b3c-logs' ) );
		self::assertSame( BackWPupFiles::TEMP, BackWPupFiles::type( 'unfinished.zip', 'backwpup-1a2b3c-temp' ) );
		self::assertSame( BackWPupFiles::PROTECTION, BackWPupFiles::type( '.htaccess', 'backwpup-1a2b3c-backups' ) );
		self::assertSame( BackWPupFiles::PROTECTION, BackWPupFiles::type( 'Web.config', 'backwpup-1a2b3c-backups' ) );
		self::assertSame( BackWPupFiles::OTHER, BackWPupFiles::type( 'notes.txt', 'backwpup-1a2b3c-backups' ) );
	}

	public function test_types_in_new_layout(): void {
		self::assertSame( BackWPupFiles::ARCHIVE, BackWPupFiles::type( '1a2b3c/backups/2026-01-31_03-00-12_QJ5ZVNUL01_FILE-DBDUMP.tar', 'backwpup' ) );
		self::assertSame( BackWPupFiles::LOG, BackWPupFiles::type( '1a2b3c/logs/backwpup_log_0123456789abcdef_2026-01-31_03-00-12.html', 'backwpup' ) );
		self::assertSame( BackWPupFiles::TEMP, BackWPupFiles::type( '1a2b3c/temp/database.sql', 'backwpup' ) );
		self::assertSame( BackWPupFiles::PROTECTION, BackWPupFiles::type( '1a2b3c/backups/index.php', 'backwpup' ) );
		self::assertSame( BackWPupFiles::PROTECTION, BackWPupFiles::type( '1a2b3c/.donotbackup', 'backwpup' ) );
	}

	public function test_restore_folders(): void {
		self::assertSame( BackWPupFiles::RESTORE, BackWPupFiles::type( 'uploads/upload.zip', 'backwpup-restore' ) );
		self::assertSame( BackWPupFiles::RESTORE, BackWPupFiles::type( 'extract/wp-config.php', 'backwpup-restore-0123456789abcdef0123' ) );
	}

	public function test_backup_files_in_shared_folders(): void {
		self::assertTrue( BackWPupFiles::is_backup_file( 'backwpup_ABC123_2019-05-01_03-00-12.zip' ) );
		self::assertTrue( BackWPupFiles::is_backup_file( 'backwpup_log_1a2b3c_2019-05-01_03-00-12.html' ) );
		self::assertFalse( BackWPupFiles::is_backup_file( 'report.html' ) );
		self::assertFalse( BackWPupFiles::is_backup_file( 'index.php' ) );
		self::assertFalse( BackWPupFiles::is_backup_file( 'photo.jpg' ) );
	}
}
