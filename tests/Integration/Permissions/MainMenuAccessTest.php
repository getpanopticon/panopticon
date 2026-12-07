<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Application\ApplicationServiceProvider;
use Awf\Document\Menu\Item;

/**
 * Which entries of the main menu each kind of user sees. The Administration menu is for Superusers and for everyone
 * who can manage some site (Self-serve users and members of a Manager group), who only get its Sites entry.
 */
class MainMenuAccessTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	private mixed $originalApplication = null;

	protected function setUp(): void
	{
		parent::setUp();

		// The API tests leave a stub application in the shared container. The menu is the real one's.
		$this->originalApplication = $this->container->application;

		if (!($this->originalApplication instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}
	}

	protected function tearDown(): void
	{
		// Other tests rely on the stub: the real application would pick up a language another test forced
		$original = $this->originalApplication;

		if (!($original instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = fn() => $original;
		}

		parent::tearDown();
	}

	/**
	 * @return  array<string, string[]>  Top-level item name => the names of its children
	 */
	private function menuFor(int $userId): array
	{
		$this->accessLoginAs($userId);

		/** @var Application $app */
		$app = $this->container->application;
		$app->getDocument()->getMenu()->clear();

		(new \ReflectionMethod($app, 'initialiseMenu'))->invoke($app);

		$menu = [];

		/** @var Item $item */
		foreach ($app->getDocument()->getMenu()->getMenuItems('main')->getChildren() as $item)
		{
			$menu[$item->getName()] = array_map(fn(Item $child) => $child->getName(), $item->getChildren());
		}

		return $menu;
	}

	public function testPlainUsersAndViewersSeeOnlyTheOverviewMenu(): void
	{
		$viewerGroup = $this->makeGroup(SiteRole::VIEWER);
		$noneGroup   = $this->makeGroup(SiteRole::NONE);

		foreach (
			[
				'plain'  => $this->makeAccessUser('plain'),
				'viewer' => $this->makeAccessUser('plain', [$viewerGroup]),
				'none'   => $this->makeAccessUser('plain', [$noneGroup]),
			] as $who => $user
		)
		{
			$menu = $this->menuFor((int) $user->getId());

			$this->assertArrayHasKey('overview', $menu, $who);
			$this->assertContains('reports', $menu['overview'], "$who sees Reports");
			$this->assertArrayNotHasKey('administrator', $menu, "$who must not see Administration");
		}
	}

	public function testManagersAndSelfServeUsersSeeOnlyTheSitesEntryOfAdministration(): void
	{
		$managerGroup = $this->makeGroup(SiteRole::MANAGER);

		foreach (
			[
				'manager'   => $this->makeAccessUser('plain', [$managerGroup]),
				'selfserve' => $this->makeAccessUser('selfserve'),
			] as $who => $user
		)
		{
			$menu = $this->menuFor((int) $user->getId());

			$this->assertArrayHasKey('administrator', $menu, $who);
			$this->assertSame(['sites'], array_values(array_diff($menu['administrator'], $this->separators($menu['administrator']))), $who);
		}
	}

	public function testSuperusersSeeEverything(): void
	{
		$menu = $this->menuFor((int) $this->makeAccessUser('super')->getId());

		$this->assertArrayHasKey('administrator', $menu);

		foreach (['sites', 'users', 'groups', 'mailtemplates'] as $entry)
		{
			$this->assertContains($entry, $menu['administrator'], $entry);
		}

		$this->assertContains('reports', $menu['overview']);
	}

	/**
	 * @param   string[]  $names
	 *
	 * @return  string[]
	 */
	private function separators(array $names): array
	{
		return array_filter($names, fn(string $name) => str_starts_with($name, 'separator'));
	}
}
