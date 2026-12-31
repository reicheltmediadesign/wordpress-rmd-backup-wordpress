<?php
/**
 * Tools → Backups: run backups, list and download archives, edit profiles,
 * read logs, change the settings and clean up what BackWPup left behind.
 *
 * @package RMD\BackupWordpress
 */

namespace RMD\BackupWordpress\Admin;

use DateTimeImmutable;
use RMD\BackupWordpress\Backup\Encryptor;
use RMD\BackupWordpress\Backup\Job;
use RMD\BackupWordpress\Backup\Runner;
use RMD\BackupWordpress\Destination\Destinations;
use RMD\BackupWordpress\Destination\SftpDestination;
use RMD\BackupWordpress\Destination\SftpSettings;
use RMD\BackupWordpress\Domain\ArchiveName;
use RMD\BackupWordpress\Domain\BackWPupFiles;
use RMD\BackupWordpress\Domain\Profile;
use RMD\BackupWordpress\Domain\Schedule;
use RMD\BackupWordpress\Domain\SshKey;
use RMD\BackupWordpress\Legacy\BackWPup;
use RMD\BackupWordpress\Log\LogStore;
use RMD\BackupWordpress\Notifier;
use RMD\BackupWordpress\Plugin;
use RMD\BackupWordpress\Rest\BackupController;
use RMD\BackupWordpress\Settings;
use RMD\BackupWordpress\Storage;
use Throwable;

defined( 'ABSPATH' ) || exit;

final class Page {

	public const SLUG = 'rmd-backup-wordpress';

	private const ERRORS_TRANSIENT = 'rmd_bwp_form_errors_';

	/** Schedules offered for the full backup after the SFTP setup. */
	private const OFFERED_SCHEDULES = [ 'daily', 'weekly', 'monthly' ];

	/** Larger logs are shown from the end. */
	private const LOG_VIEW_BYTES = 2 * 1024 * 1024;

	public static function init(): void {
		add_action( 'admin_menu', [ self::class, 'menu' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'assets' ] );
		add_action( 'admin_post_rmd_bwp_save_profile', [ self::class, 'save_profile' ] );
		add_action( 'admin_post_rmd_bwp_copy_profile', [ self::class, 'copy_profile' ] );
		add_action( 'admin_post_rmd_bwp_delete_profile', [ self::class, 'delete_profile' ] );
		add_action( 'admin_post_rmd_bwp_download', [ self::class, 'download' ] );
		add_action( 'admin_post_rmd_bwp_delete_backup', [ self::class, 'delete_backup' ] );
		add_action( 'admin_post_rmd_bwp_delete_log', [ self::class, 'delete_log' ] );
		add_action( 'admin_post_rmd_bwp_save_settings', [ self::class, 'save_settings' ] );
		add_action( 'admin_post_rmd_bwp_download_pubkey', [ self::class, 'download_pubkey' ] );
		add_action( 'admin_post_rmd_bwp_enable_remote', [ self::class, 'enable_remote' ] );
		add_action( 'admin_post_rmd_bwp_schedule_full', [ self::class, 'schedule_full' ] );
		add_action( 'admin_post_rmd_bwp_backwpup_cleanup', [ self::class, 'cleanup_backwpup' ] );
		add_filter( 'plugin_action_links_' . RMD_BWP_BASENAME, [ self::class, 'action_links' ] );
	}

	public static function menu(): void {
		add_management_page(
			__( 'Backups', 'rmd-backup-wordpress' ),
			__( 'Backups', 'rmd-backup-wordpress' ),
			Plugin::CAP,
			self::SLUG,
			[ self::class, 'render' ]
		);
	}

	/**
	 * @param array<string, string> $links
	 * @return array<string, string>
	 */
	public static function action_links( array $links ): array {
		return [ 'rmd-bwp' => '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Backups', 'rmd-backup-wordpress' ) . '</a>' ] + $links;
	}

	/**
	 * @param array<string, string> $args
	 */
	public static function url( array $args = [] ): string {
		return add_query_arg( [ 'page' => self::SLUG ] + $args, admin_url( 'tools.php' ) );
	}

	public static function assets( string $hook ): void {
		if ( 'tools_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'rmd-bwp-admin', RMD_BWP_URL . 'assets/css/admin.css', [], RMD_BWP_VERSION );
		wp_enqueue_script( 'rmd-bwp-admin', RMD_BWP_URL . 'assets/js/admin.js', [ 'wp-api-fetch' ], RMD_BWP_VERSION, true );

		$job = Job::current();
		wp_localize_script(
			'rmd-bwp-admin',
			'rmdBwpAdmin',
			[
				'path'    => '/' . BackupController::NAMESPACE . '/backup',
				'status'  => null === $job ? null : Job::status( $job ),
				'logUrl'  => self::url( [ 'tab' => 'logs' ] ),
				'strings' => [
					'confirmCancel' => __( 'Cancel the running backup?', 'rmd-backup-wordpress' ),
					'confirmDelete' => __( 'Delete this permanently?', 'rmd-backup-wordpress' ),
					'starting'      => __( 'Starting backup …', 'rmd-backup-wordpress' ),
					'failed'        => __( 'The request failed:', 'rmd-backup-wordpress' ),
					'retry'         => __( 'Continue', 'rmd-backup-wordpress' ),
					'cancel'        => __( 'Cancel backup', 'rmd-backup-wordpress' ),
					'cancelling'    => __( 'The backup stops after the current step …', 'rmd-backup-wordpress' ),
					'close'         => __( 'Close', 'rmd-backup-wordpress' ),
					'viewLog'       => __( 'View log', 'rmd-backup-wordpress' ),
					'warnings'      => __( 'Warnings', 'rmd-backup-wordpress' ),
					'background'    => __( 'You can leave this page; the backup continues in the background.', 'rmd-backup-wordpress' ),
					'status'        => [
						'success'   => __( 'Backup finished.', 'rmd-backup-wordpress' ),
						'warning'   => __( 'Backup finished with warnings.', 'rmd-backup-wordpress' ),
						'error'     => __( 'Backup failed:', 'rmd-backup-wordpress' ),
						'cancelled' => __( 'Backup cancelled.', 'rmd-backup-wordpress' ),
					],
				],
			]
		);
	}

	public static function render(): void {
		if ( ! current_user_can( Plugin::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'rmd-backup-wordpress' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		$tab    = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'backups';
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$log    = isset( $_GET['log'] ) ? sanitize_file_name( wp_unslash( $_GET['log'] ) ) : '';
		// phpcs:enable

		echo '<div class="wrap rmd-bwp">';
		echo '<h1>' . esc_html__( 'Backups', 'rmd-backup-wordpress' ) . '</h1>';
		self::render_tabs( $tab );
		self::render_notices();

		if ( 'profiles' === $tab && 'edit' === $action ) {
			self::render_edit();
		} elseif ( 'profiles' === $tab ) {
			self::render_profiles();
		} elseif ( 'logs' === $tab && '' !== $log ) {
			self::render_log( $log );
		} elseif ( 'logs' === $tab ) {
			self::render_logs();
		} elseif ( 'settings' === $tab ) {
			self::render_settings();
		} elseif ( 'backwpup' === $tab ) {
			self::render_backwpup();
		} else {
			self::render_backups();
		}
		echo '</div>';
	}

	private static function render_tabs( string $current ): void {
		$tabs = [
			'backups'  => __( 'Backups', 'rmd-backup-wordpress' ),
			'profiles' => __( 'Profiles', 'rmd-backup-wordpress' ),
			'logs'     => __( 'Logs', 'rmd-backup-wordpress' ),
			'settings' => __( 'Settings', 'rmd-backup-wordpress' ),
			'backwpup' => __( 'BackWPup', 'rmd-backup-wordpress' ),
		];
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $tab => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( self::url( 'backups' === $tab ? [] : [ 'tab' => $tab ] ) ),
				$tab === $current || ( 'backups' === $tab && ! isset( $tabs[ $current ] ) ) ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	private static function render_backups(): void {
		$profiles = Settings::profiles();

		try {
			Storage::prepare();
		} catch ( Throwable $e ) {
			echo '<div class="notice notice-error"><p>' . esc_html( wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) ) . '</p></div>';
		}

		echo '<div class="rmd-bwp-run">';
		if ( [] === $profiles ) {
			printf( '<p>%s <a href="%s">%s</a></p>', esc_html__( 'There are no profiles.', 'rmd-backup-wordpress' ), esc_url( self::url( [ 'tab' => 'profiles' ] ) ), esc_html__( 'Add a profile', 'rmd-backup-wordpress' ) );
		} else {
			echo '<label for="rmd-bwp-profile">' . esc_html__( 'Profile', 'rmd-backup-wordpress' ) . '</label> ';
			echo '<select id="rmd-bwp-profile">';
			foreach ( $profiles as $profile ) {
				printf( '<option value="%s">%s</option>', esc_attr( $profile->id ), esc_html( $profile->name ) );
			}
			echo '</select> ';
			echo '<button type="button" class="button button-primary rmd-bwp-start">' . esc_html__( 'Back up now', 'rmd-backup-wordpress' ) . '</button>';
		}
		echo '</div>';
		echo '<div id="rmd-bwp-progress" class="rmd-bwp-progress" hidden></div>';

		self::render_scheduled( $profiles );

		$backups = Destinations::local()->backups();
		echo '<h2>' . esc_html__( 'Stored backups', 'rmd-backup-wordpress' ) . '</h2>';
		if ( [] === $backups ) {
			echo '<p>' . esc_html__( 'No backups yet.', 'rmd-backup-wordpress' ) . '</p>';
		} else {
			$total = array_sum( array_column( $backups, 'size' ) );
			echo '<table class="widefat striped rmd-bwp-table"><thead><tr>';
			echo '<th>' . esc_html__( 'Created', 'rmd-backup-wordpress' ) . '</th>';
			echo '<th>' . esc_html__( 'Profile', 'rmd-backup-wordpress' ) . '</th>';
			echo '<th>' . esc_html__( 'File', 'rmd-backup-wordpress' ) . '</th>';
			echo '<th class="num">' . esc_html__( 'Size', 'rmd-backup-wordpress' ) . '</th>';
			echo '<th></th></tr></thead><tbody>';
			foreach ( $backups as $backup ) {
				printf(
					'<tr><td>%s</td><td>%s</td><td><code>%s</code></td><td class="num">%s</td><td class="rmd-bwp-actions"><a class="button" href="%s">%s</a> <a class="button button-link-delete rmd-bwp-confirm" href="%s">%s</a></td></tr>',
					esc_html( self::date( $backup['created'] ) ),
					esc_html( isset( $profiles[ $backup['profile'] ] ) ? $profiles[ $backup['profile'] ]->name : $backup['profile'] ),
					esc_html( $backup['name'] ),
					esc_html( size_format( $backup['size'] ) ),
					esc_url( self::action_url( 'rmd_bwp_download', [ 'file' => $backup['name'] ] ) ),
					esc_html__( 'Download', 'rmd-backup-wordpress' ),
					esc_url( self::action_url( 'rmd_bwp_delete_backup', [ 'file' => $backup['name'] ] ) ),
					esc_html__( 'Delete', 'rmd-backup-wordpress' )
				);
			}
			echo '</tbody><tfoot><tr><th colspan="3">' . esc_html(
				sprintf(
					/* translators: %d: number of backups */
					_n( '%d backup', '%d backups', count( $backups ), 'rmd-backup-wordpress' ),
					count( $backups )
				)
			) . '</th><th class="num">' . esc_html( size_format( $total ) ) . '</th><th></th></tr></tfoot></table>';
		}

		$runs = array_slice( LogStore::runs(), 0, 10 );
		echo '<h2>' . esc_html__( 'Recent runs', 'rmd-backup-wordpress' ) . '</h2>';
		if ( [] === $runs ) {
			echo '<p>' . esc_html__( 'No runs yet.', 'rmd-backup-wordpress' ) . '</p>';
			return;
		}
		self::runs_table( $runs, false );
	}

	/**
	 * Profiles with a schedule, soonest run first.
	 *
	 * @param array<string, Profile> $profiles
	 */
	private static function render_scheduled( array $profiles ): void {
		echo '<h2>' . esc_html__( 'Scheduled backups', 'rmd-backup-wordpress' ) . '</h2>';

		$scheduled = [];
		foreach ( $profiles as $profile ) {
			if ( $profile->is_scheduled() ) {
				$scheduled[] = [
					'profile' => $profile,
					'next'    => Runner::next_run( $profile->id ),
				];
			}
		}
		if ( [] === $scheduled ) {
			printf(
				'<p>%s <a href="%s">%s</a></p>',
				esc_html__( 'No profile runs on a schedule.', 'rmd-backup-wordpress' ),
				esc_url( self::url( [ 'tab' => 'profiles' ] ) ),
				esc_html__( 'Set a schedule in a profile', 'rmd-backup-wordpress' )
			);
			return;
		}
		usort( $scheduled, static fn( array $a, array $b ): int => ( $a['next'] ?? PHP_INT_MAX ) <=> ( $b['next'] ?? PHP_INT_MAX ) );

		$now = time();
		echo '<table class="widefat striped rmd-bwp-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Next run', 'rmd-backup-wordpress' ) . '</th>';
		echo '<th>' . esc_html__( 'Profile', 'rmd-backup-wordpress' ) . '</th>';
		echo '<th>' . esc_html__( 'Schedule', 'rmd-backup-wordpress' ) . '</th>';
		echo '<th>' . esc_html__( 'Last run', 'rmd-backup-wordpress' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $scheduled as $entry ) {
			$profile = $entry['profile'];
			$next    = $entry['next'];
			$last    = LogStore::last( $profile->id );
			if ( null === $next ) {
				$when = '–';
			} else {
				$when = esc_html( self::date( $next ) ) . '<div class="rmd-bwp-message">' . esc_html(
					$next > $now
						/* translators: %s: time span, e.g. "5 hours" */
						? sprintf( __( 'in %s', 'rmd-backup-wordpress' ), human_time_diff( $now, $next ) )
						/* translators: %s: time span, e.g. "5 hours" */
						: sprintf( __( 'overdue for %s', 'rmd-backup-wordpress' ), human_time_diff( $next, $now ) )
				) . '</div>';
			}
			printf(
				'<tr><td>%s</td><td><a href="%s">%s</a>%s</td><td>%s</td><td>%s</td></tr>',
				$when, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
				esc_url(
					self::url(
						[
							'tab'     => 'profiles',
							'action'  => 'edit',
							'profile' => $profile->id,
						]
					)
				),
				esc_html( $profile->name ),
				$profile->remote ? ' <span class="rmd-bwp-badge">' . esc_html__( 'SFTP', 'rmd-backup-wordpress' ) . '</span>' : '',
				esc_html( self::schedule_label( $profile ) ),
				null === $last ? '–' : sprintf( '<span class="rmd-bwp-badge rmd-bwp-badge-%s">%s</span> %s', esc_attr( (string) $last['status'] ), esc_html( Notifier::status_label( (string) $last['status'] ) ), esc_html( self::date( (int) $last['started'] ) ) )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * @param list<array<string, mixed>> $runs
	 */
	private static function runs_table( array $runs, bool $actions ): void {
		echo '<table class="widefat striped rmd-bwp-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Started', 'rmd-backup-wordpress' ) . '</th>';
		echo '<th>' . esc_html__( 'Profile', 'rmd-backup-wordpress' ) . '</th>';
		echo '<th>' . esc_html__( 'Trigger', 'rmd-backup-wordpress' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'rmd-backup-wordpress' ) . '</th>';
		echo '<th>' . esc_html__( 'Duration', 'rmd-backup-wordpress' ) . '</th>';
		echo '<th class="num">' . esc_html__( 'Size', 'rmd-backup-wordpress' ) . '</th>';
		echo '<th></th></tr></thead><tbody>';
		foreach ( $runs as $run ) {
			$log    = (string) $run['id'] . '.log';
			$exists = null !== LogStore::path( $log );
			$links  = [];
			if ( $exists ) {
				$links[] = sprintf(
					'<a class="button" href="%s">%s</a>',
					esc_url(
						self::url(
							[
								'tab' => 'logs',
								'log' => $log,
							]
						)
					),
					esc_html__( 'Log', 'rmd-backup-wordpress' )
				);
			}
			if ( $exists && $actions ) {
				$links[] = sprintf( '<a class="button" href="%s">%s</a>', esc_url( self::action_url( 'rmd_bwp_download', [ 'file' => $log ] ) ), esc_html__( 'Download', 'rmd-backup-wordpress' ) );
				$links[] = sprintf( '<a class="button button-link-delete rmd-bwp-confirm" href="%s">%s</a>', esc_url( self::action_url( 'rmd_bwp_delete_log', [ 'file' => $log ] ) ), esc_html__( 'Delete', 'rmd-backup-wordpress' ) );
			}
			$message = '' === (string) $run['message'] ? '' : '<div class="rmd-bwp-message">' . esc_html( (string) $run['message'] ) . '</div>';
			if ( (int) $run['warnings'] > 0 ) {
				$message .= '<div class="rmd-bwp-message">' . esc_html(
					sprintf(
						/* translators: %d: number of warnings */
						_n( '%d warning', '%d warnings', (int) $run['warnings'], 'rmd-backup-wordpress' ),
						(int) $run['warnings']
					)
				) . '</div>';
			}
			$remote = (string) ( $run['remote'] ?? '' );
			if ( '' !== $remote ) {
				$message .= sprintf(
					' <span class="rmd-bwp-badge rmd-bwp-badge-%s">%s</span>',
					'uploaded' === $remote ? 'success' : 'error',
					esc_html( 'uploaded' === $remote ? __( 'uploaded', 'rmd-backup-wordpress' ) : __( 'upload failed', 'rmd-backup-wordpress' ) )
				);
			}
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td><span class="rmd-bwp-badge rmd-bwp-badge-%s">%s</span>%s</td><td>%s</td><td class="num">%s</td><td class="rmd-bwp-actions">%s</td></tr>',
				esc_html( self::date( (int) $run['started'] ) ),
				esc_html( (string) $run['profile_name'] ),
				esc_html( self::trigger_label( (string) $run['trigger'] ) ),
				esc_attr( (string) $run['status'] ),
				esc_html( Notifier::status_label( (string) $run['status'] ) ),
				$message, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
				esc_html( human_time_diff( (int) $run['started'], max( (int) $run['started'] + 1, (int) $run['finished'] ) ) ),
				esc_html( (int) $run['size'] > 0 ? size_format( (int) $run['size'] ) : '–' ),
				implode( ' ', $links ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			);
		}
		echo '</tbody></table>';
	}

	private static function render_profiles(): void {
		printf(
			'<p><a href="%s" class="button button-primary">%s</a></p>',
			esc_url(
				self::url(
					[
						'tab'    => 'profiles',
						'action' => 'edit',
					]
				)
			),
			esc_html__( 'Add profile', 'rmd-backup-wordpress' )
		);

		$profiles = Settings::profiles();
		if ( [] === $profiles ) {
			echo '<p>' . esc_html__( 'There are no profiles.', 'rmd-backup-wordpress' ) . '</p>';
			return;
		}

		$labels = self::part_labels();
		echo '<table class="widefat striped rmd-bwp-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Profile', 'rmd-backup-wordpress' ) . '</th>';
		echo '<th>' . esc_html__( 'Content', 'rmd-backup-wordpress' ) . '</th>';
		echo '<th>' . esc_html__( 'Schedule', 'rmd-backup-wordpress' ) . '</th>';
		echo '<th>' . esc_html__( 'Keep', 'rmd-backup-wordpress' ) . '</th>';
		echo '<th>' . esc_html__( 'Last run', 'rmd-backup-wordpress' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $profiles as $profile ) {
			$edit = self::url(
				[
					'tab'     => 'profiles',
					'action'  => 'edit',
					'profile' => $profile->id,
				]
			);
			$next = Runner::next_run( $profile->id );
			$last = LogStore::last( $profile->id );
			printf(
				'<tr><td><strong><a href="%1$s">%2$s</a></strong><div class="row-actions"><a href="%1$s">%3$s</a> | <a href="%4$s">%5$s</a> | <span class="trash"><a href="%6$s" class="rmd-bwp-confirm">%7$s</a></span></div></td><td>%8$s</td><td>%9$s%10$s</td><td>%11$s</td><td>%12$s</td></tr>',
				esc_url( $edit ),
				esc_html( $profile->name ),
				esc_html__( 'Edit', 'rmd-backup-wordpress' ),
				esc_url( self::action_url( 'rmd_bwp_copy_profile', [ 'profile' => $profile->id ] ) ),
				esc_html__( 'Duplicate', 'rmd-backup-wordpress' ),
				esc_url( self::action_url( 'rmd_bwp_delete_profile', [ 'profile' => $profile->id ] ) ),
				esc_html__( 'Delete', 'rmd-backup-wordpress' ),
				esc_html( implode( ', ', array_map( static fn( string $part ): string => $labels[ $part ] ?? $part, $profile->parts ) ) ),
				esc_html( self::schedule_label( $profile ) ),
				null === $next ? '' : '<div class="rmd-bwp-message">' . esc_html(
					sprintf(
						/* translators: %s: date and time */
						__( 'Next: %s', 'rmd-backup-wordpress' ),
						self::date( $next )
					)
				) . '</div>',
				esc_html( self::keep_label( $profile ) ),
				null === $last ? '–' : sprintf( '<span class="rmd-bwp-badge rmd-bwp-badge-%s">%s</span> %s', esc_attr( (string) $last['status'] ), esc_html( Notifier::status_label( (string) $last['status'] ) ), esc_html( self::date( (int) $last['started'] ) ) )
			);
		}
		echo '</tbody></table>';
	}

	private static function render_edit(): void {
		$id      = isset( $_GET['profile'] ) ? sanitize_key( wp_unslash( $_GET['profile'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$profile = '' === $id ? null : Settings::profile( $id );
		$values  = null === $profile ? Profile::defaults() : $profile->to_array();

		$draft = get_transient( self::ERRORS_TRANSIENT . get_current_user_id() );
		if ( is_array( $draft ) && ( $draft['id'] ?? '' ) === $id ) {
			delete_transient( self::ERRORS_TRANSIENT . get_current_user_id() );
			$values = array_merge( $values, (array) $draft['values'] );
			echo '<div class="notice notice-error"><ul class="ul-disc">';
			foreach ( (array) $draft['errors'] as $code ) {
				echo '<li>' . esc_html( self::error_message( (string) $code ) ) . '</li>';
			}
			echo '</ul></div>';
		}

		echo '<h2>' . esc_html( null === $profile ? __( 'Add profile', 'rmd-backup-wordpress' ) : __( 'Edit profile', 'rmd-backup-wordpress' ) ) . '</h2>';
		printf( '<p><a href="%s">← %s</a></p>', esc_url( self::url( [ 'tab' => 'profiles' ] ) ), esc_html__( 'Back to profiles', 'rmd-backup-wordpress' ) );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rmd-bwp-form">';
		echo '<input type="hidden" name="action" value="rmd_bwp_save_profile">';
		printf( '<input type="hidden" name="profile[id]" value="%s">', esc_attr( $id ) );
		wp_nonce_field( 'rmd_bwp_save_profile' );

		echo '<table class="form-table" role="presentation"><tbody>';
		self::text_field( 'name', __( 'Name', 'rmd-backup-wordpress' ), (string) $values['name'], '', 'regular-text', true );
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'Content', 'rmd-backup-wordpress' ) . '</h3>';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Back up', 'rmd-backup-wordpress' ) . '</th><td><fieldset><input type="hidden" name="profile[parts][]" value="">';
		foreach ( self::part_labels() as $part => $label ) {
			printf(
				'<label class="rmd-bwp-check"><input type="checkbox" name="profile[parts][]" value="%s" %s> %s</label>',
				esc_attr( $part ),
				checked( in_array( $part, (array) $values['parts'], true ), true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed attribute string.
				esc_html( $label )
			);
		}
		echo '<p class="description">' . esc_html__( 'The backup folder of this plugin is never included.', 'rmd-backup-wordpress' ) . '</p></fieldset></td></tr>';
		self::textarea_field( 'exclude_patterns', __( 'Leave out', 'rmd-backup-wordpress' ), (array) $values['exclude_patterns'], __( 'One rule per line, like .gitignore, matched against the path in the archive: "name" matches everywhere, "/name" only in the WordPress folder, a trailing "/" only folders, "*" is a wildcard. Example: /wp-content/uploads/2019/', 'rmd-backup-wordpress' ) );
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'Database', 'rmd-backup-wordpress' ) . '</h3>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::checkbox_field( 'db_all_tables', __( 'Other tables', 'rmd-backup-wordpress' ), (bool) $values['db_all_tables'], __( 'Also back up tables without the table prefix of this site (e.g. of other applications in the same database).', 'rmd-backup-wordpress' ) );
		self::textarea_field( 'db_exclude_tables', __( 'Leave out tables', 'rmd-backup-wordpress' ), (array) $values['db_exclude_tables'], __( 'Table names with or without prefix, one per line.', 'rmd-backup-wordpress' ), 4 );
		self::checkbox_field( 'db_skip_transients', __( 'Transients', 'rmd-backup-wordpress' ), (bool) $values['db_skip_transients'], __( 'Leave out transients (temporary cache entries that WordPress rebuilds).', 'rmd-backup-wordpress' ) );
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'Schedule', 'rmd-backup-wordpress' ) . '</h3>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::select_field( 'schedule', __( 'Run', 'rmd-backup-wordpress' ), (string) $values['schedule'], self::schedule_labels(), '' );
		printf(
			'<tr class="rmd-bwp-when rmd-bwp-when-hourly rmd-bwp-when-daily rmd-bwp-when-weekly rmd-bwp-when-monthly"><th scope="row"><label for="rmd-bwp-time">%1$s</label></th><td><input type="text" id="rmd-bwp-time" name="profile[time]" value="%2$s" class="rmd-bwp-time" placeholder="03:00"> <button type="button" class="button rmd-bwp-random-time" data-from="%3$d" data-minutes="%4$d">%5$s</button><p class="description">%6$s</p></td></tr>',
			esc_html__( 'Time', 'rmd-backup-wordpress' ),
			esc_attr( (string) $values['time'] ),
			(int) ( Schedule::SPREAD_FROM_HOUR * 60 ),
			(int) Schedule::SPREAD_MINUTES,
			esc_html__( 'Random time', 'rmd-backup-wordpress' ),
			esc_html(
				sprintf(
					/* translators: 1: time, 2: time */
					__( 'HH:MM in the time zone of the site. For hourly runs only the minute counts. "Random time" picks a time between %1$s and %2$s, so that sites sharing one SFTP server do not all back up at the same moment.', 'rmd-backup-wordpress' ),
					Schedule::spread_time( 0 ),
					sprintf( '%02d:00', Schedule::SPREAD_FROM_HOUR + intdiv( Schedule::SPREAD_MINUTES, 60 ) )
				)
			)
		);
		self::select_field( 'weekday', __( 'Day of the week', 'rmd-backup-wordpress' ), (string) $values['weekday'], self::weekday_labels(), '', 'rmd-bwp-when rmd-bwp-when-weekly' );
		self::number_field( 'monthday', __( 'Day of the month', 'rmd-backup-wordpress' ), (int) $values['monthday'], 1, 28, __( '1 to 28, so every month has this day.', 'rmd-backup-wordpress' ), 'rmd-bwp-when rmd-bwp-when-monthly' );
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Scheduled runs use WP-Cron, which only runs when the site has visitors. For exact times set DISABLE_WP_CRON and call wp-cron.php from a server cron job, or use: wp rmd-backup run <profile>', 'rmd-backup-wordpress' ) . '</p>';

		echo '<h3>' . esc_html__( 'Retention', 'rmd-backup-wordpress' ) . '</h3>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::number_field( 'keep_count', __( 'Keep backups', 'rmd-backup-wordpress' ), (int) $values['keep_count'], 0, 1000, __( 'Number of newest backups of this profile to keep on this site. 0 = no limit.', 'rmd-backup-wordpress' ) );
		self::number_field( 'keep_days', __( 'Keep for days', 'rmd-backup-wordpress' ), (int) $values['keep_days'], 0, 3650, __( 'Delete older backups of this profile on this site. 0 = no limit. The newest backup is always kept.', 'rmd-backup-wordpress' ) );
		self::number_field( 'keep_weekly', __( 'Keep weekly backups', 'rmd-backup-wordpress' ), (int) $values['keep_weekly'], 0, 1000, __( 'In addition to the two limits above: keep the newest backup of each of the last n weeks (Monday to Sunday) that have a backup of this profile. The current week counts. 0 = off.', 'rmd-backup-wordpress' ) );
		self::number_field( 'keep_monthly', __( 'Keep monthly backups', 'rmd-backup-wordpress' ), (int) $values['keep_monthly'], 0, 1000, __( 'In addition: keep the newest backup of each of the last n months that have a backup of this profile. The current month counts. 0 = off.', 'rmd-backup-wordpress' ) );
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'Off-site copy', 'rmd-backup-wordpress' ) . '</h3>';
		echo '<table class="form-table" role="presentation"><tbody>';
		$remote_ready = '' !== Settings::recipient() && Destinations::remote()->is_configured();
		self::checkbox_field(
			'remote',
			__( 'Upload to SFTP', 'rmd-backup-wordpress' ),
			(bool) $values['remote'],
			$remote_ready
				? __( 'Also upload the encrypted backup to the SFTP server from the settings.', 'rmd-backup-wordpress' )
				: __( 'Needs an encryption key and a tested SFTP connection in the settings first.', 'rmd-backup-wordpress' )
		);
		self::number_field( 'remote_keep_count', __( 'Keep on SFTP server', 'rmd-backup-wordpress' ), (int) $values['remote_keep_count'], 0, 1000, __( 'Number of newest backups of this profile to keep on the SFTP server. 0 = no limit. Keep more than on the site, so a copy that pulls from the server (e.g. a NAS) has time to fetch them.', 'rmd-backup-wordpress' ) );
		self::number_field( 'remote_keep_days', __( 'Keep on SFTP server for days', 'rmd-backup-wordpress' ), (int) $values['remote_keep_days'], 0, 3650, __( '0 = no limit. The newest backup is always kept.', 'rmd-backup-wordpress' ) );
		self::number_field( 'remote_keep_weekly', __( 'Keep weekly on SFTP server', 'rmd-backup-wordpress' ), (int) $values['remote_keep_weekly'], 0, 1000, __( 'In addition: keep the newest backup of each of the last n weeks that have one. 0 = off.', 'rmd-backup-wordpress' ) );
		self::number_field( 'remote_keep_monthly', __( 'Keep monthly on SFTP server', 'rmd-backup-wordpress' ), (int) $values['remote_keep_monthly'], 0, 1000, __( 'In addition: keep the newest backup of each of the last n months that have one. 0 = off.', 'rmd-backup-wordpress' ) );
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'Notification', 'rmd-backup-wordpress' ) . '</h3>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::select_field( 'notify', __( 'Send email', 'rmd-backup-wordpress' ), (string) $values['notify'], self::notify_labels(), __( 'The log of the run is attached.', 'rmd-backup-wordpress' ) );
		self::text_field( 'notify_email', __( 'Recipient', 'rmd-backup-wordpress' ), (string) $values['notify_email'], __( 'Empty = recipient from the settings, otherwise the administration email address.', 'rmd-backup-wordpress' ), 'regular-text', false, (string) get_option( 'admin_email' ) );
		echo '</tbody></table>';

		submit_button( null === $profile ? __( 'Add profile', 'rmd-backup-wordpress' ) : __( 'Save profile', 'rmd-backup-wordpress' ) );
		echo '</form>';
	}

	private static function render_logs(): void {
		$logs = LogStore::logs();
		if ( [] === $logs ) {
			echo '<p>' . esc_html__( 'No logs yet.', 'rmd-backup-wordpress' ) . '</p>';
			return;
		}

		$profiles = Settings::profiles();
		$runs     = [];
		foreach ( $logs as $log ) {
			$runs[] = LogStore::run( $log['id'] ) ?? [
				'id'           => $log['id'],
				'profile'      => $log['profile'],
				'profile_name' => isset( $profiles[ $log['profile'] ] ) ? $profiles[ $log['profile'] ]->name : $log['profile'],
				'trigger'      => '',
				'started'      => $log['created'],
				'finished'     => $log['created'],
				'status'       => '',
				'message'      => '',
				'size'         => 0,
				'warnings'     => 0,
			];
		}
		self::runs_table( $runs, true );
	}

	private static function render_log( string $name ): void {
		printf( '<p><a href="%s">← %s</a></p>', esc_url( self::url( [ 'tab' => 'logs' ] ) ), esc_html__( 'Back to logs', 'rmd-backup-wordpress' ) );
		$path = LogStore::path( $name );
		if ( null === $path ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'This log does not exist.', 'rmd-backup-wordpress' ) . '</p></div>';
			return;
		}

		$size    = (int) filesize( $path );
		$offset  = max( 0, $size - self::LOG_VIEW_BYTES );
		$content = (string) file_get_contents( $path, false, null, $offset ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.

		echo '<h2><code>' . esc_html( $name ) . '</code></h2>';
		printf( '<p><a class="button" href="%s">%s</a></p>', esc_url( self::action_url( 'rmd_bwp_download', [ 'file' => $name ] ) ), esc_html__( 'Download', 'rmd-backup-wordpress' ) );
		if ( $offset > 0 ) {
			echo '<p class="description">' . esc_html__( 'The log is long; only its end is shown. Download it to see everything.', 'rmd-backup-wordpress' ) . '</p>';
		}
		echo '<pre class="rmd-bwp-log">';
		foreach ( preg_split( '/\R/', $content ) ?: [] as $line ) {
			$level = str_contains( $line, '] ERROR ' ) ? 'error' : ( str_contains( $line, '] WARNING ' ) ? 'warning' : '' );
			echo '' === $level ? esc_html( $line ) . "\n" : '<span class="rmd-bwp-log-' . esc_attr( $level ) . '">' . esc_html( $line ) . "</span>\n";
		}
		echo '</pre>';
	}

	private static function render_settings(): void {
		$settings = Settings::get();
		$free     = Storage::free_space();

		self::render_setup_steps();

		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row">%s</th><td><code>%s</code><p class="description">%s</p></td></tr>',
			esc_html__( 'Backup folder', 'rmd-backup-wordpress' ),
			esc_html( Storage::root() ),
			esc_html__( 'Contains backups/, logs/ and tmp/. To move it, e.g. outside the web root, define RMD_BWP_STORAGE_DIR in wp-config.php.', 'rmd-backup-wordpress' )
		);
		if ( null !== $free ) {
			printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html__( 'Free disk space', 'rmd-backup-wordpress' ), esc_html( size_format( $free ) ) );
		}
		printf(
			'<tr><th scope="row">%s</th><td>%s</td></tr>',
			esc_html__( 'WP-Cron', 'rmd-backup-wordpress' ),
			esc_html(
				defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON
					? __( 'Disabled (DISABLE_WP_CRON). Make sure a server cron job calls wp-cron.php regularly, otherwise scheduled backups do not run.', 'rmd-backup-wordpress' )
					: __( 'Active. Scheduled backups start with the first visit after the planned time.', 'rmd-backup-wordpress' )
			)
		);
		echo '</tbody></table>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="rmd_bwp_save_settings">';
		wp_nonce_field( 'rmd_bwp_save_settings' );
		// Enter in a text field submits the first button of the form: make that "save", not "create key pair".
		echo '<button type="submit" name="rmd_bwp_do" value="save" class="screen-reader-text" tabindex="-1" aria-hidden="true">' . esc_html__( 'Save settings', 'rmd-backup-wordpress' ) . '</button>';
		echo '<h2>' . esc_html__( 'Archives', 'rmd-backup-wordpress' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row">%1$s</th><td><input type="hidden" name="settings[filename_site]" value="0"><label><input type="checkbox" name="settings[filename_site]" value="1" %2$s> %3$s</label><p class="description">%4$s</p></td></tr>',
			esc_html__( 'File name', 'rmd-backup-wordpress' ),
			checked( $settings['filename_site'], true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed attribute string.
			esc_html__( 'Include the domain of the site in file names', 'rmd-backup-wordpress' ),
			esc_html(
				sprintf(
					/* translators: %s: example file name */
					__( 'Example: %s', 'rmd-backup-wordpress' ),
					ArchiveName::id( new DateTimeImmutable( 'now', wp_timezone() ), 'full', 'a1b2c3', $settings['filename_site'] ? ArchiveName::site( home_url() ) : '' ) . '.zip'
				)
			)
		);
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Encryption', 'rmd-backup-wordpress' ) . '</h2>';
		echo '<p>' . esc_html__( 'Backups are encrypted with age for a public key. Only the public key is stored here; the private key stays with you and is needed to restore. Without it, encrypted backups cannot be opened.', 'rmd-backup-wordpress' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		if ( ! Encryptor::available() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The PHP extension sodium is not active on this server, so backups cannot be encrypted. Ask the host to enable it.', 'rmd-backup-wordpress' ) . '</p></div>';
		}
		if ( Settings::recipient_locked() ) {
			printf(
				'<tr><th scope="row">%s</th><td><code class="rmd-bwp-key">%s</code><input type="hidden" name="settings[age_recipient]" value="%s"><p class="description">%s</p></td></tr>',
				esc_html__( 'Public key', 'rmd-backup-wordpress' ),
				esc_html( Settings::recipient() ),
				esc_attr( $settings['age_recipient'] ),
				esc_html__( 'Set by RMD_BWP_AGE_RECIPIENT in wp-config.php.', 'rmd-backup-wordpress' )
			);
		} else {
			self::text_field( 'age_recipient', __( 'Public key', 'rmd-backup-wordpress' ), $settings['age_recipient'], __( 'age public key (age1…), e.g. from "age-keygen -o key.txt". Empty = backups are not encrypted. Uploads to SFTP require encryption. More robust: define RMD_BWP_AGE_RECIPIENT in wp-config.php, then it cannot be changed here.', 'rmd-backup-wordpress' ), 'large-text code', false, 'age1…', '', 'settings' );
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Logs', 'rmd-backup-wordpress' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::number_field( 'log_keep_count', __( 'Keep logs', 'rmd-backup-wordpress' ), $settings['log_keep_count'], 0, 10000, __( 'Number of newest logs to keep. 0 = no limit.', 'rmd-backup-wordpress' ), '', 'settings' );
		self::number_field( 'log_keep_days', __( 'Keep logs for days', 'rmd-backup-wordpress' ), $settings['log_keep_days'], 0, 3650, __( '0 = no limit.', 'rmd-backup-wordpress' ), '', 'settings' );
		echo '</tbody></table>';
		echo '<h2>' . esc_html__( 'Notification', 'rmd-backup-wordpress' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::text_field( 'notify_email', __( 'Default recipient', 'rmd-backup-wordpress' ), $settings['notify_email'], __( 'Used by profiles without their own recipient. Empty = administration email address.', 'rmd-backup-wordpress' ), 'regular-text', false, (string) get_option( 'admin_email' ), '', 'settings' );
		echo '</tbody></table>';

		self::render_sftp_settings();

		printf(
			'<p class="submit"><button type="submit" name="rmd_bwp_do" value="save" class="button button-primary">%s</button> <button type="submit" name="rmd_bwp_do" value="test" class="button">%s</button></p>',
			esc_html__( 'Save settings', 'rmd-backup-wordpress' ),
			esc_html__( 'Save and test connection', 'rmd-backup-wordpress' )
		);
		echo '</form>';
	}

	/**
	 * Backups, logs and work files BackWPup left on the site, per folder, with
	 * the means to delete them.
	 */
	private static function render_backwpup(): void {
		echo '<p>' . esc_html__( 'Backups, logs and work files that BackWPup left on this site. BackWPup changed its folder and file names several times and no longer cleans up everything it once wrote. Here you can see what is still there and delete it; this does not need BackWPup to be installed.', 'rmd-backup-wordpress' ) . '</p>';
		if ( BackWPup::is_active() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'BackWPup is still active. It creates its folders again, and its own list of backups no longer matches once files are deleted here. Deactivate it first if it is no longer used.', 'rmd-backup-wordpress' ) . '</p></div>';
		}

		$folders = BackWPup::folders();
		if ( [] === $folders ) {
			echo '<p><strong>' . esc_html__( 'No BackWPup files found.', 'rmd-backup-wordpress' ) . '</strong></p>';
			echo '<p class="description">' . esc_html__( 'Searched: folders named "backwpup" or "backwpup-…" in wp-content and in the uploads folder, and the folders set in BackWPup jobs.', 'rmd-backup-wordpress' ) . '</p>';
			return;
		}

		printf(
			'<p><strong>%s</strong></p>',
			esc_html(
				sprintf(
					/* translators: 1: number of files, 2: total size */
					_n( '%1$d file, %2$s in total', '%1$d files, %2$s in total', (int) array_sum( array_column( $folders, 'count' ) ), 'rmd-backup-wordpress' ),
					(int) array_sum( array_column( $folders, 'count' ) ),
					(string) size_format( (int) array_sum( array_column( $folders, 'size' ) ) )
				)
			)
		);

		$labels = self::backwpup_type_labels();
		foreach ( $folders as $folder ) {
			$display = BackWPup::display_path( $folder['path'] );
			echo '<h2><code>' . esc_html( $display ) . '</code></h2>';
			if ( ! $folder['owned'] ) {
				echo '<p class="description">' . esc_html__( 'This folder is set in a BackWPup job. Only archives and BackWPup logs in it are listed; other files and the folder itself are not touched.', 'rmd-backup-wordpress' ) . '</p>';
			}

			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="rmd_bwp_backwpup_cleanup">';
			printf( '<input type="hidden" name="folder" value="%s">', esc_attr( $folder['id'] ) );
			// One form per folder: wp_nonce_field() would repeat its id.
			printf( '<input type="hidden" name="_wpnonce" value="%s">', esc_attr( wp_create_nonce( 'rmd_bwp_backwpup_cleanup' ) ) );

			if ( 0 === $folder['count'] ) {
				echo '<p>' . esc_html__( 'No backups left in this folder, only the folder itself and its protection files.', 'rmd-backup-wordpress' ) . '</p>';
			} else {
				echo '<table class="widefat striped rmd-bwp-table"><thead><tr>';
				echo '<td class="check-column"><input type="checkbox" aria-label="' . esc_attr__( 'Select all', 'rmd-backup-wordpress' ) . '"></td>';
				echo '<th>' . esc_html__( 'File', 'rmd-backup-wordpress' ) . '</th>';
				echo '<th>' . esc_html__( 'Type', 'rmd-backup-wordpress' ) . '</th>';
				echo '<th>' . esc_html__( 'Modified', 'rmd-backup-wordpress' ) . '</th>';
				echo '<th class="num">' . esc_html__( 'Size', 'rmd-backup-wordpress' ) . '</th>';
				echo '</tr></thead><tbody>';
				foreach ( $folder['files'] as $file ) {
					printf(
						'<tr><th scope="row" class="check-column"><input type="checkbox" name="files[]" value="%1$s" aria-label="%2$s"></th><td><code>%3$s</code></td><td>%4$s</td><td>%5$s</td><td class="num">%6$s</td></tr>',
						esc_attr( $file['key'] ),
						esc_attr( $file['path'] ),
						esc_html( $file['path'] ),
						esc_html( $labels[ $file['type'] ] ?? $file['type'] ),
						esc_html( self::date( $file['modified'] ) ),
						esc_html( (string) size_format( $file['size'] ) )
					);
				}
				echo '</tbody><tfoot><tr><th></th><th colspan="3">' . esc_html(
					sprintf(
						/* translators: %d: number of files */
						_n( '%d file', '%d files', $folder['count'], 'rmd-backup-wordpress' ),
						$folder['count']
					) . ( $folder['incomplete'] ? ' ' . __( '(at least; the folder holds more files than were counted)', 'rmd-backup-wordpress' ) : '' )
				) . '</th><th class="num">' . esc_html( (string) size_format( $folder['size'] ) ) . '</th></tr></tfoot></table>';
				if ( $folder['count'] > count( $folder['files'] ) ) {
					echo '<p class="description">' . esc_html(
						sprintf(
							/* translators: %d: number of files */
							__( 'Only the first %d files are listed. "Delete folder" removes all of them.', 'rmd-backup-wordpress' ),
							count( $folder['files'] )
						)
					) . '</p>';
				}
			}

			echo '<p>';
			if ( $folder['count'] > 0 ) {
				printf(
					'<button type="submit" name="rmd_bwp_do" value="delete_selected" class="button rmd-bwp-confirm" data-confirm="%s">%s</button> ',
					esc_attr__( 'Delete the selected files permanently?', 'rmd-backup-wordpress' ),
					esc_html__( 'Delete selected files', 'rmd-backup-wordpress' )
				);
			}
			if ( $folder['owned'] ) {
				printf(
					'<button type="submit" name="rmd_bwp_do" value="delete_folder" class="button button-link-delete rmd-bwp-confirm" data-confirm="%s">%s</button>',
					esc_attr(
						sprintf(
							/* translators: %s: folder path */
							__( 'Delete the folder %s with everything in it permanently?', 'rmd-backup-wordpress' ),
							$display
						)
					),
					esc_html__( 'Delete folder', 'rmd-backup-wordpress' )
				);
			}
			echo '</p></form>';
		}
	}

	/**
	 * @return array<string, string>
	 */
	private static function backwpup_type_labels(): array {
		return [
			BackWPupFiles::ARCHIVE => __( 'Backup archive', 'rmd-backup-wordpress' ),
			BackWPupFiles::LOG     => __( 'Log', 'rmd-backup-wordpress' ),
			BackWPupFiles::TEMP    => __( 'Work file', 'rmd-backup-wordpress' ),
			BackWPupFiles::RESTORE => __( 'Restore file', 'rmd-backup-wordpress' ),
			BackWPupFiles::OTHER   => __( 'Other file', 'rmd-backup-wordpress' ),
		];
	}

	/**
	 * Order of the first setup, shown until encryption is set and, once an SFTP
	 * user is entered, a connection test stored the host key.
	 */
	private static function render_setup_steps(): void {
		$sftp = SftpSettings::get();
		if ( '' !== Settings::recipient() && ( '' === $sftp['user'] || '' !== $sftp['fingerprint'] ) ) {
			return;
		}
		echo '<div class="notice notice-info inline rmd-bwp-setup"><p><strong>' . esc_html__( 'Setting up', 'rmd-backup-wordpress' ) . '</strong></p><ol>';
		foreach (
			[
				__( 'Under "Encryption" enter your age public key.', 'rmd-backup-wordpress' ),
				__( 'Under "Upload to SFTP" enter server and user and click "Create key pair". This also saves everything else on this page.', 'rmd-backup-wordpress' ),
				__( 'Download the public key and add it to the SFTP account.', 'rmd-backup-wordpress' ),
				__( 'Click "Save and test connection". This stores the host key of the server.', 'rmd-backup-wordpress' ),
				__( 'Enable "Upload to SFTP" in the profiles.', 'rmd-backup-wordpress' ),
			] as $step
		) {
			echo '<li>' . esc_html( $step ) . '</li>';
		}
		echo '</ol><p>' . esc_html__( 'Without an off-site copy only step 1 is needed.', 'rmd-backup-wordpress' ) . '</p></div>';
	}

	private static function render_sftp_settings(): void {
		$sftp = SftpSettings::get();

		echo '<hr><h2 id="sftp">' . esc_html__( 'Upload to SFTP (e.g. HiDrive)', 'rmd-backup-wordpress' ) . '</h2>';
		echo '<p>' . esc_html__( 'Profiles with "Upload to SFTP" copy their encrypted backups to this server, into a folder for this site. Use an account that can only reach its own folder and has no other protocols.', 'rmd-backup-wordpress' ) . '</p>';
		if ( SftpSettings::AUTH_PASSWORD === $sftp['auth'] && SftpSettings::password_unreadable() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The stored password can no longer be decrypted (the security keys in wp-config.php changed). Enter it again.', 'rmd-backup-wordpress' ) . '</p></div>';
		}

		echo '<table class="form-table" role="presentation"><tbody>';
		self::sftp_field( 'host', __( 'Server', 'rmd-backup-wordpress' ), $sftp['host'], 'regular-text code', SftpSettings::DEFAULT_HOST );
		self::sftp_field( 'port', __( 'Port', 'rmd-backup-wordpress' ), (string) $sftp['port'], 'small-text', '22' );
		self::sftp_field( 'user', __( 'User name', 'rmd-backup-wordpress' ), $sftp['user'], 'regular-text code', '' );
		if ( SftpSettings::locked( 'auth' ) ) {
			printf( '<tr><th scope="row">%s</th><td><code>%s</code><input type="hidden" id="rmd-bwp-auth" value="%s"></td></tr>', esc_html__( 'Login', 'rmd-backup-wordpress' ), esc_html( $sftp['auth'] ), esc_attr( $sftp['auth'] ) );
		} else {
			printf(
				'<tr><th scope="row"><label for="rmd-bwp-auth">%1$s</label></th><td><select id="rmd-bwp-auth" name="sftp[auth]"><option value="key" %2$s>%3$s</option><option value="password" %4$s>%5$s</option></select></td></tr>',
				esc_html__( 'Login', 'rmd-backup-wordpress' ),
				selected( $sftp['auth'], SftpSettings::AUTH_KEY, false ),
				esc_html__( 'SSH key (recommended)', 'rmd-backup-wordpress' ),
				selected( $sftp['auth'], SftpSettings::AUTH_PASSWORD, false ),
				esc_html__( 'Password', 'rmd-backup-wordpress' )
			);
		}
		self::render_ssh_key_row();
		if ( SftpSettings::locked( 'password' ) ) {
			printf( '<tr class="rmd-bwp-auth-row rmd-bwp-auth-password"><th scope="row">%s</th><td><em>%s</em></td></tr>', esc_html__( 'Password', 'rmd-backup-wordpress' ), esc_html__( 'Set in wp-config.php', 'rmd-backup-wordpress' ) );
		} else {
			printf(
				'<tr class="rmd-bwp-auth-row rmd-bwp-auth-password"><th scope="row"><label for="rmd-bwp-sftp-password">%1$s</label></th><td><input type="password" id="rmd-bwp-sftp-password" name="sftp[password]" value="" class="regular-text" autocomplete="new-password" placeholder="%2$s"><p class="description">%3$s</p>%4$s</td></tr>',
				esc_html__( 'Password', 'rmd-backup-wordpress' ),
				esc_attr( '' === $sftp['password'] ? '' : __( 'unchanged', 'rmd-backup-wordpress' ) ),
				esc_html__( 'Only for servers without SSH key login. With two-factor authentication on HiDrive the password login does not work. Stored encrypted with the security keys of wp-config.php; empty = keep the stored one.', 'rmd-backup-wordpress' ),
				'' === $sftp['password'] && ! SftpSettings::password_unreadable() ? '' : '<label><input type="checkbox" name="sftp[forget_password]" value="1"> ' . esc_html__( 'Delete stored password', 'rmd-backup-wordpress' ) . '</label>'
			);
		}
		self::sftp_field( 'path', __( 'Base folder', 'rmd-backup-wordpress' ), $sftp['path'], 'regular-text code', SftpSettings::DEFAULT_PATH, __( 'Folder for the backups of all sites, inside the own folder of the account (HiDrive: /users/<name>/backups). Empty = backups, "." = the own folder itself, a path starting with "/" is used as it is.', 'rmd-backup-wordpress' ) );
		self::sftp_field( 'folder', __( 'Folder for this site', 'rmd-backup-wordpress' ), $sftp['folder'], 'regular-text code', ArchiveName::site( home_url() ), __( 'Letters, digits, dots, hyphens. Default: the domain of the site.', 'rmd-backup-wordpress' ) );
		printf(
			'<tr><th scope="row">%s</th><td>%s%s<p class="description">%s</p></td></tr>',
			esc_html__( 'Host key', 'rmd-backup-wordpress' ),
			'' === $sftp['fingerprint'] ? '<em>' . esc_html__( 'not known yet', 'rmd-backup-wordpress' ) . '</em>' : '<code>' . esc_html( $sftp['fingerprint'] ) . '</code>',
			'' !== $sftp['fingerprint'] && ! SftpSettings::locked( 'fingerprint' )
				? ' <button type="submit" name="rmd_bwp_do" value="reset_hostkey" class="button button-link-delete rmd-bwp-confirm" data-confirm="' . esc_attr__( 'Save the settings and forget the host key? The next connection test stores the key the server presents.', 'rmd-backup-wordpress' ) . '">' . esc_html__( 'Reset host key', 'rmd-backup-wordpress' ) . '</button>'
				: '',
			esc_html__( 'Stored at the first connection test. Every upload checks that the server still presents this key, so a fake server cannot receive the backups.', 'rmd-backup-wordpress' )
		);
		echo '</tbody></table>';
	}

	/**
	 * Public key of this site with download and (re)generate links.
	 */
	private static function render_ssh_key_row(): void {
		$public = SftpSettings::public_key();
		echo '<tr class="rmd-bwp-auth-row rmd-bwp-auth-key"><th scope="row">' . esc_html__( 'SSH key of this site', 'rmd-backup-wordpress' ) . '</th><td>';

		if ( SftpSettings::private_key_unreadable() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The stored SSH key can no longer be decrypted (the security keys in wp-config.php changed). Create a new key pair and add its public key to the account.', 'rmd-backup-wordpress' ) . '</p></div>';
		}

		if ( '' === $public ) {
			if ( SftpSettings::locked( 'private_key' ) ) {
				echo '<p>' . esc_html__( 'RMD_BWP_SFTP_PRIVATE_KEY in wp-config.php is not a valid private key.', 'rmd-backup-wordpress' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'This site has no key pair yet. The private key is created here and never leaves this site; only the public key is added to the account.', 'rmd-backup-wordpress' ) . '</p>';
				echo '<p><button type="submit" name="rmd_bwp_do" value="generate_key" class="button">' . esc_html__( 'Create key pair', 'rmd-backup-wordpress' ) . '</button></p>';
			}
			echo '</td></tr>';
			return;
		}

		$fingerprints = SshKey::fingerprints( $public );
		printf( '<textarea class="large-text code rmd-bwp-pubkey" rows="2" readonly>%s</textarea>', esc_textarea( $public ) );
		printf(
			'<p class="description">%s<br><code>%s</code><br><code>MD5:%s</code></p>',
			esc_html__( 'Fingerprints (to compare with the key list of the account):', 'rmd-backup-wordpress' ),
			esc_html( $fingerprints['sha256'] ),
			esc_html( $fingerprints['md5'] )
		);
		printf(
			'<p><a class="button" href="%s">%s</a>',
			esc_url( self::action_url( 'rmd_bwp_download_pubkey', [] ) ),
			esc_html__( 'Download public key', 'rmd-backup-wordpress' )
		);
		if ( ! SftpSettings::locked( 'private_key' ) ) {
			printf(
				' <button type="submit" name="rmd_bwp_do" value="generate_key" class="button rmd-bwp-confirm" data-confirm="%s">%s</button>',
				esc_attr__( 'Create a new key pair? The current key stops working for this site. Remove its public key from the account afterwards.', 'rmd-backup-wordpress' ),
				esc_html__( 'Create new key pair', 'rmd-backup-wordpress' )
			);
		}
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'HiDrive: log in as owner, Settings → Account → choose the backup account → Open-SSH → "SSH Schlüssel hinterlegen", upload the downloaded .pub file. Each site has its own key; to lock out a site, delete only its key there. The key login also works with two-factor authentication.', 'rmd-backup-wordpress' ) . '</p>';
		echo '</td></tr>';
	}

	private static function sftp_field( string $key, string $label, string $value, string $css_class, string $placeholder, string $description = '' ): void {
		if ( SftpSettings::locked( $key ) ) {
			printf(
				'<tr><th scope="row">%s</th><td><code>%s</code><p class="description">%s</p></td></tr>',
				esc_html( $label ),
				esc_html( $value ),
				esc_html__( 'Set in wp-config.php', 'rmd-backup-wordpress' )
			);
			return;
		}
		$stored = get_option( SftpSettings::OPTION, [] );
		$raw    = is_array( $stored ) && isset( $stored[ $key ] ) && is_scalar( $stored[ $key ] ) ? (string) $stored[ $key ] : '';
		self::text_field( $key, $label, $raw, $description, $css_class, false, '' === $placeholder ? $value : $placeholder, '', 'sftp' );
	}

	private static function text_field( string $key, string $label, string $value, string $description, string $css_class, bool $required = false, string $placeholder = '', string $row_class = '', string $group = 'profile' ): void {
		printf(
			'<tr class="%8$s"><th scope="row"><label for="rmd-bwp-%1$s">%2$s</label></th><td><input type="text" id="rmd-bwp-%1$s" name="%9$s[%1$s]" value="%3$s" class="%4$s" placeholder="%5$s" %6$s>%7$s</td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( $value ),
			esc_attr( $css_class ),
			esc_attr( $placeholder ),
			$required ? 'required' : '',
			'' === $description ? '' : '<p class="description">' . esc_html( $description ) . '</p>',
			esc_attr( $row_class ),
			esc_attr( $group )
		);
	}

	private static function number_field( string $key, string $label, int $value, int $min, int $max, string $description, string $row_class = '', string $group = 'profile' ): void {
		printf(
			'<tr class="%7$s"><th scope="row"><label for="rmd-bwp-%1$s">%2$s</label></th><td><input type="number" id="rmd-bwp-%1$s" name="%8$s[%1$s]" value="%3$d" min="%4$d" max="%5$d" class="small-text"><p class="description">%6$s</p></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			(int) $value,
			(int) $min,
			(int) $max,
			esc_html( $description ),
			esc_attr( $row_class ),
			esc_attr( $group )
		);
	}

	private static function checkbox_field( string $key, string $label, bool $checked, string $description ): void {
		printf(
			'<tr><th scope="row">%2$s</th><td><input type="hidden" name="profile[%1$s]" value="0"><label><input type="checkbox" name="profile[%1$s]" value="1" %3$s> %4$s</label></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			checked( $checked, true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed attribute string.
			esc_html( $description )
		);
	}

	/**
	 * @param array<string, string> $options
	 */
	private static function select_field( string $key, string $label, string $value, array $options, string $description, string $row_class = '' ): void {
		printf( '<tr class="%3$s"><th scope="row"><label for="rmd-bwp-%1$s">%2$s</label></th><td><select id="rmd-bwp-%1$s" name="profile[%1$s]">', esc_attr( $key ), esc_html( $label ), esc_attr( $row_class ) );
		foreach ( $options as $option => $option_label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( (string) $option ), selected( $value, (string) $option, false ), esc_html( $option_label ) );
		}
		echo '</select>' . ( '' === $description ? '' : '<p class="description">' . esc_html( $description ) . '</p>' ) . '</td></tr>';
	}

	/**
	 * @param list<string> $lines
	 */
	private static function textarea_field( string $key, string $label, array $lines, string $description, int $rows = 8 ): void {
		printf(
			'<tr><th scope="row"><label for="rmd-bwp-%1$s">%2$s</label></th><td><textarea id="rmd-bwp-%1$s" name="profile[%1$s]" rows="%3$d" class="large-text code">%4$s</textarea><p class="description">%5$s</p></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			(int) $rows,
			esc_textarea( implode( "\n", $lines ) ),
			esc_html( $description )
		);
	}

	/**
	 * @return array<string, string>
	 */
	public static function part_labels(): array {
		return [
			'database' => __( 'Database', 'rmd-backup-wordpress' ),
			'core'     => __( 'WordPress core (wp-admin, wp-includes, files in the main folder)', 'rmd-backup-wordpress' ),
			'config'   => __( 'wp-config.php', 'rmd-backup-wordpress' ),
			'plugins'  => __( 'Plugins', 'rmd-backup-wordpress' ),
			'themes'   => __( 'Themes', 'rmd-backup-wordpress' ),
			'uploads'  => __( 'Uploads (media library)', 'rmd-backup-wordpress' ),
			'content'  => __( 'Rest of wp-content (mu-plugins, languages, …)', 'rmd-backup-wordpress' ),
		];
	}

	/**
	 * @return array<string, string>
	 */
	private static function schedule_labels(): array {
		return [
			'manual'  => __( 'Only manually', 'rmd-backup-wordpress' ),
			'hourly'  => __( 'Hourly', 'rmd-backup-wordpress' ),
			'daily'   => __( 'Daily', 'rmd-backup-wordpress' ),
			'weekly'  => __( 'Weekly', 'rmd-backup-wordpress' ),
			'monthly' => __( 'Monthly', 'rmd-backup-wordpress' ),
		];
	}

	/**
	 * @return array<int, string>
	 */
	private static function weekday_labels(): array {
		global $wp_locale;
		$labels = [];
		for ( $day = 1; $day <= 7; $day++ ) {
			$labels[ $day ] = $wp_locale->get_weekday( $day % 7 );
		}
		return $labels;
	}

	/**
	 * @return array<string, string>
	 */
	private static function notify_labels(): array {
		return [
			'off'      => __( 'Never', 'rmd-backup-wordpress' ),
			'problems' => __( 'Only after warnings or errors', 'rmd-backup-wordpress' ),
			'always'   => __( 'After every run', 'rmd-backup-wordpress' ),
		];
	}

	private static function schedule_label( Profile $profile ): string {
		$weekday = self::weekday_labels()[ $profile->weekday ] ?? '';
		return match ( $profile->schedule ) {
			/* translators: %s: minute */
			'hourly'  => sprintf( __( 'Hourly at minute %s', 'rmd-backup-wordpress' ), substr( $profile->time, 3 ) ),
			/* translators: %s: time */
			'daily'   => sprintf( __( 'Daily at %s', 'rmd-backup-wordpress' ), $profile->time ),
			/* translators: 1: day of the week, 2: time */
			'weekly'  => sprintf( __( 'Weekly on %1$s at %2$s', 'rmd-backup-wordpress' ), $weekday, $profile->time ),
			/* translators: 1: day of the month, 2: time */
			'monthly' => sprintf( __( 'Monthly on day %1$d at %2$s', 'rmd-backup-wordpress' ), $profile->monthday, $profile->time ),
			default   => __( 'Only manually', 'rmd-backup-wordpress' ),
		};
	}

	private static function keep_label( Profile $profile ): string {
		$label = self::retention_label( $profile->keep_count, $profile->keep_days, $profile->keep_weekly, $profile->keep_monthly );
		if ( ! $profile->remote ) {
			return $label;
		}
		/* translators: 1: retention on the site, 2: retention on the SFTP server */
		return sprintf( __( 'site: %1$s; SFTP: %2$s', 'rmd-backup-wordpress' ), $label, self::retention_label( $profile->remote_keep_count, $profile->remote_keep_days, $profile->remote_keep_weekly, $profile->remote_keep_monthly ) );
	}

	private static function retention_label( int $count, int $days, int $weekly, int $monthly ): string {
		$parts = [];
		if ( $count > 0 ) {
			/* translators: %d: number of backups */
			$parts[] = sprintf( _n( 'newest %d', 'newest %d', $count, 'rmd-backup-wordpress' ), $count );
		}
		if ( $days > 0 ) {
			/* translators: %d: number of days */
			$parts[] = sprintf( _n( '%d day', '%d days', $days, 'rmd-backup-wordpress' ), $days );
		}
		if ( [] === $parts ) {
			return __( 'all', 'rmd-backup-wordpress' );
		}
		if ( $weekly > 0 ) {
			/* translators: %d: number of weeks */
			$parts[] = sprintf( __( '%d weekly', 'rmd-backup-wordpress' ), $weekly );
		}
		if ( $monthly > 0 ) {
			/* translators: %d: number of months */
			$parts[] = sprintf( __( '%d monthly', 'rmd-backup-wordpress' ), $monthly );
		}
		return implode( ', ', $parts );
	}

	private static function trigger_label( string $trigger ): string {
		return match ( $trigger ) {
			'manual'   => __( 'Manual', 'rmd-backup-wordpress' ),
			'schedule' => __( 'Schedule', 'rmd-backup-wordpress' ),
			'cli'      => __( 'WP-CLI', 'rmd-backup-wordpress' ),
			default    => '–',
		};
	}

	private static function date( int $timestamp ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	private static function error_message( string $code ): string {
		$messages = [
			'name_required'     => __( 'Enter a name.', 'rmd-backup-wordpress' ),
			'parts_required'    => __( 'Select at least one part to back up.', 'rmd-backup-wordpress' ),
			'invalid_time'      => __( 'Enter the time as HH:MM, e.g. 03:00.', 'rmd-backup-wordpress' ),
			'invalid_email'     => __( 'The email address is not valid.', 'rmd-backup-wordpress' ),
			'invalid_recipient' => __( 'The public key is not a valid age key (age1…).', 'rmd-backup-wordpress' ),
			'pq_recipient'      => __( 'Post-quantum keys (age1pq…) are not supported yet. Create the key with age-keygen without -pq.', 'rmd-backup-wordpress' ),
			'invalid_host'      => __( 'The server name is not valid.', 'rmd-backup-wordpress' ),
			'invalid_port'      => __( 'The port must be a number between 1 and 65535.', 'rmd-backup-wordpress' ),
			'invalid_user'      => __( 'The user name contains invalid characters.', 'rmd-backup-wordpress' ),
			'invalid_path'      => __( 'The base folder must not contain "..".', 'rmd-backup-wordpress' ),
			'invalid_folder'    => __( 'The folder name may only contain letters, digits, dots, hyphens and underscores.', 'rmd-backup-wordpress' ),
		];
		return $messages[ $code ] ?? $code;
	}

	private static function render_notices(): void {
		$notice = isset( $_GET['rmd_bwp_notice'] ) ? sanitize_key( wp_unslash( $_GET['rmd_bwp_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$error  = get_transient( self::ERRORS_TRANSIENT . 'message_' . get_current_user_id() );
		if ( is_string( $error ) && '' !== $error ) {
			delete_transient( self::ERRORS_TRANSIENT . 'message_' . get_current_user_id() );
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $error ) . '</p></div>';
		}
		$success = get_transient( self::ERRORS_TRANSIENT . 'success_' . get_current_user_id() );
		if ( is_string( $success ) && '' !== $success ) {
			delete_transient( self::ERRORS_TRANSIENT . 'success_' . get_current_user_id() );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $success ) . '</p></div>';
		}
		// One question at a time: the schedule offer follows once the upload offer is answered.
		if ( ! self::render_remote_offer() ) {
			self::render_schedule_offer();
		}

		$messages = [
			'hostkey_reset'   => __( 'Settings saved and host key reset. The next connection test stores the key the server presents.', 'rmd-backup-wordpress' ),
			'key_generated'   => __( 'Settings saved and key pair created. Download the public key, add it to the SFTP account and click "Save and test connection".', 'rmd-backup-wordpress' ),
			'profile_saved'   => __( 'Profile saved.', 'rmd-backup-wordpress' ),
			'profile_copied'  => __( 'Profile duplicated.', 'rmd-backup-wordpress' ),
			'profile_deleted' => __( 'Profile deleted.', 'rmd-backup-wordpress' ),
			'backup_deleted'  => __( 'Backup deleted.', 'rmd-backup-wordpress' ),
			'log_deleted'     => __( 'Log deleted.', 'rmd-backup-wordpress' ),
			'settings_saved'  => __( 'Settings saved.', 'rmd-backup-wordpress' ),
			'remote_enabled'  => __( 'Upload to SFTP enabled for all profiles.', 'rmd-backup-wordpress' ),
		];
		if ( isset( $messages[ $notice ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $messages[ $notice ] ) . '</p></div>';
		}
	}

	public static function save_profile(): void {
		self::guard( 'rmd_bwp_save_profile' );

		$raw    = isset( $_POST['profile'] ) && is_array( $_POST['profile'] ) ? wp_unslash( $_POST['profile'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- Normalized by Profile::parse(), nonce checked in guard().
		$id     = sanitize_key( (string) ( $raw['id'] ?? '' ) );
		$is_new = '' === $id || null === Settings::profile( $id );
		$result = Profile::parse( [ 'id' => $is_new ? '' : $id ] + $raw );

		if ( [] !== $result['errors'] ) {
			set_transient(
				self::ERRORS_TRANSIENT . get_current_user_id(),
				[
					'id'     => $is_new ? '' : $id,
					'errors' => $result['errors'],
					'values' => array_intersect_key( $raw, Profile::defaults() ),
				],
				5 * MINUTE_IN_SECONDS
			);
			self::redirect(
				self::url(
					array_filter(
						[
							'tab'     => 'profiles',
							'action'  => 'edit',
							'profile' => $is_new ? '' : $id,
						]
					)
				)
			);
		}

		Runner::sync( Settings::save_profile( $result['profile'], $is_new ) );
		self::redirect(
			self::url(
				[
					'tab'            => 'profiles',
					'rmd_bwp_notice' => 'profile_saved',
				]
			)
		);
	}

	public static function copy_profile(): void {
		$id = isset( $_GET['profile'] ) ? sanitize_key( wp_unslash( $_GET['profile'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked in guard().
		self::guard( 'rmd_bwp_copy_profile' );
		$profile = Settings::profile( $id );
		if ( null !== $profile ) {
			$copy = Profile::parse(
				[
					'id'       => '',
					/* translators: %s: profile name */
					'name'     => sprintf( __( '%s (copy)', 'rmd-backup-wordpress' ), $profile->name ),
					'schedule' => 'manual',
				] + $profile->to_array()
			)['profile'];
			Settings::save_profile( $copy, true );
		}
		self::redirect(
			self::url(
				[
					'tab'            => 'profiles',
					'rmd_bwp_notice' => 'profile_copied',
				]
			)
		);
	}

	public static function delete_profile(): void {
		$id = isset( $_GET['profile'] ) ? sanitize_key( wp_unslash( $_GET['profile'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked in guard().
		self::guard( 'rmd_bwp_delete_profile' );
		Settings::delete_profile( $id );
		Runner::unschedule( $id );
		self::redirect(
			self::url(
				[
					'tab'            => 'profiles',
					'rmd_bwp_notice' => 'profile_deleted',
				]
			)
		);
	}

	public static function download(): void {
		$file = self::file_param();
		self::guard( 'rmd_bwp_download' );
		if ( str_ends_with( $file, '.log' ) ) {
			$path = LogStore::path( $file );
			$type = 'text/plain; charset=utf-8';
		} else {
			$path = Destinations::local()->path( $file );
			$type = str_ends_with( $file, '.age' ) ? 'application/octet-stream' : 'application/zip';
		}
		if ( null === $path ) {
			wp_die( esc_html__( 'This file does not exist.', 'rmd-backup-wordpress' ), 404 );
		}
		Storage::send( $path, $type );
	}

	public static function delete_backup(): void {
		$file = self::file_param();
		self::guard( 'rmd_bwp_delete_backup' );
		try {
			Destinations::local()->delete( $file );
		} catch ( Throwable $e ) {
			self::fail( wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
		}
		self::redirect( self::url( [ 'rmd_bwp_notice' => 'backup_deleted' ] ) );
	}

	public static function delete_log(): void {
		$file = self::file_param();
		self::guard( 'rmd_bwp_delete_log' );
		try {
			LogStore::delete( $file );
		} catch ( Throwable $e ) {
			self::fail( wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
		}
		self::redirect(
			self::url(
				[
					'tab'            => 'logs',
					'rmd_bwp_notice' => 'log_deleted',
				]
			)
		);
	}

	/**
	 * Saves the whole settings tab (general and SFTP) in one go, then runs the
	 * action of the clicked button. Nothing is saved if a value is invalid.
	 */
	public static function save_settings(): void {
		self::guard( 'rmd_bwp_save_settings' );
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- Normalized by Settings::parse() and SftpSettings::parse(), nonce checked in guard().
		$raw_settings = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : [];
		$raw_sftp     = isset( $_POST['sftp'] ) && is_array( $_POST['sftp'] ) ? wp_unslash( $_POST['sftp'] ) : [];
		$action       = isset( $_POST['rmd_bwp_do'] ) ? sanitize_key( wp_unslash( $_POST['rmd_bwp_do'] ) ) : 'save';
		// phpcs:enable

		$sftp   = SftpSettings::parse( $raw_sftp );
		$errors = array_values( array_unique( array_merge( Settings::parse( $raw_settings )['errors'], $sftp['errors'] ) ) );
		if ( [] !== $errors ) {
			self::fail( implode( ' ', array_map( [ self::class, 'error_message' ], $errors ) ), 'settings' );
		}
		Settings::save( $raw_settings );
		SftpSettings::store( $sftp['settings'] );

		match ( $action ) {
			'test'          => self::test_sftp(),
			'generate_key'  => self::generate_key(),
			'reset_hostkey' => self::reset_hostkey(),
			default         => self::redirect(
				self::url(
					[
						'tab'            => 'settings',
						'rmd_bwp_notice' => 'settings_saved',
					]
				)
			),
		};
	}

	/**
	 * Connects, checks write access and stores the host key if none is pinned yet.
	 */
	private static function test_sftp(): never {
		$settings = SftpSettings::get();
		try {
			$result = ( new SftpDestination( $settings ) )->test();
		} catch ( Throwable $e ) {
			self::fail(
				sprintf(
					/* translators: %s: error message */
					__( 'Settings saved, but the connection test failed: %s', 'rmd-backup-wordpress' ),
					wp_specialchars_decode( $e->getMessage(), ENT_QUOTES )
				),
				'settings'
			);
		}

		if ( '' === $settings['fingerprint'] ) {
			SftpSettings::save_fingerprint( $result['fingerprint'] );
		}
		if ( '' !== Settings::recipient() && [] !== self::profiles_without_upload() ) {
			set_transient( self::ERRORS_TRANSIENT . 'offer_remote_' . get_current_user_id(), 1, 5 * MINUTE_IN_SECONDS );
		}
		if ( null !== self::unscheduled_full_profile() ) {
			set_transient( self::ERRORS_TRANSIENT . 'offer_schedule_' . get_current_user_id(), 1, 15 * MINUTE_IN_SECONDS );
		}
		set_transient(
			self::ERRORS_TRANSIENT . 'success_' . get_current_user_id(),
			sprintf(
				/* translators: 1: folder, 2: number of backups, 3: host key fingerprint */
				__( 'Settings saved. Connection works. Folder %1$s is writable and contains %2$d backups of this site. Host key: %3$s', 'rmd-backup-wordpress' ),
				$result['directory'],
				$result['backups'],
				$result['fingerprint']
			),
			MINUTE_IN_SECONDS
		);
		self::redirect( self::url( [ 'tab' => 'settings' ] ) . '#sftp' );
	}

	private static function generate_key(): never {
		if ( SftpSettings::locked( 'private_key' ) ) {
			self::fail( __( 'The SSH key is set in wp-config.php.', 'rmd-backup-wordpress' ), 'settings' );
		}
		try {
			SftpSettings::generate_key();
		} catch ( Throwable $e ) {
			self::fail( wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ), 'settings' );
		}
		self::redirect(
			self::url(
				[
					'tab'            => 'settings',
					'rmd_bwp_notice' => 'key_generated',
				]
			) . '#sftp'
		);
	}

	private static function reset_hostkey(): never {
		SftpSettings::save_fingerprint( '' );
		self::redirect(
			self::url(
				[
					'tab'            => 'settings',
					'rmd_bwp_notice' => 'hostkey_reset',
				]
			) . '#sftp'
		);
	}

	/**
	 * After the first successful connection test: offer to enable the upload
	 * for every profile that does not upload yet. "No" leaves it to the profiles.
	 */
	private static function render_remote_offer(): bool {
		$key = self::ERRORS_TRANSIENT . 'offer_remote_' . get_current_user_id();
		if ( ! get_transient( $key ) ) {
			return false;
		}
		delete_transient( $key );
		$profiles = self::profiles_without_upload();
		if ( [] === $profiles ) {
			return false;
		}
		printf(
			'<div class="notice notice-info rmd-bwp-offer"><p><strong>%1$s</strong></p><p>%2$s</p><ul>%3$s</ul><form method="post" action="%4$s"><input type="hidden" name="action" value="rmd_bwp_enable_remote">%5$s<p><button type="submit" class="button button-primary">%6$s</button> <a class="button" href="%7$s">%8$s</a></p></form></div>',
			esc_html__( 'Upload the backups of all profiles to the SFTP server?', 'rmd-backup-wordpress' ),
			esc_html__( 'These profiles do not upload yet. With "No" you can enable "Upload to SFTP" per profile later.', 'rmd-backup-wordpress' ),
			implode( '', array_map( static fn( Profile $profile ): string => '<li>' . esc_html( $profile->name ) . '</li>', $profiles ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the callback.
			esc_url( admin_url( 'admin-post.php' ) ),
			wp_nonce_field( 'rmd_bwp_enable_remote', '_wpnonce', true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core nonce markup.
			esc_html__( 'Yes, enable for all profiles', 'rmd-backup-wordpress' ),
			esc_url( self::url( [ 'tab' => 'settings' ] ) ),
			esc_html__( 'No', 'rmd-backup-wordpress' )
		);
		return true;
	}

	/**
	 * After the upload offer: offer to run the full backup on a schedule. The
	 * start time is picked at random, so sites sharing one SFTP server do not
	 * all upload at the same moment.
	 */
	private static function render_schedule_offer(): void {
		$key = self::ERRORS_TRANSIENT . 'offer_schedule_' . get_current_user_id();
		if ( ! get_transient( $key ) ) {
			return;
		}
		delete_transient( $key );
		$profile = self::unscheduled_full_profile();
		if ( null === $profile ) {
			return;
		}

		$options = '';
		foreach ( array_intersect_key( self::schedule_labels(), array_flip( self::OFFERED_SCHEDULES ) ) as $value => $label ) {
			$options .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $value, 'monthly', false ), esc_html( $label ) );
		}

		printf(
			'<div class="notice notice-info rmd-bwp-offer"><p><strong>%1$s</strong></p><p>%2$s</p><form method="post" action="%3$s"><input type="hidden" name="action" value="rmd_bwp_schedule_full">%4$s<p><label for="rmd-bwp-offer-schedule">%5$s</label> <select id="rmd-bwp-offer-schedule" name="schedule">%6$s</select></p><p><button type="submit" class="button button-primary">%7$s</button> <a class="button" href="%8$s">%9$s</a></p></form></div>',
			esc_html(
				sprintf(
					/* translators: %s: profile name */
					__( 'Run the profile "%s" on a schedule?', 'rmd-backup-wordpress' ),
					$profile->name
				)
			),
			esc_html(
				sprintf(
					/* translators: 1: time, 2: time */
					__( 'The start time is picked at random between %1$s and %2$s, so that sites sharing one SFTP server do not all back up at the same moment. With "No" the profile stays manual; you can set a schedule in the profile later.', 'rmd-backup-wordpress' ),
					Schedule::spread_time( 0 ),
					sprintf( '%02d:00', Schedule::SPREAD_FROM_HOUR + intdiv( Schedule::SPREAD_MINUTES, 60 ) )
				)
			),
			esc_url( admin_url( 'admin-post.php' ) ),
			wp_nonce_field( 'rmd_bwp_schedule_full', '_wpnonce', true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core nonce markup.
			esc_html__( 'Schedule', 'rmd-backup-wordpress' ),
			$options, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			esc_html__( 'Yes, schedule', 'rmd-backup-wordpress' ),
			esc_url( self::url( [ 'tab' => 'settings' ] ) ),
			esc_html__( 'No', 'rmd-backup-wordpress' )
		);
	}

	/**
	 * The profile that backs up everything (preset "full", otherwise the first
	 * one with all parts), if it only runs manually so far.
	 */
	private static function unscheduled_full_profile(): ?Profile {
		$profiles = Settings::profiles();
		$full     = $profiles['full'] ?? null;
		if ( null === $full ) {
			foreach ( $profiles as $profile ) {
				if ( [] === array_diff( Profile::PARTS, $profile->parts ) ) {
					$full = $profile;
					break;
				}
			}
		}
		return null !== $full && ! $full->is_scheduled() ? $full : null;
	}

	public static function schedule_full(): void {
		self::guard( 'rmd_bwp_schedule_full' );
		$profile = self::unscheduled_full_profile();
		if ( null === $profile ) {
			self::fail( __( 'There is no full backup profile without a schedule.', 'rmd-backup-wordpress' ), 'profiles' );
		}

		$schedule = isset( $_POST['schedule'] ) ? sanitize_key( wp_unslash( $_POST['schedule'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		if ( ! in_array( $schedule, self::OFFERED_SCHEDULES, true ) ) {
			$schedule = 'monthly';
		}

		$profile = Profile::parse(
			[
				'schedule' => $schedule,
				'time'     => Schedule::spread_time( wp_rand( 0, Schedule::SPREAD_MINUTES - 1 ) ),
			] + $profile->to_array()
		)['profile'];
		Runner::sync( Settings::save_profile( $profile, false ) );

		set_transient(
			self::ERRORS_TRANSIENT . 'success_' . get_current_user_id(),
			sprintf(
				/* translators: 1: profile name, 2: schedule, e.g. "Monthly on day 1 at 02:37" */
				__( 'Schedule set for "%1$s": %2$s.', 'rmd-backup-wordpress' ),
				$profile->name,
				self::schedule_label( $profile )
			),
			MINUTE_IN_SECONDS
		);
		self::redirect( self::url() );
	}

	/**
	 * @return list<Profile>
	 */
	private static function profiles_without_upload(): array {
		return array_values( array_filter( Settings::profiles(), static fn( Profile $profile ): bool => ! $profile->remote ) );
	}

	public static function enable_remote(): void {
		self::guard( 'rmd_bwp_enable_remote' );
		if ( '' === Settings::recipient() ) {
			self::fail( __( 'Uploads to the SFTP server require encryption. Enter an age public key in the settings.', 'rmd-backup-wordpress' ), 'settings' );
		}
		foreach ( self::profiles_without_upload() as $profile ) {
			Settings::save_profile( Profile::parse( [ 'remote' => true ] + $profile->to_array() )['profile'], false );
		}
		self::redirect(
			self::url(
				[
					'tab'            => 'profiles',
					'rmd_bwp_notice' => 'remote_enabled',
				]
			)
		);
	}

	/**
	 * Deletes selected BackWPup files of one folder, or the whole folder.
	 */
	public static function cleanup_backwpup(): void {
		self::guard( 'rmd_bwp_backwpup_cleanup' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$folder = isset( $_POST['folder'] ) ? sanitize_key( wp_unslash( $_POST['folder'] ) ) : '';
		$action = isset( $_POST['rmd_bwp_do'] ) ? sanitize_key( wp_unslash( $_POST['rmd_bwp_do'] ) ) : '';
		$keys   = isset( $_POST['files'] ) && is_array( $_POST['files'] ) ? array_map( 'sanitize_key', array_filter( wp_unslash( $_POST['files'] ), 'is_string' ) ) : [];
		// phpcs:enable

		if ( 'delete_folder' === $action ) {
			try {
				BackWPup::delete_folder( $folder );
			} catch ( Throwable $e ) {
				self::fail( wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ), 'backwpup' );
			}
			set_transient( self::ERRORS_TRANSIENT . 'success_' . get_current_user_id(), __( 'Folder deleted.', 'rmd-backup-wordpress' ), MINUTE_IN_SECONDS );
			self::redirect( self::url( [ 'tab' => 'backwpup' ] ) );
		}

		if ( [] === $keys ) {
			self::fail( __( 'Select at least one file.', 'rmd-backup-wordpress' ), 'backwpup' );
		}
		$result  = BackWPup::delete_files( $folder, array_values( $keys ) );
		$message = sprintf(
			/* translators: 1: number of files, 2: size */
			_n( '%1$d file deleted, %2$s freed.', '%1$d files deleted, %2$s freed.', $result['deleted'], 'rmd-backup-wordpress' ),
			$result['deleted'],
			(string) size_format( $result['size'] )
		);
		if ( [] !== $result['failed'] ) {
			self::fail(
				$message . ' ' . sprintf(
					/* translators: %s: list of file names */
					__( 'Could not delete: %s', 'rmd-backup-wordpress' ),
					implode( ', ', $result['failed'] )
				),
				'backwpup'
			);
		}
		set_transient( self::ERRORS_TRANSIENT . 'success_' . get_current_user_id(), $message, MINUTE_IN_SECONDS );
		self::redirect( self::url( [ 'tab' => 'backwpup' ] ) );
	}

	public static function download_pubkey(): void {
		self::guard( 'rmd_bwp_download_pubkey' );
		$public = SftpSettings::public_key();
		if ( '' === $public ) {
			wp_die( esc_html__( 'This site has no SSH key yet.', 'rmd-backup-wordpress' ), 404 );
		}
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="rmd-backup_' . ArchiveName::site( home_url() ) . '.pub"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $public . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text file download.
		exit;
	}

	/**
	 * Link to an admin-post action with a nonce.
	 *
	 * @param array<string, string> $args
	 */
	private static function action_url( string $action, array $args ): string {
		return wp_nonce_url( add_query_arg( [ 'action' => $action ] + $args, admin_url( 'admin-post.php' ) ), $action );
	}

	private static function file_param(): string {
		return isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked in guard(); the name is validated by ArchiveName.
	}

	private static function guard( string $nonce_action ): void {
		if ( ! current_user_can( Plugin::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'rmd-backup-wordpress' ), 403 );
		}
		check_admin_referer( $nonce_action );
	}

	private static function fail( string $message, string $tab = '' ): never {
		set_transient( self::ERRORS_TRANSIENT . 'message_' . get_current_user_id(), $message, MINUTE_IN_SECONDS );
		self::redirect( self::url( '' === $tab ? [] : [ 'tab' => $tab ] ) );
	}

	private static function redirect( string $url ): never {
		wp_safe_redirect( $url );
		exit;
	}
}
