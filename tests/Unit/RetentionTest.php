<?php
declare(strict_types=1);

namespace RMD\BackupWordpress\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RMD\BackupWordpress\Domain\Retention;

final class RetentionTest extends TestCase {

	private const NOW = 1800000000;

	/**
	 * @return list<array{name: string, created: int}>
	 */
	private static function items( int ...$days_ago ): array {
		return array_map(
			static fn( int $days ): array => [
				'name'    => 'b' . $days,
				'created' => self::NOW - $days * 86400,
			],
			$days_ago
		);
	}

	public function test_keeps_newest_count(): void {
		self::assertSame( [ 'b3', 'b4' ], Retention::expired( self::items( 4, 0, 2, 1, 3 ), 3, 0, self::NOW ) );
	}

	public function test_keeps_by_age(): void {
		self::assertSame( [ 'b10', 'b40' ], Retention::expired( self::items( 1, 10, 5, 40 ), 0, 7, self::NOW ) );
	}

	public function test_both_rules_combine(): void {
		self::assertSame( [ 'b2', 'b20' ], Retention::expired( self::items( 0, 1, 2, 20 ), 2, 10, self::NOW ) );
	}

	public function test_newest_is_always_kept(): void {
		self::assertSame( [ 'b60' ], Retention::expired( self::items( 50, 60 ), 1, 7, self::NOW ) );
		self::assertSame( [], Retention::expired( self::items( 50 ), 1, 7, self::NOW ) );
	}

	public function test_weekly_and_monthly_are_kept_beyond_the_limits(): void {
		// NOW is Friday 2027-01-15 08:00 UTC; daily backups for 60 days.
		$expired = Retention::expired( self::items( ...range( 0, 59 ) ), 0, 7, self::NOW, 4, 3 );
		$kept    = array_values( array_diff( array_map( static fn( int $d ): string => 'b' . $d, range( 0, 59 ) ), $expired ) );

		// 0-7: last 7 days. 5, 12, 19: Sundays of the three weeks before the current one.
		// 15: 2026-12-31, 46: 2026-11-30 (January is covered by the newest backup).
		self::assertSame( [ 'b0', 'b1', 'b2', 'b3', 'b4', 'b5', 'b6', 'b7', 'b12', 'b15', 'b19', 'b46' ], $kept );
	}

	public function test_weekly_counts_only_weeks_with_backups(): void {
		// 40 is a Sunday, 41 the Saturday before it.
		self::assertSame( [ 'b1', 'b41', 'b100' ], Retention::expired( self::items( 0, 1, 40, 41, 100 ), 1, 0, self::NOW, 2, 0 ) );
	}

	public function test_periods_follow_the_time_zone(): void {
		// 2026-12-31 23:30 UTC is already January in Berlin.
		$items = [
			[
				'name'    => 'new',
				'created' => self::NOW,
			],
			[
				'name'    => 'edge',
				'created' => 1798759800,
			],
		];
		self::assertSame( [], Retention::expired( $items, 1, 0, self::NOW, 0, 2 ) );
		self::assertSame( [ 'edge' ], Retention::expired( $items, 1, 0, self::NOW, 0, 2, new \DateTimeZone( 'Europe/Berlin' ) ) );
	}

	public function test_no_limits_keep_everything(): void {
		self::assertSame( [], Retention::expired( self::items( 1, 100, 1000 ), 0, 0, self::NOW ) );
	}
}
