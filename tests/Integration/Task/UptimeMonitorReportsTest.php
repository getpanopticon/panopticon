<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Enumerations\ReportAction;

/**
 * A site going down, or coming back up, is recorded in its Site Reports.
 */
class UptimeMonitorReportsTest extends AbstractUptimeMonitorTestCase
{
	public function testSiteWhichGoesDownIsReported(): void
	{
		$siteId = $this->checkSite($this->htmlResponse('Internal Server Error', 500));

		$reports = $this->reportsOf($siteId);

		$this->assertCount(1, $reports);
		$this->assertSame(ReportAction::UPTIME_DOWN->value, $reports[0]['action']);
	}

	public function testSiteWhichComesBackUpIsReportedWithItsDowntime(): void
	{
		$siteId = $this->checkSite($this->htmlResponse('<html><body>OK</body></html>'), null, self::DOWN_SINCE);

		$reports = $this->reportsOf($siteId);

		$this->assertCount(1, $reports);
		$this->assertSame(ReportAction::UPTIME_UP->value, $reports[0]['action']);
		$this->assertSame(self::DOWN_SINCE, json_decode($reports[0]['context'], true)['start'] ?? null);
	}

	public function testSiteWhichStaysUpIsNotReported(): void
	{
		$siteId = $this->checkSite($this->htmlResponse('<html><body>OK</body></html>'));

		$this->assertSame([], $this->reportsOf($siteId));
	}

	/**
	 * @return  array<int, array{action: string, context: string}>
	 */
	private function reportsOf(int $siteId): array
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select($db->quoteName(['action', 'context']))
			->from($db->quoteName('#__reports'))
			->where($db->quoteName('site_id') . ' = ' . (int) $siteId)
			->order($db->quoteName('id'));

		return $db->setQuery($query)->loadAssocList() ?: [];
	}
}
