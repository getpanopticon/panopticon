<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Model\Groups;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;

/**
 * The role, all-sites and site-emails settings of a group, and the self-serve flag of a user.
 */
class GroupsRoleTest extends AbstractIntegrationTestCase
{
	private function save(string $title, callable $setup): Groups
	{
		$group = new Groups($this->container);
		$group->bind(['title' => $title]);
		$setup($group);
		$group->save();

		$reloaded = new Groups($this->container);
		$reloaded->findOrFail($group->getId());

		return $reloaded;
	}

	public function testEveryRoleRoundTrips(): void
	{
		foreach (SiteRole::cases() as $role)
		{
			$group = $this->save('Role ' . $role->value, fn(Groups $g) => $g->setRole($role));

			$this->assertSame($role, $group->getRole());
			$this->assertSame($role->value, $group->role);
		}
	}

	public function testJunkRoleIsSavedAsNone(): void
	{
		$group = $this->save('Junk role', fn(Groups $g) => $g->setRole('god-mode'));

		$this->assertSame('none', $group->role);
		$this->assertSame(SiteRole::NONE, $group->getRole());
	}

	public function testMissingRoleIsSavedAsNone(): void
	{
		$group = $this->save('No role', fn(Groups $g) => null);

		$this->assertSame('none', $group->role);
	}

	public function testNullSiteEmailsBecomesTheRoleDefaultOnSave(): void
	{
		$manager = $this->save('Mgr', function (Groups $g) {
			$g->setRole(SiteRole::MANAGER);
			$g->setReceivesSiteEmails(null);
		});
		$viewer  = $this->save('Vwr', function (Groups $g) {
			$g->setRole(SiteRole::VIEWER);
			$g->setReceivesSiteEmails(null);
		});

		$this->assertEquals(1, $manager->site_emails);
		$this->assertEquals(0, $viewer->site_emails);
		$this->assertTrue($manager->receivesSiteEmails());
		$this->assertFalse($viewer->receivesSiteEmails());
	}

	public function testExplicitSiteEmailsIsKept(): void
	{
		$viewer = $this->save('Vwr yes', function (Groups $g) {
			$g->setRole(SiteRole::VIEWER);
			$g->setReceivesSiteEmails(true);
		});
		$manager = $this->save('Mgr no', function (Groups $g) {
			$g->setRole(SiteRole::MANAGER);
			$g->setReceivesSiteEmails(false);
		});

		$this->assertTrue($viewer->receivesSiteEmails());
		$this->assertFalse($manager->receivesSiteEmails());
	}

	public function testANoneGroupNeverReceivesSiteEmails(): void
	{
		$group = $this->save('None yes', function (Groups $g) {
			$g->setRole(SiteRole::NONE);
			$g->setReceivesSiteEmails(true);
		});

		$this->assertEquals(1, $group->site_emails);
		$this->assertFalse($group->receivesSiteEmails());
	}

	public function testAllSitesRoundTrips(): void
	{
		$on  = $this->save('All on', fn(Groups $g) => $g->setAppliesToAllSites(true));
		$off = $this->save('All off', fn(Groups $g) => $g->setAppliesToAllSites(false));

		$this->assertTrue($on->appliesToAllSites());
		$this->assertFalse($off->appliesToAllSites());
	}

	public function testSetPrivilegesSetsTheMatchingRole(): void
	{
		$cases = [
			[[], SiteRole::NONE],
			[['panopticon.view'], SiteRole::VIEWER],
			[['panopticon.view', 'panopticon.run'], SiteRole::MANAGER],
			[['panopticon.admin'], SiteRole::MANAGER],
		];

		foreach ($cases as $i => [$privileges, $expected])
		{
			$group = $this->save('Legacy ' . $i, fn(Groups $g) => $g->setPrivileges($privileges));

			$this->assertSame($expected, $group->getRole());
		}
	}

	public function testTheRoleColumnsExist(): void
	{
		$columns = array_keys($this->container->db->getTableColumns('#__groups', false));

		foreach (['role', 'all_sites', 'site_emails'] as $column)
		{
			$this->assertContains($column, $columns);
		}
	}

	public function testSelfServeFlagIsIndependentOfSuper(): void
	{
		$selfServe = $this->createUser(['parameters' => ['acl.panopticon.selfserve' => true]]);
		$super     = $this->createUser(['parameters' => ['acl.panopticon.super' => true]]);
		$plain     = $this->createUser();

		$this->assertTrue($selfServe->isSelfServe());
		$this->assertFalse($selfServe->isSuperUser());
		$this->assertTrue($super->isSuperUser());
		$this->assertFalse($super->isSelfServe());
		$this->assertFalse($plain->isSelfServe());
		$this->assertFalse($plain->isSuperUser());
	}

	public function testSelfServeFlagSurvivesSaveAndReload(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.selfserve' => true]]);

		$reloaded = $this->container->userManager->getUser($user->getId());

		$this->assertTrue($reloaded->isSelfServe());
		$this->assertFalse($reloaded->isSuperUser());
	}
}
