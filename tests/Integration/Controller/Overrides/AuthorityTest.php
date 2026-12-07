<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Overrides;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Overrides;
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;

/**
 * Regression tests for the template-overrides view authority. Viewing a site's template overrides
 * must require managing that specific site: viewing it is not enough.
 *
 * @since  2.2.0
 */
class AuthorityTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	public function testViewOnlyUserIsDenied(): void
	{
		$group  = $this->makeGroup(SiteRole::VIEWER);
		$site   = $this->makeAccessSite(null, [$group]);
		$viewer = $this->makeAccessUser('plain', [$group]);
		$this->loginAs((int) $viewer->getId());

		$this->expectException(AccessDenied::class);
		$this->dispatch(Overrides::class, 'browse', ['site_id' => (int) $site->getId()]);
	}

	public function testPrivilegelessUserIsDenied(): void
	{
		$site   = $this->makeAccessSite(null);
		$nobody = $this->createUser();
		$this->loginAs((int) $nobody->getId());

		$this->expectException(AccessDenied::class);
		$this->dispatch(Overrides::class, 'browse', ['site_id' => (int) $site->getId()]);
	}

	public function testManagerPassesTheAuthorityGate(): void
	{
		$group = $this->makeGroup(SiteRole::MANAGER);
		$site  = $this->makeAccessSite(null, [$group]);
		$admin = $this->makeAccessUser('plain', [$group]);
		$this->loginAs((int) $admin->getId());

		try
		{
			$this->dispatch(Overrides::class, 'browse', ['site_id' => (int) $site->getId()]);
		}
		catch (AccessDenied $e)
		{
			$this->fail('A Manager of the site must pass the overrides authority gate.');
		}
		catch (\Throwable $e)
		{
			// The authority gate was cleared; any downstream (e.g. view rendering) error in the
			// headless test environment is not an authorization failure.
		}

		$this->addToAssertionCount(1);
	}
}
