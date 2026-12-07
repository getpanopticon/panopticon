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
use Akeeba\Panopticon\Controller\Scannertasks;
use Akeeba\Panopticon\Controller\Updatesummarytasks;
use Akeeba\Panopticon\Exception\AccessDenied;

/**
 * The per-site scheduled task pages authorise a site. Every task named in the request must belong to that site, and be
 * of the type the page manages.
 */
class SiteTaskOwnershipTest extends AbstractControllerIntegrationTestCase
{
	private int $mySite;

	private int $theirSite;

	protected function setUp(): void
	{
		parent::setUp();

		// I may manage scheduled tasks on my site, so only the task IDs can be what gets refused
		$group = $this->createGroup(['panopticon.run']);
		$me    = $this->createUser(['parameters' => ['usergroups' => [$group]]]);

		$this->mySite    = (int) $this->createSite(
			['config' => json_encode(['config' => ['groups' => [$group]]])]
		)->getId();
		$this->theirSite = (int) $this->createSite()->getId();

		$this->loginAs((int) $me->getId());
	}

	public static function controllerProvider(): array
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
	 * @dataProvider controllerProvider
	 */
	public function testAnothersTaskIsOutOfReach(string $controller, string $type): void
	{
		$theirs = $this->createTask($this->theirSite, $type);

		foreach (['remove', 'publish', 'copy', 'edit', 'save'] as $task)
		{
			$this->assertDenied($controller, $task, ['id' => $theirs], "$task by id");
			$this->assertDenied($controller, $task, ['cid' => [$theirs]], "$task by cid");
		}

		$this->assertUntouched($theirs, $this->theirSite, $type);
		$this->assertSame(1, $this->countTasks($this->theirSite), 'Their site must not gain tasks');
	}

	/**
	 * @dataProvider controllerProvider
	 */
	public function testMyOwnTaskIsNoCoverForAnothers(string $controller, string $type): void
	{
		$mine   = $this->createTask($this->mySite, $type);
		$theirs = $this->createTask($this->theirSite, $type);

		$this->assertDenied($controller, 'remove', ['cid' => [$mine, $theirs]], 'Both in cid');
		$this->assertDenied($controller, 'save', ['cid' => [$mine], 'id' => $theirs], 'Mine in cid, theirs in id');
		$this->assertDenied($controller, 'remove', ['cid' => [$theirs . 'x']], 'Not a number');

		$this->assertUntouched($mine, $this->mySite, $type);
		$this->assertUntouched($theirs, $this->theirSite, $type);
	}

	/**
	 * @dataProvider controllerProvider
	 */
	public function testSystemTasksAndOtherTypesAreOutOfReach(string $controller, string $type): void
	{
		$system    = $this->createTask(null, 'sendmail');
		$otherType = $this->createTask($this->mySite, 'refreshsiteinfo');

		$this->assertDenied($controller, 'remove', ['id' => $system], 'System task');
		$this->assertDenied($controller, 'remove', ['id' => $otherType], 'Another type, even on my site');

		$this->assertUntouched($system, null, 'sendmail');
		$this->assertUntouched($otherType, $this->mySite, 'refreshsiteinfo');
	}

	/**
	 * @dataProvider controllerProvider
	 */
	public function testMyOwnTaskCanStillBeManaged(string $controller, string $type): void
	{
		$mine = $this->createTask($this->mySite, $type);

		$this->run_($controller, 'remove', ['cid' => [(string) $mine]]);

		$this->assertRowCount('#__tasks', $mine, 0);
	}

	private function assertDenied(string $controller, string $task, array $input, string $message): void
	{
		try
		{
			$this->run_($controller, $task, $input);
			$this->fail("Access must be denied: $message");
		}
		catch (AccessDenied)
		{
			$this->addToAssertionCount(1);
		}
	}

	private function run_(string $controller, string $task, array $input): void
	{
		$view = strtolower(substr(strrchr($controller, '\\'), 1));

		ob_start();

		try
		{
			$this->dispatch(
				$controller, $task,
				$input + ['view' => $view, 'site_id' => $this->mySite, 'cron' => ['minutes' => '5']]
			);
		}
		finally
		{
			ob_end_clean();
		}
	}

	private function assertUntouched(int $id, ?int $siteId, string $type): void
	{
		$db  = $this->container->db;
		$row = $db->setQuery(
			$db->getQuery(true)->select('*')->from($db->quoteName('#__tasks'))->where(
				$db->quoteName('id') . ' = ' . $id
			)
		)->loadObject();

		$this->assertNotNull($row, 'The task was deleted');
		$this->assertSame($siteId, $row->site_id === null ? null : (int) $row->site_id);
		$this->assertSame($type, $row->type);
		$this->assertSame(0, (int) $row->enabled);
		$this->assertSame('0 0 * * *', $row->cron_expression);
	}

	private function countTasks(int $siteId): int
	{
		$db = $this->container->db;

		return (int) $db->setQuery(
			$db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__tasks'))->where(
				$db->quoteName('site_id') . ' = ' . $siteId
			)
		)->loadResult();
	}

	private function createGroup(array $privileges): int
	{
		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->insert($db->quoteName('#__groups'))
				->columns([$db->quoteName('title'), $db->quoteName('privileges')])
				->values(
					$db->quote('Group ' . bin2hex(random_bytes(4))) . ', ' . $db->quote(json_encode($privileges))
				)
		)->execute();

		return (int) $db->insertid();
	}

	private function createTask(?int $siteId, string $type): int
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
}
