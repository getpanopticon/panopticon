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

/**
 * Who gets a site's notifications by default.
 *
 * The test database may hold users and all-sites groups from other tests, so every assertion looks only at the users
 * this test created, except the one which checks that everybody returned can really view the site.
 */
class AccessPolicyAudienceTest extends AbstractIntegrationTestCase
{
	use AccessFixtures;

	/**
	 * @param   int[]  $ids
	 * @param   int[]  $mine
	 *
	 * @return  int[]
	 */
	private function onlyMine(array $ids, array $mine): array
	{
		$result = array_values(array_intersect($ids, $mine));
		sort($result);

		return $result;
	}

	private function id(object $user): int
	{
		return (int) $user->getId();
	}

	public function testWhoIsInAndWhoIsNot(): void
	{
		$policy = $this->container->accessPolicy;

		$viewerDefault   = $this->makeGroup('viewer');
		$viewerEmails    = $this->makeGroup('viewer', false, true);
		$managerDefault  = $this->makeGroup('manager');
		$managerNoEmails = $this->makeGroup('manager', false, false);
		$noneWithEmails  = $this->makeGroup('none', false, true);
		$allViewerMails  = $this->makeGroup('viewer', true, true);
		$allManager      = $this->makeGroup('manager', true);
		$otherGroup      = $this->makeGroup('manager');

		$u = [
			'viewerDefault'   => $this->makeAccessUser('plain', [$viewerDefault]),
			'viewerEmails'    => $this->makeAccessUser('plain', [$viewerEmails]),
			'managerDefault'  => $this->makeAccessUser('plain', [$managerDefault]),
			'managerNoEmails' => $this->makeAccessUser('plain', [$managerNoEmails]),
			'noneWithEmails'  => $this->makeAccessUser('plain', [$noneWithEmails]),
			'allViewerMails'  => $this->makeAccessUser('plain', [$allViewerMails]),
			'allManager'      => $this->makeAccessUser('plain', [(string) $allManager]),
			'otherGroup'      => $this->makeAccessUser('plain', [$otherGroup]),
			'nobody'          => $this->makeAccessUser('plain'),
			'super'           => $this->makeAccessUser('super'),
			'plainOwner'      => $this->makeAccessUser('plain'),
			'selfserveOwner'  => $this->makeAccessUser('selfserve'),
		];
		$mine = array_map($this->id(...), $u);

		$attached = [$viewerDefault, $viewerEmails, $managerDefault, $managerNoEmails, $noneWithEmails];

		// A plain owner without the flag gets nothing
		$site = $this->makeAccessSite($this->id($u['plainOwner']), $attached);
		$ids  = $policy->siteAudienceUserIds($site, true);
		$in   = fn(string ...$names) => $this->onlyMine(array_map(fn($n) => $this->id($u[$n]), $names), $mine);

		$this->assertSame(
			$in('viewerEmails', 'managerDefault', 'allViewerMails', 'allManager', 'super'),
			$this->onlyMine($ids, $mine),
			'Manager groups by default, Viewer groups only with site_emails, a none group never, all-sites groups count, '
			. 'Superusers when asked, a plain owner never'
		);

		// Superusers only when asked
		$this->assertSame(
			$in('viewerEmails', 'managerDefault', 'allViewerMails', 'allManager'),
			$this->onlyMine($policy->siteAudienceUserIds($site, false), $mine)
		);

		// A Self-serve owner is in
		$site = $this->makeAccessSite($this->id($u['selfserveOwner']), $attached);
		$this->assertContains($this->id($u['selfserveOwner']), $policy->siteAudienceUserIds($site, false));

		// A site with no groups: only the all-sites groups, the owner and (if asked) Superusers
		$site = $this->makeAccessSite($this->id($u['selfserveOwner']));
		$this->assertSame(
			$in('allViewerMails', 'allManager', 'selfserveOwner'),
			$this->onlyMine($policy->siteAudienceUserIds($site, false), $mine)
		);

		// No site: Superusers only, when asked
		$this->assertSame($in('super'), $this->onlyMine($policy->siteAudienceUserIds(null, true), $mine));
		$this->assertSame([], $this->onlyMine($policy->siteAudienceUserIds(null, false), $mine));

		// Whoever is in can view the site
		$site = $this->makeAccessSite($this->id($u['selfserveOwner']), $attached);

		foreach ($policy->siteAudienceUserIds($site, true) as $userId)
		{
			$this->assertTrue(
				$policy->canView($this->container->userManager->getUser($userId), $site),
				'User ' . $userId . ' is in the audience but cannot view the site'
			);
		}
	}

	public function testAnOwnerWhoseFlagIsTheStringOneIsStillIn(): void
	{
		$policy = $this->container->accessPolicy;
		$owner  = $this->makeAccessUser('selfserve');
		$db     = $this->container->db;

		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__users') . ' SET ' . $db->quoteName('parameters') . ' = JSON_SET('
			. $db->quoteName('parameters') . ', ' . $db->quote('$.acl.panopticon.selfserve') . ', ' . $db->quote('1')
			. ') WHERE ' . $db->quoteName('id') . ' = ' . $this->id($owner)
		)->execute();

		$site   = $this->makeAccessSite($this->id($owner));
		$reload = $this->container->userManager->getUser($this->id($owner));

		$this->assertTrue($reload->isSelfServe());
		$this->assertTrue($policy->canManage($reload, $site));
		$this->assertContains($this->id($owner), $policy->siteAudienceUserIds($site, false));
	}

	public function testAnOwnerWithoutTheFlagIsNotIn(): void
	{
		$owner = $this->makeAccessUser('plain');
		$site  = $this->makeAccessSite($this->id($owner));

		$this->assertNotContains($this->id($owner), $this->container->accessPolicy->siteAudienceUserIds($site, true));
	}

	/**
	 * What isSuperUser() accepts in PHP, the SQL must accept too: JSON true, 1, the string "1" (user:config:set writes
	 * that one), and not 0, "0", false or a missing flag.
	 */
	public function testSuperusersInSqlMatchWhatIsSuperUserAcceptsInPhp(): void
	{
		$policy = $this->container->accessPolicy;
		$db     = $this->container->db;
		$users  = [];

		foreach (
			['one' => 1, 'string' => '1', 'true' => true, 'zero' => 0, 'zeroStr' => '0', 'false' => false] as $name => $value
		)
		{
			$user = $this->makeAccessUser('plain');
			$db->setQuery(
				'UPDATE ' . $db->quoteName('#__users') . ' SET ' . $db->quoteName('parameters') . ' = '
				. $db->quote(json_encode(['acl' => ['panopticon' => ['super' => $value]]]))
				. ' WHERE ' . $db->quoteName('id') . ' = ' . $this->id($user)
			)->execute();
			$users[$name] = $this->id($user);
		}

		$none = $this->id($this->makeAccessUser('plain'));
		$mine = array_merge(array_values($users), [$none]);
		$site = $this->makeAccessSite(null);

		foreach ([$policy->superuserIds(), $policy->siteAudienceUserIds($site, true)] as $ids)
		{
			$found = $this->onlyMine($ids, $mine);
			$this->assertSame($this->onlyMine([$users['one'], $users['string'], $users['true']], $mine), $found);
		}

		// What PHP says, for every one of them
		foreach ($users as $name => $id)
		{
			$php = $this->container->userManager->getUser($id)->isSuperUser();
			$this->assertSame(
				in_array($id, $policy->superuserIds(), true), $php, 'SQL and PHP agree for the flag stored as ' . $name
			);
		}
	}
}
