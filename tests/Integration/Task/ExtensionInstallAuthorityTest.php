<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Task\ExtensionInstall;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Awf\Registry\Registry;

/**
 * The extensioninstall task must re-check, per site, that the initiating user may install there (gh-1089).
 * Task parameters are stored data; whoever wrote them must not be able to reach sites they have no rights on.
 */
class ExtensionInstallAuthorityTest extends AbstractIntegrationTestCase
{
	use AccessFixtures;

	private const DENIED = 'The initiating user is not allowed to install extensions on this site.';

	private int $groupId;

	private int $adminId;

	private int $superId;

	private int $ownSiteId;

	private int $otherSiteId;

	protected function setUp(): void
	{
		parent::setUp();

		$this->groupId = $this->makeGroup(SiteRole::MANAGER);

		$super         = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->superId = (int) $super->getId();
		$this->adminId = (int) $this->createUser(['parameters' => ['usergroups' => [$this->groupId]]])->getId();

		$this->ownSiteId   = $this->makeSite([$this->groupId]);
		$this->otherSiteId = $this->makeSite([]);
	}

	private function makeSite(array $groups): int
	{
		$manager  = $this->container->userManager;
		$property = (new \ReflectionObject($manager))->getProperty('currentUser');
		$previous = $manager->getUser();
		$property->setValue($manager, $manager->getUser($this->superId));

		try
		{
			$suffix = bin2hex(random_bytes(3));

			/** @var Site $site */
			$site = $this->container->mvcFactory->makeTempModel('Site');
			$site->save(
				[
					'name'    => 'Site ' . $suffix,
					'url'     => 'https://test-' . $suffix . '.example/',
					'enabled' => 1,
					'config'  => json_encode(['config' => ['groups' => $groups]]),
				]
			);

			return (int) $site->getId();
		}
		finally
		{
			$property->setValue($manager, $previous);
		}
	}

	/**
	 * Run the task once for the given site and return the recorded result for it.
	 */
	private function runFor(int $siteId, int $initiatingUser): array
	{
		$task         = new \stdClass();
		$task->params = new Registry(['sites' => [$siteId], 'initiating_user' => $initiatingUser]);
		$storage      = new Registry();

		(new ExtensionInstall($this->container))($task, $storage);

		$this->assertSame(1, (int) $storage->get('currentIndex'), 'The site must be marked as processed.');

		return (array) $storage->get('results')[$siteId];
	}

	/**
	 * Only packages in the upload folder may be sent to a site or cleaned up, whoever created the task.
	 */
	public function testFileOutsideTheUploadFolderIsNeitherSentNorDeleted(): void
	{
		$uploads = APATH_CACHE . '/extension_install';
		is_dir($uploads) || mkdir($uploads, 0755, true);

		$outside = APATH_CACHE . '/not-a-package-' . bin2hex(random_bytes(4)) . '.txt';
		file_put_contents($outside, 'secret');

		try
		{
			foreach ([$outside, $uploads . '/../' . basename($outside)] as $path)
			{
				$task         = new \stdClass();
				$task->params = new Registry(['sites' => [$this->ownSiteId], 'file' => $path]);
				$storage      = new Registry();

				(new ExtensionInstall($this->container))($task, $storage);

				$this->assertSame(
					'No URL or file path provided.', ((array) $storage->get('results')[$this->ownSiteId])['message']
				);

				// The second run finds no more sites, and cleans up
				(new ExtensionInstall($this->container))($task, $storage);

				$this->assertFileExists($outside);
			}
		}
		finally
		{
			@unlink($outside);
		}
	}

	public function testUploadedPackageIsCleanedUp(): void
	{
		$uploads = APATH_CACHE . '/extension_install';
		is_dir($uploads) || mkdir($uploads, 0755, true);

		$package = $uploads . '/package-' . bin2hex(random_bytes(4)) . '.zip';
		file_put_contents($package, 'zip');

		$task         = new \stdClass();
		$task->params = new Registry(['sites' => [$this->ownSiteId], 'file' => $package]);
		$storage      = new Registry(['currentIndex' => 1]);

		(new ExtensionInstall($this->container))($task, $storage);

		$this->assertFileDoesNotExist($package);
	}

	public function testSiteTheInitiatingUserCannotManageIsRefused(): void
	{
		$result = $this->runFor($this->otherSiteId, $this->adminId);

		$this->assertSame('failed', $result['status']);
		$this->assertSame(self::DENIED, $result['message']);
	}

	/**
	 * A Viewer of the site, however the site reaches them, is refused: installing needs Manager access.
	 */
	public function testViewerIsRefusedAndSelfServeOwnerIsNot(): void
	{
		$viewerGroup = $this->makeGroup(SiteRole::VIEWER);
		$viewerId    = (int) $this->makeAccessUser('plain', [$viewerGroup])->getId();
		$siteId      = $this->makeSite([$viewerGroup]);

		$allSitesViewer = (int) $this->makeAccessUser('plain', [$this->makeGroup(SiteRole::VIEWER, true)])->getId();
		$ownerId        = (int) $this->makeAccessUser('selfserve')->getId();
		$ownedSiteId    = (int) $this->makeAccessSite($ownerId)->getId();

		$this->assertSame(self::DENIED, $this->runFor($siteId, $viewerId)['message']);
		$this->assertSame(self::DENIED, $this->runFor($siteId, $allSitesViewer)['message']);
		$this->assertNotSame(self::DENIED, $this->runFor($ownedSiteId, $ownerId)['message']);
	}

	public function testNonExistentInitiatingUserIsRefused(): void
	{
		$result = $this->runFor($this->ownSiteId, 987654321);

		$this->assertSame(self::DENIED, $result['message']);
	}

	public function testSiteTheInitiatingUserManagesIsNotRefused(): void
	{
		$result = $this->runFor($this->ownSiteId, $this->adminId);

		$this->assertNotSame(self::DENIED, $result['message']);
	}

	public function testSuperUserIsNotRefused(): void
	{
		$result = $this->runFor($this->otherSiteId, $this->superId);

		$this->assertNotSame(self::DENIED, $result['message']);
	}

	public function testSystemTaskWithoutInitiatingUserIsNotRefused(): void
	{
		$result = $this->runFor($this->otherSiteId, 0);

		$this->assertNotSame(self::DENIED, $result['message']);
	}
}
