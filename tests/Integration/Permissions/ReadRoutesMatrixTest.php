<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Reports as ReportsController;
use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\Enumerations\ReportAction;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Model\Extensioninstall;
use Akeeba\Panopticon\Model\Main;
use Akeeba\Panopticon\Model\Reports;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Input\Input;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The read routes (site lists, the site page, Site Reports) for every row of the access matrix: all of them follow
 * the `view` column; the Extension Installation site list follows `manage`.
 */
class ReadRoutesMatrixTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	public static function matrixProvider(): array
	{
		return AccessMatrix::rows();
	}

	/**
	 * @return  int[]  The IDs of the sites the Sites list shows the current user
	 */
	private function listedSiteIds(): array
	{
		$model = $this->container->mvcFactory->makeTempModel('Site');
		$model->setIgnoreRequest(true);

		return array_map(fn($item) => (int) $item->getId(), $model->get(true)->all());
	}

	private function runReadGate(int $siteId): bool
	{
		$originalInput = $this->container->input;
		$newInput      = new Input(['view' => 'site', 'task' => 'read', 'id' => $siteId]);

		unset($this->container['input']);
		$this->container['input'] = fn() => $newInput;

		try
		{
			$controller = new Sites($this->container);
			$method     = new \ReflectionMethod($controller, 'onBeforeRead');

			return (bool) $method->invoke($controller);
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $originalInput;
		}
	}

	private function insertReport(int $siteId): int
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->insert($db->quoteName('#__reports'))
			->columns($db->quoteName(['site_id', 'created_on', 'created_by', 'action', 'context']))
			->values(
				implode(
					', ',
					[
						$siteId,
						$db->quote($this->container->dateFactory('now', 'UTC')->toSql()),
						0,
						$db->quote(ReportAction::BACKUP->value),
						$db->quote('{}'),
					]
				)
			);

		$db->setQuery($query)->execute();

		return (int) $db->insertid();
	}

	/**
	 * @return  int[]  The IDs of the reports the Reports list shows the current user
	 */
	private function listedReportIds(): array
	{
		$model = new Reports($this->container);
		$model->setIgnoreRequest(true);

		return array_map(fn($item) => (int) $item->getId(), $model->getItemsArray(0, 0));
	}

	#[DataProvider('matrixProvider')]
	public function testRow(string $kind, string $ownership, string $attached, string $allSites, array $expected): void
	{
		$fixture = $this->setUpMatrixRow(
			['kind' => $kind, 'ownership' => $ownership, 'attached' => $attached, 'allsites' => $allSites]
		);
		$site     = $fixture['site'];
		$siteId   = (int) $site->getId();
		$reportId = $this->insertReport($siteId);
		$row      = sprintf('[%s, %s site, attached: %s, all-sites: %s]', $kind, $ownership, $attached, $allSites);
		$view     = $expected['view'];
		$manage   = $expected['manage'];

		// The Sites list
		$this->assertSame($view, in_array($siteId, $this->listedSiteIds(), true), $row . ' Sites list');

		// The site's page
		try
		{
			$opened = $this->runReadGate($siteId);
		}
		catch (AccessDenied)
		{
			$opened = false;
		}

		$this->assertSame($view, $opened, $row . ' site page');

		// The Reports list
		$this->assertSame($view, in_array($reportId, $this->listedReportIds(), true), $row . ' Reports list');

		// The site selector of the overview pages
		$this->assertSame(
			$view,
			array_key_exists($siteId, (new Main($this->container))->getSiteNamesForSelect(true)),
			$row . ' site selector'
		);
	}

	public function testReportWithoutSiteIsListedForSuperusersOnly(): void
	{
		// The foreign key forbids a report without a site; relax it for this one row, as the policy must not rely on it
		$db = $this->container->db;
		$db->setQuery('SET FOREIGN_KEY_CHECKS = 0')->execute();

		try
		{
			$reportId = $this->insertReport(0);
		}
		finally
		{
			$db->setQuery('SET FOREIGN_KEY_CHECKS = 1')->execute();
		}

		foreach (['super' => true, 'plain' => false, 'selfserve' => false, 'guest' => false] as $kind => $visible)
		{
			$groupIds = $kind === 'plain' ? [$this->makeGroup(SiteRole::VIEWER, true)] : [];
			$user     = $this->makeAccessUser($kind, $groupIds);
			$this->accessLoginAs((int) $user->getId());

			$this->assertSame($visible, in_array($reportId, $this->listedReportIds(), true), $kind);
		}
	}

	public function testReportsOfSitesTheUserCannotViewAreHidden(): void
	{
		$group    = $this->makeGroup(SiteRole::VIEWER);
		$mine     = $this->makeAccessSite(null, [$group]);
		$theirs   = $this->makeAccessSite(null);
		$user     = $this->makeAccessUser('plain', [$group]);
		$myReport = $this->insertReport((int) $mine->getId());
		$other    = $this->insertReport((int) $theirs->getId());
		$this->accessLoginAs((int) $user->getId());

		$ids = $this->listedReportIds();

		$this->assertContains($myReport, $ids);
		$this->assertNotContains($other, $ids);
	}

	public function testReportsBrowserOpensForEveryoneButOtherTasksStaySuperuserOnly(): void
	{
		$user = $this->makeAccessUser('plain');
		$this->accessLoginAs((int) $user->getId());

		$controller = new ReportsController($this->container);
		$method     = new \ReflectionMethod($controller, 'hasAccess');

		foreach (['default', 'browse', 'main'] as $task)
		{
			$this->assertTrue($method->invoke($controller, $task, 'reports'), $task);
		}

		$this->assertFalse($method->invoke($controller, 'test', 'reports'));

		$this->accessLoginAs((int) $this->makeAccessUser('super')->getId());
		$this->assertTrue($method->invoke($controller, 'test', 'reports'));

		$this->accessLoginAs(0);
		$this->assertFalse($method->invoke($controller, 'browse', 'reports'));
	}

	#[DataProvider('matrixProvider')]
	public function testExtensionInstallListFollowsManage(
		string $kind, string $ownership, string $attached, string $allSites, array $expected
	): void
	{
		$fixture = $this->setUpMatrixRow(
			['kind' => $kind, 'ownership' => $ownership, 'attached' => $attached, 'allsites' => $allSites]
		);
		$marker = 'AccessExt' . bin2hex(random_bytes(4));

		// Give the row's site an extension carrying a unique name, then see whether the install page offers it
		$site = $fixture['site'];
		$db     = $this->container->db;
		$config = json_decode((string) $db->setQuery(
			$db->getQuery(true)->select($db->quoteName('config'))->from($db->quoteName('#__sites'))
				->where($db->quoteName('id') . ' = ' . (int) $site->getId())
		)->loadResult(), true) ?: [];

		$config['extensions']['list'] = ['1' => ['name' => $marker, 'author' => 'x', 'authorUrl' => 'y']];

		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName('#__sites'))
				->set($db->quoteName('config') . ' = ' . $db->quote(json_encode($config)))
				->where($db->quoteName('id') . ' = ' . (int) $site->getId())
		)->execute();

		$model = new Extensioninstall($this->container);

		$this->assertSame(
			$expected['manage'],
			in_array($marker, $model->getExtensionNames(), true),
			sprintf('[%s, %s, %s, %s] extension install list', $kind, $ownership, $attached, $allSites)
		);
	}
}
