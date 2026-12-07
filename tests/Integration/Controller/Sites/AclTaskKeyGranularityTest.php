<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Sites;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;

/**
 * Regression tests for the `sites` ACL map task keys. The keys were camelCase, but hasAccess()
 * lower-cases the incoming task before the lookup, so they never matched and every finer grant
 * silently collapsed to the '*' default. After lower-casing the keys, the intended per-task
 * granularity is restored:
 *   - the refresh tasks require only to view the site
 *   - the schedule / fix / clear tasks require to manage the site
 *   - the extension/plugin scheduling tasks (site identified by site_id, not id) pass the ACL for
 *     any logged-in user and are authorised in-controller instead.
 *
 * The site is the one in the request's `id`; the user's role on it comes from a group attached to it.
 *
 * @since  2.2.0
 */
class AclTaskKeyGranularityTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	/**
	 * @return  array{0: int, 1: int}  A site with a Viewer and a Manager group attached, and a user outside them
	 */
	private function fixture(string $role): array
	{
		$group = $this->makeGroup($role);
		$site  = $this->makeAccessSite(null, [$group]);
		$user  = $this->makeAccessUser('plain', [$group]);
		$this->loginAs((int) $user->getId());

		return [(int) $site->getId(), (int) $user->getId()];
	}

	public function testViewUserMayRefreshSiteInformation(): void
	{
		[$siteId] = $this->fixture(SiteRole::VIEWER->value);

		// Must NOT throw: refreshSiteInformation requires only to view the site once the key matches.
		$this->runAclCheck(Sites::class, 'refreshSiteInformation', ['id' => $siteId]);

		$this->addToAssertionCount(1);
	}

	public function testViewUserMayNotScheduleJoomlaUpdate(): void
	{
		[$siteId] = $this->fixture(SiteRole::VIEWER->value);

		// scheduleJoomlaUpdate requires managing the site; a read-only user must be denied.
		$this->expectException(AccessDenied::class);
		$this->runAclCheck(Sites::class, 'scheduleJoomlaUpdate', ['id' => $siteId]);
	}

	public function testManagerMayScheduleJoomlaUpdate(): void
	{
		[$siteId] = $this->fixture(SiteRole::MANAGER->value);

		$this->runAclCheck(Sites::class, 'scheduleJoomlaUpdate', ['id' => $siteId]);

		$this->addToAssertionCount(1);
	}

	public function testUnlistedTasksNeedManaging(): void
	{
		[$siteId] = $this->fixture(SiteRole::VIEWER->value);

		$this->expectException(AccessDenied::class);
		$this->runAclCheck(Sites::class, 'remove', ['id' => $siteId]);
	}

	public function testPrivilegelessUserIsDeniedRefresh(): void
	{
		$site   = $this->makeAccessSite(null);
		$nobody = $this->createUser();
		$this->loginAs((int) $nobody->getId());

		$this->expectException(AccessDenied::class);
		$this->runAclCheck(Sites::class, 'refreshSiteInformation', ['id' => (int) $site->getId()]);
	}

	public function testExtensionScheduleTaskPassesAclForAnyLoggedInUser(): void
	{
		// The ACL for scheduleExtensionUpdate is '*' (authority is enforced in-controller against the
		// real site_id), so a plain logged-in user passes the ACL gate.
		$nobody = $this->createUser();
		$this->loginAs((int) $nobody->getId());

		$this->runAclCheck(Sites::class, 'scheduleExtensionUpdate', ['id' => 1, 'site_id' => 1]);

		$this->addToAssertionCount(1);
	}
}
