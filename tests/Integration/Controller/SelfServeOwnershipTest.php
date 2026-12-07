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
use Akeeba\Panopticon\Controller\Corechecksums;
use Akeeba\Panopticon\Controller\Scannertasks;
use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Controller\Updatesummarytasks;
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Awf\User\User;

/**
 * Self-serve means: I hold the flag AND I am the user who created the site. Holding the flag must not open anyone
 * else's site; owning the site without the flag opens nothing.
 */
class SelfServeOwnershipTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	private User $owner;

	private User $other;

	private int $siteId;

	protected function setUp(): void
	{
		parent::setUp();

		$this->owner  = $this->makeAccessUser('selfserve');
		$this->other  = $this->makeAccessUser('selfserve');
		$this->siteId = (int) $this->makeAccessSite((int) $this->owner->getId())->getId();
	}

	public function testOwnershipWithoutTheFlagGivesNothing(): void
	{
		$plain     = $this->makeAccessUser('plain');
		$plainSite = $this->makeAccessSite((int) $plain->getId());

		$this->assertFalse($plain->canManageSite($plainSite), 'Owner without the flag');
		$this->assertFalse($plain->canViewSite($plainSite), 'Owner without the flag, view');
		$this->assertTrue($this->owner->canManageSite($this->siteId), 'Owner with the flag');
		$this->assertFalse($this->other->canManageSite($this->siteId), 'Someone else with the flag');
	}

	public function testSiteCanBeEditedByItsOwnerOnly(): void
	{
		$this->assertTrue($this->site()->canEdit($this->owner));
		$this->assertFalse($this->site()->canEdit($this->other));
	}

	public static function taskControllerProvider(): array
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
	 * @dataProvider taskControllerProvider
	 */
	public function testScheduledTasksOfAnothersSiteAreOutOfReach(string $controller, string $type): void
	{
		$taskId = $this->createTask($type);

		$this->loginAs((int) $this->other->getId());

		try
		{
			$this->removeTask($controller, $taskId);
			$this->fail('Access must be denied');
		}
		catch (AccessDenied)
		{
			$this->assertRowCount('#__tasks', $taskId, 1);
		}
	}

	/**
	 * @dataProvider taskControllerProvider
	 */
	public function testOwnersManageTheScheduledTasksOfTheirSite(string $controller, string $type): void
	{
		$taskId = $this->createTask($type);

		$this->loginAs((int) $this->owner->getId());
		$this->removeTask($controller, $taskId);

		$this->assertRowCount('#__tasks', $taskId, 0);
	}

	public function testCoreChecksumsOfAnothersSiteAreOutOfReach(): void
	{
		$this->loginAs((int) $this->other->getId());
		$this->expectException(AccessDenied::class);

		ob_start();

		try
		{
			$this->dispatch(Corechecksums::class, 'browse', ['view' => 'corechecksums', 'site_id' => $this->siteId]);
		}
		finally
		{
			ob_end_clean();
		}
	}

	public function testSelfServeAllowsCreatingASiteAndPlainUsersCannot(): void
	{
		$method = new \ReflectionMethod(Sites::class, 'canAddEditOrSave');
		$method->setAccessible(true);
		$newSite = $this->container->mvcFactory->makeTempModel('Site');

		$this->loginAs((int) $this->owner->getId());
		$this->assertTrue($method->invoke(new Sites($this->container), $newSite, true));

		$this->loginAs((int) $this->makeAccessUser('plain')->getId());
		$this->assertFalse($method->invoke(new Sites($this->container), $newSite, true));
	}

	public function testSiteEditFormIsForTheOwnerOnly(): void
	{
		$method = new \ReflectionMethod(Sites::class, 'canAddEditOrSave');
		$method->setAccessible(true);

		$this->loginAs((int) $this->owner->getId());
		$this->assertTrue($method->invoke(new Sites($this->container), $this->site()), 'Owner');

		$this->loginAs((int) $this->other->getId());
		$this->assertFalse($method->invoke(new Sites($this->container), $this->site()), 'Someone else');
	}

	/**
	 * Cancelling changes nothing; it must not require owning the site.
	 */
	public function testSuperuserCanCancelEditingAnothersSite(): void
	{
		$user = $this->makeAccessUser('super');
		$this->loginAs((int) $user->getId());

		$this->runAclCheck(Sites::class, 'cancel', ['view' => 'sites', 'id' => $this->siteId]);

		$this->addToAssertionCount(1);
	}

	/**
	 * Cancelling releases the edit lock; only someone who can edit the site may do that.
	 */
	public function testCancelDoesNotUnlockAnothersSite(): void
	{
		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName('#__sites'))
				->set($db->quoteName('locked_by') . ' = ' . (int) $this->owner->getId())
				->where($db->quoteName('id') . ' = ' . $this->siteId)
		)->execute();

		$this->loginAs((int) $this->other->getId());

		try
		{
			$this->dispatch(Sites::class, 'cancel', ['view' => 'sites', 'id' => $this->siteId]);
		}
		catch (AccessDenied)
		{
		}

		$this->assertSame((int) $this->owner->getId(), (int) $this->site()->locked_by);
	}

	private function site(): Site
	{
		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->findOrFail($this->siteId);

		return $site;
	}

	private function removeTask(string $controller, int $taskId): void
	{
		$view = strtolower(substr(strrchr($controller, '\\'), 1));

		$this->dispatch($controller, 'remove', ['view' => $view, 'site_id' => $this->siteId, 'id' => $taskId]);
	}

	private function createTask(string $type): int
	{
		$db   = $this->container->db;
		$task = (object) [
			'site_id'         => $this->siteId,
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
