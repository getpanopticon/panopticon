<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every row of AccessMatrix, asserted through the policy and through the User wrappers.
 */
class AccessPolicyMatrixTest extends AbstractIntegrationTestCase
{
	use AccessFixtures;

	public static function matrixProvider(): array
	{
		return AccessMatrix::rows();
	}

	public function testTheMatrixHasEveryCombination(): void
	{
		$this->assertCount(73, AccessMatrix::ROWS);
		$this->assertCount(73, AccessMatrix::rows(), 'Two rows have the same name');
	}

	#[DataProvider('matrixProvider')]
	public function testRow(string $kind, string $ownership, string $attached, string $allSites, array $expected): void
	{
		$fixture = $this->setUpMatrixRow(
			['kind' => $kind, 'ownership' => $ownership, 'attached' => $attached, 'allsites' => $allSites]
		);
		$user    = $fixture['user'];
		$site    = $fixture['site'];
		$policy  = $this->container->accessPolicy;
		$row     = sprintf('[%s, %s site, attached group: %s, all-sites group: %s]', $kind, $ownership, $attached, $allSites);

		$actual = [
			'view'    => [$policy->canView($user, $site), $user->canViewSite($site), $user->canViewSite((int) $site->getId())],
			'reload'  => [$policy->canReload($user, $site), $user->canViewSite($site)],
			'manage'  => [$policy->canManage($user, $site), $user->canManageSite($site), $user->canManageSite((int) $site->getId())],
			'delete'  => [$policy->canDelete($user, $site), $user->canManageSite($site)],
			'publish' => [$policy->canPublish($user, $site), $user->canPublishSite($site), $user->canPublishSite((int) $site->getId())],
			'addsite' => [$policy->canAddSites($user), $user->canAddSites()],
			'assign'  => [$policy->canChangeGroupsOrOwner($user), $user->canChangeSiteGroupsOrOwner()],
			'admin'   => [$policy->canAdminister($user)],
		];

		$this->assertSame(array_keys($expected), array_keys($actual));

		foreach ($expected as $action => $allowed)
		{
			foreach ($actual[$action] as $i => $answer)
			{
				$this->assertSame($allowed, $answer, sprintf('%s action "%s" (check #%d) should be %s', $row, $action, $i, $allowed ? 'allowed' : 'denied'));
			}
		}
	}

	public function testUnknownSiteIdIsDeniedToEveryone(): void
	{
		$super  = $this->makeAccessUser('super');
		$policy = $this->container->accessPolicy;

		$this->assertFalse($policy->canView($super, 999999999));
		$this->assertFalse($policy->canManage($super, 999999999));
		$this->assertFalse($policy->canPublish($super, 999999999));
	}

	public function testManagerGroupsGrantManageAnySiteAndNoneGroupsDoNot(): void
	{
		$policy = $this->container->accessPolicy;

		$manager = $this->makeAccessUser('plain', [$this->makeGroup('manager')]);
		$viewer  = $this->makeAccessUser('plain', [$this->makeGroup('viewer')]);
		$none    = $this->makeAccessUser('plain', [$this->makeGroup('none')]);
		$allMgr  = $this->makeAccessUser('plain', [$this->makeGroup('manager', true)]);
		$self    = $this->makeAccessUser('selfserve');

		$this->assertTrue($policy->canManageAnySite($manager) && $manager->canManageAnySite() && $manager->isInManagerGroup());
		$this->assertTrue($policy->canManageAnySite($allMgr) && $allMgr->isInManagerGroup());
		$this->assertTrue($self->canManageAnySite());
		$this->assertFalse($self->isInManagerGroup());
		$this->assertFalse($viewer->canManageAnySite());
		$this->assertFalse($viewer->isInManagerGroup());
		$this->assertFalse($none->canManageAnySite());
		$this->assertFalse($this->makeAccessUser('guest')->canManageAnySite());
	}

	public function testGroupIdsStoredAsStringsStillMatch(): void
	{
		$gid  = $this->makeGroup('manager');
		$user = $this->makeAccessUser('plain', [$gid]);
		$site = $this->makeAccessSite(null, [(string) $gid]);

		$this->assertTrue($user->canManageSite($site));
		$this->assertTrue($user->canPublishSite($site));
	}

	public function testUserGroupIdsStoredAsStringsStillMatch(): void
	{
		$gid  = $this->makeGroup('viewer');
		$user = $this->makeAccessUser('plain', [(string) $gid]);
		$site = $this->makeAccessSite(null, [$gid]);

		$this->assertTrue($user->canViewSite($site));
		$this->assertFalse($user->canManageSite($site));
	}
}
