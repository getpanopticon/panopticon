<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Actionsummarytasks;
use Akeeba\Panopticon\Controller\Backuptasks;
use Akeeba\Panopticon\Controller\Checksumtasks;
use Akeeba\Panopticon\Controller\Coreupdates;
use Akeeba\Panopticon\Controller\Extupdates;
use Akeeba\Panopticon\Controller\Scannertasks;
use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Controller\Updatesummarytasks;
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\Queue\QueueInterface;
use Akeeba\Panopticon\Library\Queue\QueueItem;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\View\Sites\Html;

/**
 * Scheduling updates, taking backups, running scans and managing a site's scheduled tasks needs to manage the site:
 * to be a Superuser, a member of a Manager group of the site, or its Self-serve owner. Viewing it is not enough.
 */
class ManagePrivilegeTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	/** A member of the site's Manager group */
	private int $runner;

	/** A member of the site's Viewer group */
	private int $administrator;

	/** The site's Self-serve owner */
	private int $owner;

	/** A Self-serve user who does not own the site */
	private int $stranger;

	private int $runGroup;

	private int $adminGroup;

	protected function setUp(): void
	{
		parent::setUp();

		$this->runGroup      = $this->makeGroup(SiteRole::MANAGER);
		$this->adminGroup    = $this->makeGroup(SiteRole::VIEWER);
		$this->runner        = (int) $this->makeAccessUser('plain', [$this->runGroup])->getId();
		$this->administrator = (int) $this->makeAccessUser('plain', [$this->adminGroup])->getId();
		$this->owner         = (int) $this->makeAccessUser('selfserve')->getId();
		$this->stranger      = (int) $this->makeAccessUser('selfserve')->getId();
	}

	public static function siteTaskProvider(): array
	{
		$tasks = [
			'scheduleJoomlaUpdate', 'unscheduleJoomlaUpdate', 'scheduleWordPressUpdate', 'unscheduleWordPressUpdate',
			'clearUpdateScheduleError', 'clearExtensionUpdatesScheduleError', 'resetExtensionUpdate',
			'fixJoomlaCoreUpdateSite', 'akeebaBackupEnqueue', 'adminToolsEnqueue', 'coreChecksumsEnqueue',
		];

		return array_combine($tasks, array_map(fn($t) => [$t], $tasks));
	}

	/**
	 * @dataProvider siteTaskProvider
	 */
	public function testSiteActionsNeedManage(string $task): void
	{
		$siteId = $this->site();
		$input  = ['view' => 'sites', 'id' => $siteId];

		foreach ([$this->runner, $this->owner] as $userId)
		{
			$this->loginAs($userId);
			$this->runAclCheck(Sites::class, $task, $input);
		}

		foreach (['Viewer group' => $this->administrator, "Self-serve on others' sites" => $this->stranger] as $who => $userId)
		{
			$this->loginAs($userId);

			try
			{
				$this->runAclCheck(Sites::class, $task, $input);
				$this->fail("$who must not be enough");
			}
			catch (AccessDenied)
			{
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testSchedulingAnExtensionUpdateNeedsManage(): void
	{
		$siteId = $this->site();
		$method = new \ReflectionMethod(Sites::class, 'canScheduleUpdateForSite');
		$method->setAccessible(true);

		$cases = [[$this->runner, true], [$this->owner, true], [$this->administrator, false], [$this->stranger, false]];

		foreach ($cases as [$userId, $expected])
		{
			$this->loginAs($userId);
			$site = $this->container->mvcFactory->makeTempModel('Site');
			$site->findOrFail($siteId);

			$this->assertSame($expected, $method->invoke(new Sites($this->container), $site), "User $userId");
		}
	}

	public static function scheduleControllerProvider(): array
	{
		return [
			'Scheduled Action Summary' => [Actionsummarytasks::class, 'actionsummaryemail'],
			'Scheduled Update Summary' => [Updatesummarytasks::class, 'updatesummaryemail'],
			'Backup schedules'         => [Backuptasks::class, 'akeebabackup'],
			'File scanner schedules'   => [Scannertasks::class, 'filescanner'],
			'Core checksum schedules'  => [Checksumtasks::class, 'corechecksums'],
		];
	}

	/**
	 * @dataProvider scheduleControllerProvider
	 */
	public function testScheduledTaskPagesNeedExecute(string $controller, string $type): void
	{
		$siteId = $this->site();
		$taskId = $this->createTask($siteId, $type);
		$input  = [
			'view'    => strtolower(substr(strrchr($controller, '\\'), 1)),
			'site_id' => $siteId,
			'id'      => $taskId,
		];

		foreach ([$this->administrator, $this->stranger] as $userId)
		{
			$this->loginAs($userId);

			try
			{
				$this->dispatch($controller, 'remove', $input);
				$this->fail('Access must be denied');
			}
			catch (AccessDenied)
			{
				$this->assertRowCount('#__tasks', $taskId, 1);
			}
		}

		$this->loginAs($this->runner);
		$this->dispatch($controller, 'remove', $input);

		$this->assertRowCount('#__tasks', $taskId, 0);
	}

	public function testOwnersManageUpdatesAndSchedulesOfTheirSite(): void
	{
		$siteId = $this->site(['cmsType' => 'joomla']);
		$taskId = $this->createTask($siteId, 'akeebabackup');

		$this->loginAs($this->owner);
		$this->dispatch(Coreupdates::class, 'scheduledUpdates', ['view' => 'coreupdates', 'eid' => [$siteId]]);
		$this->dispatch(Backuptasks::class, 'remove', ['view' => 'backuptasks', 'site_id' => $siteId, 'id' => $taskId]);

		$this->assertSame(1, $this->countTasks($siteId, 'joomlaupdate'));
		$this->assertRowCount('#__tasks', $taskId, 0);
	}

	/**
	 * Self-serve owners may delete their own sites, but not publish or unpublish them. Viewers do neither.
	 */
	public function testOwnersCanDeleteTheirSiteButNotPublishIt(): void
	{
		$siteId = $this->site();

		$this->loginAs($this->owner);
		$this->runAclCheck(Sites::class, 'remove', ['view' => 'sites', 'id' => $siteId]);

		foreach (['publish', 'unpublish'] as $task)
		{
			try
			{
				$this->runAclCheck(Sites::class, $task, ['view' => 'sites', 'id' => $siteId]);
				$this->fail("An owner must not be able to $task their site");
			}
			catch (AccessDenied)
			{
				$this->addToAssertionCount(1);
			}
		}

		$this->loginAs($this->runner);
		$this->runAclCheck(Sites::class, 'publish', ['view' => 'sites', 'id' => $siteId]);

		$this->loginAs($this->administrator);
		$this->expectException(AccessDenied::class);
		$this->runAclCheck(Sites::class, 'remove', ['view' => 'sites', 'id' => $siteId]);
	}

	public static function cmsProvider(): array
	{
		return ['Joomla' => ['joomla', 'joomlaupdate'], 'WordPress' => ['wordpress', 'wordpressupdate']];
	}

	/**
	 * @dataProvider cmsProvider
	 */
	public function testCoreUpdatesPageNeedsManage(string $cmsType, string $taskType): void
	{
		$siteId = $this->site(['cmsType' => $cmsType]);
		$input  = ['view' => 'coreupdates', 'eid' => [$siteId]];

		foreach ([$this->administrator, $this->stranger] as $userId)
		{
			$this->loginAs($userId);
			$this->dispatch(Coreupdates::class, 'scheduledUpdates', $input);
		}

		$this->assertSame(0, $this->countTasks($siteId, $taskType));

		$this->loginAs($this->runner);
		$this->dispatch(Coreupdates::class, 'scheduledUpdates', $input);

		$this->assertSame(1, $this->countTasks($siteId, $taskType));
	}

	public function testCancellingCoreUpdatesNeedsManage(): void
	{
		$siteId = $this->site(['cmsType' => 'joomla']);
		$input  = ['view' => 'coreupdates', 'eid' => [$siteId]];

		$this->loginAs($this->runner);
		$this->dispatch(Coreupdates::class, 'scheduledUpdates', $input);

		$this->loginAs($this->administrator);
		$this->dispatch(Coreupdates::class, 'cancelUpdates', $input);
		$this->assertSame(1, $this->countTasks($siteId, 'joomlaupdate', true), 'Still scheduled');

		$this->loginAs($this->runner);
		$this->dispatch(Coreupdates::class, 'cancelUpdates', $input);
		$this->assertSame(0, $this->countTasks($siteId, 'joomlaupdate', true), 'Cancelled');
	}

	public function testExtensionUpdatesPageNeedsManage(): void
	{
		$siteId = $this->site(['cmsType' => 'joomla']);
		$input  = ['view' => 'extupdates', 'eid' => [$siteId . '_123']];
		$real   = $this->container->queueFactory;

		// The real queue commits, which would defeat the test's rollback
		unset($this->container['queueFactory']);
		$this->container['queueFactory'] = $this->makeInMemoryQueueFactory();

		try
		{
			foreach ([$this->administrator, $this->stranger] as $userId)
			{
				$this->loginAs($userId);
				$this->dispatch(Extupdates::class, 'update', $input);
			}

			$this->assertSame(0, $this->countTasks($siteId, 'extensionsupdate'));

			$this->loginAs($this->runner);
			$this->dispatch(Extupdates::class, 'update', $input);

			$this->assertSame(1, $this->countTasks($siteId, 'extensionsupdate'));

			$ownSite = $this->site(['cmsType' => 'joomla']);
			$this->loginAs($this->owner);
			$this->dispatch(Extupdates::class, 'update', ['view' => 'extupdates', 'eid' => [$ownSite . '_123']]);

			$this->assertSame(1, $this->countTasks($ownSite, 'extensionsupdate'), 'Owner');
		}
		finally
		{
			unset($this->container['queueFactory']);
			$this->container['queueFactory'] = $real;
		}
	}

	public function testButtonsAreShownToThoseWhoCanManage(): void
	{
		$siteId  = $this->site(
			[
				'cmsType' => 'joomla',
				'core'    => [
					'canUpgrade' => true,
					'current'    => ['version' => '5.0.0'],
					'latest'     => ['version' => '5.0.1'],
				],
			]
		);
		$markers = [
			'task=scheduleJoomlaUpdate', 'task=coreChecksumsEnqueue', 'view=checksumtasks', 'view=backuptasks',
			'akeebaBackupTakeButton',
		];

		$this->loginAs($this->runner);
		$html = $this->renderSiteSections($siteId);

		foreach ($markers as $marker)
		{
			$this->assertStringContainsString($marker, $html, 'Manager');
		}

		$this->loginAs($this->administrator);
		$html = $this->renderSiteSections($siteId);

		foreach ($markers as $marker)
		{
			$this->assertStringNotContainsString($marker, $html, 'Viewer only');
		}
	}

	/**
	 * Render the sections of the site page which offer actions, as if Akeeba Backup were connected.
	 */
	private function renderSiteSections(int $siteId): string
	{
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->findOrFail($siteId);

		$view = new Html($this->container);
		$view->setDefaultModel($site);

		set_error_handler(fn() => true, E_WARNING | E_NOTICE | E_DEPRECATED);

		try
		{
			$view->prepareSiteReadData();

			(new \ReflectionProperty($view, 'backupRecords'))->setValue($view, []);
			(new \ReflectionProperty($view, 'backupProfiles'))->setValue($view, []);

			return $view->loadAnyTemplate('Sites/item_joomlaupdate')
			       . $view->loadAnyTemplate('Sites/item_corechecksums')
			       . $view->loadAnyTemplate('Sites/item_backup');
		}
		finally
		{
			restore_error_handler();
		}
	}

	/**
	 * A site both groups are attached to, owned by the Self-serve user.
	 */
	private function site(array $config = []): int
	{
		return (int) $this->makeAccessSite($this->owner, [$this->runGroup, $this->adminGroup], $config)->getId();
	}

	private function createTask(int $siteId, string $type): int
	{
		$db   = $this->container->db;
		$task = (object) [
			'site_id'         => $siteId,
			'type'            => $type,
			'params'          => '{}',
			'cron_expression' => '0 0 * * *',
			'enabled'         => 0,
			'last_exit_code'  => 0,
		];
		$db->insertObject('#__tasks', $task);

		return (int) $db->insertid();
	}

	private function countTasks(int $siteId, string $type, bool $enabledOnly = false): int
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select('COUNT(*)')
			->from($db->quoteName('#__tasks'))
			->where($db->quoteName('site_id') . ' = ' . $siteId)
			->where($db->quoteName('type') . ' = ' . $db->quote($type));

		if ($enabledOnly)
		{
			$query->where($db->quoteName('enabled') . ' = 1');
		}

		return (int) $db->setQuery($query)->loadResult();
	}

	private function makeInMemoryQueueFactory(): object
	{
		return new class {
			public function makeQueue(string $queueIdentifier): QueueInterface
			{
				return new class implements QueueInterface {
					private array $items = [];

					public function push(QueueItem $item, \DateTime|int|string|null $time = null): void
					{
						$this->items[] = $item;
					}

					public function pop(): ?QueueItem
					{
						return array_shift($this->items);
					}

					public function clear(array $conditions = []): void
					{
						$this->items = [];
					}

					public function countByCondition(array $conditions = []): int
					{
						return count($this->items);
					}

					public function count(): int
					{
						return count($this->items);
					}
				};
			}
		};
	}
}
