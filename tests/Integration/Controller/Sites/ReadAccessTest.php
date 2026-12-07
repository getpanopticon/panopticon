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
use Awf\Input\Input;

/**
 * The `read` task of the Sites controller opens a site's overview page. Its ACL entry is `*`, so the per-site
 * check lives in Sites::onBeforeRead(). Any logged-in user used to be able to open any site.
 */
class ReadAccessTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	/**
	 * Run only the onBeforeRead() gate (not the page rendering) for the given site and current user.
	 */
	private function runReadGate(int $siteId): bool
	{
		$originalInput = $this->container->input;
		$newInput      = new Input(['view' => 'site', 'task' => 'read', 'id' => $siteId]);

		unset($this->container['input']);
		$this->container['input'] = fn() => $newInput;

		try
		{
			$controller = new Sites($this->container);
			$method     = new \ReflectionMethod($controller, 'onBeforeRead');
			$method->setAccessible(true);

			return (bool) $method->invoke($controller);
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $originalInput;
		}
	}

	public function testUserWithoutPrivilegesIsDeniedReadingSomeoneElsesSite(): void
	{
		$site     = $this->makeAccessSite(null);
		$intruder = $this->makeAccessUser('plain');
		$this->accessLoginAs((int) $intruder->getId());

		$this->expectException(AccessDenied::class);
		$this->runReadGate((int) $site->getId());
	}

	public function testSelfServeUserIsDeniedReadingSomeoneElsesSite(): void
	{
		$site = $this->makeAccessSite(null);
		$user = $this->makeAccessUser('selfserve');
		$this->accessLoginAs((int) $user->getId());

		$this->expectException(AccessDenied::class);
		$this->runReadGate((int) $site->getId());
	}

	public function testMemberOfViewerGroupAttachedToSiteMayReadSite(): void
	{
		$group  = $this->makeGroup(SiteRole::VIEWER);
		$site   = $this->makeAccessSite(null, [$group]);
		$reader = $this->makeAccessUser('plain', [$group]);
		$this->accessLoginAs((int) $reader->getId());

		$this->assertTrue($this->runReadGate((int) $site->getId()));
	}

	public function testMemberOfViewerGroupNotAttachedToSiteIsDenied(): void
	{
		$group  = $this->makeGroup(SiteRole::VIEWER);
		$site   = $this->makeAccessSite(null);
		$reader = $this->makeAccessUser('plain', [$group]);
		$this->accessLoginAs((int) $reader->getId());

		$this->expectException(AccessDenied::class);
		$this->runReadGate((int) $site->getId());
	}

	public function testMemberOfAllSitesViewerGroupMayReadAnySite(): void
	{
		$group  = $this->makeGroup(SiteRole::VIEWER, true);
		$site   = $this->makeAccessSite(null);
		$reader = $this->makeAccessUser('plain', [$group]);
		$this->accessLoginAs((int) $reader->getId());

		$this->assertTrue($this->runReadGate((int) $site->getId()));
	}

	public function testSuperUserMayReadAnySite(): void
	{
		$site  = $this->makeAccessSite(null);
		$super = $this->makeAccessUser('super');
		$this->accessLoginAs((int) $super->getId());

		$this->assertTrue($this->runReadGate((int) $site->getId()));
	}

	public function testSelfServeCreatorMayReadOwnSite(): void
	{
		$owner = $this->makeAccessUser('selfserve');
		$site  = $this->makeAccessSite((int) $owner->getId());
		$this->accessLoginAs((int) $owner->getId());

		$this->assertTrue($this->runReadGate((int) $site->getId()));
	}

	public function testCreatorWithoutSelfServeFlagIsDeniedOwnSite(): void
	{
		// Creating a site gives nothing without the Self-serve flag (2.6.0).
		$owner = $this->makeAccessUser('plain');
		$site  = $this->makeAccessSite((int) $owner->getId());
		$this->accessLoginAs((int) $owner->getId());

		$this->expectException(AccessDenied::class);
		$this->runReadGate((int) $site->getId());
	}

	public function testReadTaskDispatchDeniesUnprivilegedUserWith403(): void
	{
		$site     = $this->makeAccessSite(null);
		$intruder = $this->makeAccessUser('plain');
		$this->accessLoginAs((int) $intruder->getId());

		try
		{
			$this->dispatch(Sites::class, 'read', ['view' => 'site', 'id' => (int) $site->getId()]);
			$this->fail('Expected a 403');
		}
		catch (AccessDenied $e)
		{
			$this->assertSame(403, $e->getCode());
		}
	}
}
