<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Library\User\User;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The PHP checks and the SQL scoping must give the same answer for every user and every site.
 */
class AccessPolicySqlAgreementTest extends AbstractIntegrationTestCase
{
	use AccessFixtures;

	/**
	 * [user kind, memberships]. A membership is one of: viewer, manager, none (attached groups the site list uses),
	 * allviewer, allmanager, allnone (all-sites groups), other (a group no site is attached to), or `string` as a
	 * suffix on a membership to store the user's group ID as a string.
	 */
	public static function userProvider(): array
	{
		$mixes = [
			'no groups'                       => [],
			'viewer group'                    => ['viewer'],
			'manager group'                   => ['manager'],
			'none group'                      => ['none'],
			'viewer and manager groups'       => ['viewer', 'manager'],
			'all-sites viewer group'          => ['allviewer'],
			'all-sites manager group'         => ['allmanager'],
			'all-sites none group'            => ['allnone'],
			'viewer group, all-sites manager' => ['viewer', 'allmanager'],
			'none group, all-sites viewer'    => ['none', 'allviewer'],
			'group nobody attached'           => ['other'],
			'viewer group stored as string'   => ['viewer:string'],
			'manager group stored as string'  => ['manager:string'],
		];

		$cases = [];

		foreach (['plain', 'selfserve', 'selfserve-string-flag', 'super'] as $kind)
		{
			foreach ($mixes as $name => $mix)
			{
				$cases[$kind . ', ' . $name] = [$kind, $mix];
			}
		}

		$cases['guest'] = ['guest', []];

		return $cases;
	}

	#[DataProvider('userProvider')]
	public function testScopingAgreesWithTheChecks(string $kind, array $mix): void
	{
		$groups = [
			'viewer'  => $this->makeGroup('viewer'),
			'manager' => $this->makeGroup('manager'),
			'none'    => $this->makeGroup('none'),
			'other'   => $this->makeGroup('manager'),
		];
		$all    = [
			'allviewer'  => $this->makeGroup('viewer', true),
			'allmanager' => $this->makeGroup('manager', true),
			'allnone'    => $this->makeGroup('none', true),
		];

		$memberOf = [];

		foreach ($mix as $item)
		{
			[$name, $format] = array_pad(explode(':', $item), 2, 'int');
			$id          = $groups[$name] ?? $all[$name];
			$memberOf[]  = $format === 'string' ? (string) $id : $id;
		}

		$user = $this->makeAccessUser($kind === 'selfserve-string-flag' ? 'selfserve' : $kind, $memberOf);

		if ($kind === 'selfserve-string-flag')
		{
			$user = $this->storeSelfServeFlagAsString($user, $memberOf);
			$this->assertTrue($user->isSelfServe(), 'The string "1" flag must count as Self-serve in PHP');
		}

		$ownerId = $kind === 'guest' ? null : (int) $user->getId();

		// All the sites go in the same test, so the IDs below are enough to tell them apart from other tests' sites.
		$sites = [
			'owned by the user'                => $this->makeAccessSite($ownerId),
			'owned by someone else, no group'  => $this->makeAccessSite(null),
			'attached to the viewer group'     => $this->makeAccessSite(null, [$groups['viewer']]),
			'attached to the manager group'    => $this->makeAccessSite(null, [$groups['manager']]),
			'attached to the none group'       => $this->makeAccessSite(null, [$groups['none']]),
			'attached to a group nobody is in' => $this->makeAccessSite(null, [$groups['other']]),
			'viewer group, stored as string'   => $this->makeAccessSite(null, [(string) $groups['viewer']]),
			'manager group, stored as string'  => $this->makeAccessSite(null, [(string) $groups['manager']]),
			'owned, manager group attached'    => $this->makeAccessSite($ownerId, [$groups['manager']]),
			'viewer and none groups'           => $this->makeAccessSite(null, [$groups['none'], $groups['viewer']]),
		];

		$siteIds = array_map(fn($site) => (int) $site->getId(), $sites);

		foreach ([SiteRole::VIEWER, SiteRole::MANAGER] as $minimum)
		{
			$expected = [];

			foreach ($sites as $name => $site)
			{
				$allowed = $minimum === SiteRole::VIEWER ? $user->canViewSite($site) : $user->canManageSite($site);

				if ($allowed)
				{
					$expected[] = (int) $site->getId();
				}
			}

			sort($expected);

			$this->assertSame(
				$expected,
				$this->scopedIds($user, $minimum, $siteIds, ''),
				sprintf('%s, minimum %s: SQL and PHP disagree', $kind, $minimum->value)
			);
			$this->assertSame(
				$expected,
				$this->scopedIds($user, $minimum, $siteIds, 's'),
				sprintf('%s, minimum %s, with a table alias: SQL and PHP disagree', $kind, $minimum->value)
			);
		}
	}

	public function testNoWayToReachAnySiteGivesNoSitesNotAllSites(): void
	{
		$site = $this->makeAccessSite(null);
		$user = $this->makeAccessUser('plain');

		$this->assertSame([], $this->scopedIds($user, SiteRole::VIEWER, [(int) $site->getId()], ''));
		$this->assertSame([], $this->scopedIds($user, SiteRole::MANAGER, [(int) $site->getId()], ''));
		$this->assertSame([], $this->scopedIds($this->makeAccessUser('guest'), SiteRole::VIEWER, [(int) $site->getId()], ''));
	}

	public function testMinimumNoneIsNotUnrestricted(): void
	{
		$site = $this->makeAccessSite(null);
		$user = $this->makeAccessUser('plain');

		$this->assertSame([], $this->scopedIds($user, SiteRole::NONE, [(int) $site->getId()], ''));
	}

	/**
	 * Write the Self-serve flag as the string "1" (as `user:config:set` can) and reload the user.
	 */
	private function storeSelfServeFlagAsString(User $user, array $groupIds): User
	{
		$db = $this->container->db;
		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__users') . ' SET ' . $db->quoteName('parameters') . ' = JSON_SET('
			. $db->quoteName('parameters') . ', ' . $db->quote('$.acl.panopticon.selfserve') . ', ' . $db->quote('1')
			. ') WHERE ' . $db->quoteName('id') . ' = ' . (int) $user->getId()
		)->execute();

		$raw = $db->setQuery(
			'SELECT JSON_TYPE(JSON_EXTRACT(' . $db->quoteName('parameters') . ', ' . $db->quote('$.acl.panopticon.selfserve')
			. ')) FROM ' . $db->quoteName('#__users') . ' WHERE ' . $db->quoteName('id') . ' = ' . (int) $user->getId()
		)->loadResult();
		$this->assertSame('STRING', $raw, 'The test must really store a string');

		return $this->container->userManager->getUser((int) $user->getId());
	}

	/**
	 * @param   int[]  $siteIds  Only the test's own sites
	 *
	 * @return  int[]
	 */
	private function scopedIds(User $user, SiteRole $minimum, array $siteIds, string $alias): array
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select($db->quoteName(($alias === '' ? '' : $alias . '.') . 'id'))
			->from($db->quoteName('#__sites') . ($alias === '' ? '' : ' AS ' . $db->quoteName($alias)))
			->where($db->quoteName(($alias === '' ? '' : $alias . '.') . 'id') . ' IN(' . implode(',', array_map('intval', $siteIds)) . ')');

		$this->container->accessPolicy->scopeSites($query, $user, $minimum, $alias);

		$ids = array_map('intval', $db->setQuery($query)->loadColumn() ?: []);
		sort($ids);

		return $ids;
	}
}
