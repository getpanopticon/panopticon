<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Api\V1\Tasks;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\V1\Task\Add;
use Akeeba\Panopticon\Controller\Api\V1\Task\Get;
use Akeeba\Panopticon\Controller\Api\V1\Task\GetList;
use Akeeba\Panopticon\Controller\Api\V1\Task\Modify;
use Akeeba\Panopticon\Library\Mcp\Tool\GetTask;
use Akeeba\Panopticon\Library\Mcp\Tool\ListTasks;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;

/**
 * A site's scheduled tasks need Manager access to the site through the API and MCP, as on the web pages.
 */
class ManageAccessTest extends AbstractApiIntegrationTestCase
{
	use AccessFixtures;

	/** A member of a Manager group of the site */
	private int $manager;

	/** A member of a Viewer group of the site */
	private int $viewer;

	/** The site's Self-serve owner */
	private int $owner;

	/** The site's owner, who lacks the Self-serve flag */
	private int $flaglessOwner;

	private int $siteId;

	protected function setUp(): void
	{
		parent::setUp();

		$managerGroup = $this->makeGroup(SiteRole::MANAGER);
		$viewerGroup  = $this->makeGroup(SiteRole::VIEWER);

		$this->manager = (int) $this->makeAccessUser('plain', [$managerGroup])->getId();
		$this->viewer  = (int) $this->makeAccessUser('plain', [$viewerGroup])->getId();
		$this->owner   = (int) $this->makeAccessUser('selfserve')->getId();
		$this->flaglessOwner = (int) $this->makeAccessUser('plain')->getId();

		$this->siteId = (int) $this->makeAccessSite($this->owner, [$managerGroup, $viewerGroup])->getId();
	}

	public function testManageIsNeededToAddAndChange(): void
	{
		foreach ([$this->manager, $this->owner] as $userId)
		{
			$response = $this->add($userId);
			$this->assertSame(201, $response['status']);

			$this->setJsonRequestBody(['enabled' => false]);
			$this->assertSame(
				200, $this->invokeHandler(Modify::class, ['id' => (int) $response['body']['data']['id']])['status']
			);
		}

		$taskId = (int) $this->add($this->manager)['body']['data']['id'];

		$this->assertSame(403, $this->add($this->viewer)['status']);
		$this->assertSame(403, $this->add($this->flaglessOwner)['status']);

		foreach ([$this->viewer, $this->flaglessOwner] as $userId)
		{
			$this->loginAs($userId);
			$this->setJsonRequestBody(['enabled' => false]);
			$this->assertSame(403, $this->invokeHandler(Modify::class, ['id' => $taskId])['status']);
		}
	}

	public function testManageIsNeededToRead(): void
	{
		$taskId = (int) $this->add($this->manager)['body']['data']['id'];
		$db     = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName('#__tasks'))
				->set($db->quoteName('storage') . ' = ' . $db->quote('{"update":{"password":"s3cret"}}'))
				->where($db->quoteName('id') . ' = ' . $taskId)
		)->execute();

		// Whoever may manage the site sees the internal state of its tasks (it may hold secrets); Superusers too
		$super = (int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId();

		foreach ([$this->manager, $this->owner, $super] as $userId)
		{
			$this->loginAs($userId);

			$response = $this->invokeHandler(Get::class, ['id' => $taskId]);
			$this->assertSame(200, $response['status']);
			$this->assertNotEmpty($response['body']['data']['storage']);

			$response = $this->invokeHandler(GetList::class, ['site_id' => $this->siteId]);
			$this->assertSame(200, $response['status']);
			$this->assertNotEmpty($response['body']['data'][0]['storage']);

			$this->assertNotEmpty((array) (new GetTask($this->container))($taskId)['storage']);
			$list = (new ListTasks($this->container))($this->siteId);
			$this->assertStringContainsString('akeebabackup', json_encode($list));
			$this->assertStringContainsString('s3cret', json_encode($list));
		}

		// Viewers, and owners without the Self-serve flag, see no task at all
		foreach ([$this->viewer, $this->flaglessOwner] as $userId)
		{
			$this->loginAs($userId);
			$this->assertSame(403, $this->invokeHandler(Get::class, ['id' => $taskId])['status']);
			$this->assertSame(403, $this->invokeHandler(GetList::class, ['site_id' => $this->siteId])['status']);

			try
			{
				(new GetTask($this->container))($taskId);
				$this->fail('GetTask must refuse');
			}
			catch (\RuntimeException)
			{
				$this->addToAssertionCount(1);
			}

			try
			{
				(new ListTasks($this->container))($this->siteId);
				$this->fail('ListTasks must refuse');
			}
			catch (\RuntimeException)
			{
				$this->addToAssertionCount(1);
			}
		}
	}

	/**
	 * Installing extensions takes Manager access to each listed site.
	 */
	public function testOwnersMayListTheirSiteForInstallation(): void
	{
		$this->assertSame(201, $this->add($this->owner, 'extensioninstall', ['sites' => [$this->siteId]])['status']);
		$this->assertSame(201, $this->add($this->manager, 'extensioninstall', ['sites' => [$this->siteId]])['status']);
	}

	private function add(int $userId, string $type = 'akeebabackup', array $params = []): array
	{
		$this->loginAs($userId);
		$this->setJsonRequestBody(
			['site_id' => $this->siteId, 'type' => $type, 'cron_expression' => '@daily', 'params' => $params]
		);

		return $this->invokeHandler(Add::class);
	}
}
