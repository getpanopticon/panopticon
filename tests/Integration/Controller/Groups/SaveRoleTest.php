<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Groups;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Groups;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Model\Groups as GroupsModel;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;

/**
 * Saving a group through the controller stores its role, whether it applies to all sites, and whether its members
 * receive site emails.
 */
class SaveRoleTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	private function save(array $input, int $id = 0): GroupsModel
	{
		$this->loginAs((int) $this->makeAccessUser('super')->getId());

		$controller = $this->dispatch(
			Groups::class, 'save',
			$input + ['view' => 'groups', 'id' => $id, 'title' => 'Role test ' . bin2hex(random_bytes(3))]
		);

		$saved = new GroupsModel($this->container);
		$saved->findOrFail($id ?: (int) $controller->getModel()->getId());

		return $saved;
	}

	public function testManagerOnAllSitesWithEmails(): void
	{
		$group = $this->save(['role' => 'manager', 'all_sites' => '1', 'site_emails' => '1']);

		$this->assertSame(SiteRole::MANAGER, $group->getRole());
		$this->assertTrue($group->appliesToAllSites());
		$this->assertTrue($group->receivesSiteEmails());
	}

	public function testViewerWithEmailsSwitchedOff(): void
	{
		$group = $this->save(['role' => 'viewer', 'site_emails' => '0']);

		$this->assertSame(SiteRole::VIEWER, $group->getRole());
		$this->assertFalse($group->appliesToAllSites());
		$this->assertFalse($group->receivesSiteEmails());
		$this->assertSame(0, (int) $group->site_emails);
	}

	public function testUntickedAllSitesIsOff(): void
	{
		$id = $this->makeGroup(SiteRole::VIEWER, true);

		$group = $this->save(['role' => 'viewer', 'site_emails' => '1'], $id);

		$this->assertFalse($group->appliesToAllSites());
	}

	public function testJunkRoleIsSavedAsNone(): void
	{
		foreach (['god', 'MANAGER; DROP TABLE x', '', 'admin'] as $junk)
		{
			$group = $this->save(['role' => $junk, 'all_sites' => '1', 'site_emails' => '1']);

			$this->assertSame(SiteRole::NONE, $group->getRole(), 'Role ' . $junk);
			$this->assertSame('none', $group->role);
			$this->assertFalse($group->receivesSiteEmails(), 'A group without access never gives site emails');
		}
	}

	public function testOldPrivilegesAreIgnored(): void
	{
		$group = $this->save(['role' => 'viewer', 'permissions' => array_fill_keys(\Akeeba\Panopticon\Library\Permissions\RemovedPrivileges::NAMES, 'on')]);

		$this->assertSame(SiteRole::VIEWER, $group->getRole());
		$this->assertSame([], \Akeeba\Panopticon\Model\Groups::normalisePrivileges($group->privileges));
	}

	public function testNewGroupWithoutTheEmailsSwitchFollowsTheRole(): void
	{
		// The form disables the switch for the role "No access", so it does not arrive at all
		$manager = $this->save(['role' => 'manager']);
		$this->assertTrue($manager->receivesSiteEmails(), 'The role default for Manager is on');

		$viewer = $this->save(['role' => 'viewer']);
		$this->assertFalse($viewer->receivesSiteEmails(), 'The role default for Viewer is off');
	}

	public function testExistingGroupWithoutTheEmailsSwitchKeepsItsSetting(): void
	{
		$id = $this->makeGroup(SiteRole::MANAGER, false, false);

		$group = $this->save(['role' => 'none'], $id);
		$this->assertSame(0, (int) $group->site_emails, 'The stored setting is kept');
	}
}
