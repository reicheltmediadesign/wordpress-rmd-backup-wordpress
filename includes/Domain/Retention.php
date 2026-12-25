<?php
/**
 * Decides which backups (or logs) to delete: everything beyond the newest
 * $keep_count and everything older than $keep_days. On top of that the newest
 * item of each of the last $keep_weekly weeks and $keep_monthly months that
 * have one is kept, whatever the two limits say. The newest item is always
 * kept, so a misconfigured rule never removes the last backup.
 *
 * @package RMD\BackupWordpress
 */

namespace RMD\BackupWordpress\Domain;

use DateTimeImmutable;
use DateTimeZone;

final class Retention {

	/**
	 * @param list<array{name: string, created: int}> $items
	 * @param int                                     $keep_count   0 = no limit.
	 * @param int                                     $keep_days    0 = no limit.
	 * @param int                                     $keep_weekly  Weeks (Monday to Sunday) to keep one item of; 0 = off.
	 * @param int                                     $keep_monthly Months to keep one item of; 0 = off.
	 * @param DateTimeZone|null                       $zone         Time zone for week and month boundaries; null = UTC.
	 * @return list<string> Names to delete.
	 */
	public static function expired( array $items, int $keep_count, int $keep_days, int $now, int $keep_weekly = 0, int $keep_monthly = 0, ?DateTimeZone $zone = null ): array {
		usort(
			$items,
			static fn( array $a, array $b ): int => [ $b['created'], $b['name'] ] <=> [ $a['created'], $a['name'] ]
		);

		$kept = self::newest_per_period( $items, 'o-W', $keep_weekly, $zone )
			+ self::newest_per_period( $items, 'Y-m', $keep_monthly, $zone );

		$limit  = $now - $keep_days * 86400;
		$delete = [];
		foreach ( $items as $index => $item ) {
			if ( 0 === $index || isset( $kept[ $item['name'] ] ) ) {
				continue;
			}
			if ( ( $keep_count > 0 && $index >= $keep_count ) || ( $keep_days > 0 && $item['created'] < $limit ) ) {
				$delete[] = $item['name'];
			}
		}
		return $delete;
	}

	/**
	 * Newest item of each of the $periods most recent periods that have one.
	 *
	 * @param list<array{name: string, created: int}> $items  Newest first.
	 * @param string                                  $format Date format that names the period.
	 * @return array<string, true> Keyed by item name.
	 */
	private static function newest_per_period( array $items, string $format, int $periods, ?DateTimeZone $zone ): array {
		$zone ??= new DateTimeZone( 'UTC' );
		$seen   = [];
		$kept   = [];
		foreach ( $items as $item ) {
			if ( count( $seen ) >= $periods ) {
				break;
			}
			$period = ( new DateTimeImmutable( '@' . $item['created'] ) )->setTimezone( $zone )->format( $format );
			if ( ! isset( $seen[ $period ] ) ) {
				$seen[ $period ]       = true;
				$kept[ $item['name'] ] = true;
			}
		}
		return $kept;
	}
}
