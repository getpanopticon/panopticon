<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Enumerations\ActionReportPeriod;
use Akeeba\Panopticon\Task\ActionSummaryEmail;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use DateTime;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Reporting period of the Site Action Summary email.
 *
 * gh-1117: the Monthly period was computed in year 0026 instead of 2026, so the email never listed any entries.
 *
 * @since  2.6.0
 */
class ActionSummaryEmailTest extends AbstractUnitTestCase
{
	public static function provideRanges(): array
	{
		return [
			'gh-1117: monthly, Berlin, 1 December' => [
				ActionReportPeriod::MONTHLY, 'Europe/Berlin', '2026-12-01 07:00:00',
				'2026-11-01 00:00:00', '2026-11-30 23:59:59',
			],
			'monthly, UTC, mid-month'                => [
				ActionReportPeriod::MONTHLY, 'UTC', '2026-07-15 12:00:00',
				'2026-06-01 00:00:00', '2026-06-30 23:59:59',
			],
			'monthly, across the new year'           => [
				ActionReportPeriod::MONTHLY, 'Europe/Berlin', '2027-01-01 00:30:00',
				'2026-12-01 00:00:00', '2026-12-31 23:59:59',
			],
			'monthly, February in a leap year'       => [
				ActionReportPeriod::MONTHLY, 'UTC', '2028-03-31 10:00:00',
				'2028-02-01 00:00:00', '2028-02-29 23:59:59',
			],
			'daily'                                  => [
				ActionReportPeriod::DAILY, 'Europe/Berlin', '2026-12-01 07:00:00',
				'2026-11-30 00:00:00', '2026-11-30 23:59:59',
			],
			'weekly, Sunday to Saturday'             => [
				ActionReportPeriod::WEEKLY, 'Europe/Berlin', '2026-12-01 07:00:00',
				'2026-11-22 00:00:00', '2026-11-28 23:59:59',
			],
		];
	}

	#[DataProvider('provideRanges')]
	public function testComputeDateTimeRange(
		ActionReportPeriod $period, string $timezone, string $now, string $expectedStart, string $expectedEnd
	): void
	{
		$tz       = new DateTimeZone($timezone);
		$nowDate  = new DateTime($now, $tz);
		$original = $nowDate->format('Y-m-d H:i:s.u');

		[$start, $end] = ActionSummaryEmail::computeDateTimeRange($period, $nowDate);

		$this->assertSame($expectedStart, $start->format('Y-m-d H:i:s'));
		$this->assertSame($expectedEnd, $end->format('Y-m-d H:i:s'));
		$this->assertSame($timezone, $start->getTimezone()->getName());
		$this->assertSame($original, $nowDate->format('Y-m-d H:i:s.u'), 'The input date must not be modified');
	}
}
