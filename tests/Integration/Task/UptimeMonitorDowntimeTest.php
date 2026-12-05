<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

/**
 * The start of a site's downtime is when it went down, not when it was last found down.
 */
class UptimeMonitorDowntimeTest extends AbstractUptimeMonitorTestCase
{
	public function testSiteWhichGoesDownRecordsWhenItWentDown(): void
	{
		$before = time();
		$siteId = $this->checkSite($this->htmlResponse('Internal Server Error', 500));
		$after  = time();

		$downSince = (int) $this->downSince($siteId);

		$this->assertGreaterThanOrEqual($before, $downSince);
		$this->assertLessThanOrEqual($after, $downSince);
	}

	public function testSiteWhichStaysDownKeepsWhenItWentDown(): void
	{
		$siteId = $this->checkSite($this->htmlResponse('Internal Server Error', 500), null, self::DOWN_SINCE);

		$this->assertSame(self::DOWN_SINCE, (int) $this->downSince($siteId));
	}

	public function testSiteWhichComesBackUpClearsTheDowntime(): void
	{
		$siteId = $this->checkSite($this->htmlResponse('<html><body>OK</body></html>'), null, self::DOWN_SINCE);

		$this->assertNull($this->downSince($siteId));
	}
}
