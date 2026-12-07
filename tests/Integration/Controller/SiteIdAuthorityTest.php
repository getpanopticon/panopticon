<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;

/**
 * Managing one site, through its group, must never carry over to another site named in the same request.
 */
class SiteIdAuthorityTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	private int $mine;

	private int $alsoMine;

	private int $theirs;

	protected function setUp(): void
	{
		parent::setUp();

		$group = $this->makeGroup(SiteRole::MANAGER);
		$me    = $this->makeAccessUser('plain', [$group]);

		$this->mine     = (int) $this->makeAccessSite(null, [$group])->getId();
		$this->alsoMine = (int) $this->makeAccessSite(null, [$group])->getId();
		$this->theirs   = (int) $this->makeAccessSite(null)->getId();

		$this->loginAs((int) $me->getId());
	}

	public static function foreignSiteProvider(): array
	{
		return [
			'mine in id, theirs in cid'   => [fn(int $mine, int $theirs) => ['id' => $mine, 'cid' => [$theirs]]],
			'theirs first in cid'         => [fn(int $mine, int $theirs) => ['cid' => [$theirs, $mine]]],
			'theirs last in cid'          => [fn(int $mine, int $theirs) => ['cid' => [$mine, $theirs]]],
			'theirs in id, mine in cid'   => [fn(int $mine, int $theirs) => ['id' => $theirs, 'cid' => [$mine]]],
			'theirs disguised as a string' => [fn(int $mine, int $theirs) => ['id' => $mine, 'cid' => [$theirs . 'x']]],
		];
	}

	/**
	 * @dataProvider foreignSiteProvider
	 */
	public function testAnotherSiteCannotBeSmuggledIn(\Closure $input): void
	{
		foreach (['remove', 'publish', 'unpublish'] as $task)
		{
			try
			{
				$this->runSites($task, $input($this->mine, $this->theirs));
				$this->fail("Access must be denied: $task");
			}
			catch (AccessDenied)
			{
				$this->addToAssertionCount(1);
			}
		}

		$this->assertRowCount('#__sites', $this->theirs, 1);
		$this->assertRowCount('#__sites', $this->mine, 1);
	}

	public function testManagerCanRemoveTheSelectedSitesTheyManage(): void
	{
		$this->runSites(
			'remove', ['id' => $this->mine, 'cid' => [(string) $this->mine, (string) $this->alsoMine]]
		);

		$this->assertRowCount('#__sites', $this->mine, 0);
		$this->assertRowCount('#__sites', $this->alsoMine, 0);
		$this->assertRowCount('#__sites', $this->theirs, 1);
	}

	public static function urlReadingTaskProvider(): array
	{
		return [
			'clear core update error'      => ['clearUpdateScheduleError', 'joomlaupdate'],
			'clear extension update error' => ['clearExtensionUpdatesScheduleError', 'extensionsupdate'],
		];
	}

	/**
	 * Several tasks read the site ID from the URL, whereas form data overrides it in the request as a whole.
	 *
	 * @dataProvider urlReadingTaskProvider
	 */
	public function testSiteInTheUrlIsAuthorisedToo(string $task, string $type): void
	{
		$theirTask = $this->createTask($this->theirs, $type);

		try
		{
			$this->runWithUrlId($task, $this->theirs, $this->mine);
			$this->fail('Access must be denied');
		}
		catch (AccessDenied)
		{
			$this->assertRowCount('#__tasks', $theirTask, 1);
		}
	}

	/**
	 * @dataProvider urlReadingTaskProvider
	 */
	public function testUrlTasksStillWorkOnMyOwnSite(string $task, string $type): void
	{
		$myTask = $this->createTask($this->mine, $type);

		$this->runWithUrlId($task, $this->mine, $this->mine);

		$this->assertRowCount('#__tasks', $myTask, 0);
	}

	private function runWithUrlId(string $task, int $urlId, int $requestId): void
	{
		$get  = $_GET;
		$_GET = ['id' => (string) $urlId];

		try
		{
			$this->runSites($task, ['id' => $requestId]);
		}
		finally
		{
			$_GET = $get;
		}
	}

	private function createTask(int $siteId, string $type): int
	{
		$db   = $this->container->db;
		$task = (object) [
			'site_id'         => $siteId,
			'type'            => $type,
			'params'          => '{}',
			'cron_expression' => '@daily',
			'enabled'         => 0,
			'last_exit_code'  => 0,
		];
		$db->insertObject('#__tasks', $task);

		return (int) $db->insertid();
	}

	private function runSites(string $task, array $input): void
	{
		$this->dispatch(Sites::class, $task, $input + ['view' => 'sites']);
	}
}
