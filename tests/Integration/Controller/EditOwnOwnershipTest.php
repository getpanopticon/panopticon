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
use Awf\User\User;

/**
 * Edit Own means: I hold the privilege AND I am the user who created the site. Holding it must not open anyone else's
 * site.
 */
class EditOwnOwnershipTest extends AbstractControllerIntegrationTestCase
{
	private User $owner;

	private User $other;

	private int $siteId;

	protected function setUp(): void
	{
		parent::setUp();

		$this->owner  = $this->createUser(['parameters' => ['acl.panopticon.editown' => 1]]);
		$this->other  = $this->createUser(['parameters' => ['acl.panopticon.editown' => 1]]);
		$this->siteId = (int) $this->createSite(['created_by' => (int) $this->owner->getId()])->getId();
	}

	public function testEditOwnIsGrantedOnOwnSitesOnly(): void
	{
		$plain = $this->createUser();
		$super = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$plainSite = (int) $this->createSite(['created_by' => (int) $plain->getId()])->getId();

		$this->assertTrue($this->owner->authorise('panopticon.editown', $this->siteId), 'Owner');
		$this->assertTrue($this->owner->authorise('panopticon.editown', $this->site()), 'Owner, site object');
		$this->assertFalse($this->other->authorise('panopticon.editown', $this->siteId), 'Someone else');
		$this->assertFalse($this->other->authorise('panopticon.editown', $this->site()), 'Someone else, site object');
		$this->assertFalse($plain->authorise('panopticon.editown', $plainSite), 'Owner without the privilege');
		$this->assertTrue($super->authorise('panopticon.editown', $this->siteId), 'Super User');
	}

	/**
	 * The Groups page no longer offers Edit Own, but stored data may still grant it.
	 */
	public function testEditOwnFromAGroupIsGrantedOnOwnSitesOnly(): void
	{
		$group  = $this->createGroup(['panopticon.editown']);
		$owner  = $this->createUser(['parameters' => ['usergroups' => [$group]]]);
		$other  = $this->createUser(['parameters' => ['usergroups' => [$group]]]);
		$siteId = (int) $this->createSite(
			[
				'created_by' => (int) $owner->getId(),
				'config'     => json_encode(['config' => ['groups' => [$group]]]),
			]
		)->getId();

		$this->assertTrue($owner->authorise('panopticon.editown', $siteId), 'Owner');
		$this->assertFalse($other->authorise('panopticon.editown', $siteId), 'Someone else in the group');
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
	public function testEditOwnAloneDoesNotReachScheduledTasks(string $controller, string $type): void
	{
		$taskId = $this->createTask($type);

		$this->loginAs((int) $this->owner->getId());

		try
		{
			$this->removeTask($controller, $taskId);
			$this->fail('Access must be denied: scheduled tasks need the Execute privilege');
		}
		catch (AccessDenied)
		{
			$this->assertRowCount('#__tasks', $taskId, 1);
		}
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

	public function testAddOwnAndEditOwnStillAllowCreatingASite(): void
	{
		$user = $this->createUser(
			['parameters' => ['acl.panopticon.addown' => 1, 'acl.panopticon.editown' => 1]]
		);
		$this->loginAs((int) $user->getId());

		$method = new \ReflectionMethod(Sites::class, 'canAddEditOrSave');
		$method->setAccessible(true);
		$newSite = $this->container->mvcFactory->makeTempModel('Site');

		$this->assertTrue($method->invoke(new Sites($this->container), $newSite, true));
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
	public function testAdministratorCanCancelEditingAnothersSite(): void
	{
		$user = $this->createUser(
			[
				'parameters' => [
					'acl.panopticon.admin'   => 1,
					'acl.panopticon.view'    => 1,
					'acl.panopticon.addown'  => 1,
					'acl.panopticon.editown' => 1,
				],
			]
		);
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
}
