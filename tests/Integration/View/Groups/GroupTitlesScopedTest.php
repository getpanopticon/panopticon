<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Groups;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Application\ApplicationServiceProvider;

/**
 * The pages which filter by group, or show group badges, give the title of the groups attached to the sites the user
 * can see, and no others. A Superuser gets every group which is attached to a site.
 */
class GroupTitlesScopedTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	protected function setUp(): void
	{
		parent::setUp();

		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}
	}

	/**
	 * @return  array<string, array{0: string, 1: string, 2: string}>  View, default model, method
	 */
	public static function pageProvider(): array
	{
		return [
			'Extensions'       => ['Extensions', 'Extensions', 'onBeforeMain'],
			'Extupdates'       => ['Extupdates', 'Extupdates', 'onBeforeMain'],
			'Coreupdates'      => ['Coreupdates', 'Coreupdates', 'onBeforeBrowse'],
			'Extensioninstall' => ['Extensioninstall', 'Extensioninstall', 'onBeforeMain'],
			'Main'             => ['Main', 'Site', 'onBeforeMain'],
		];
	}

	/**
	 * @dataProvider pageProvider
	 */
	public function testViewerSeesTheGroupsOfTheirSitesOnly(string $view, string $model, string $method): void
	{
		[$ga, $gb, $viewerGroup] = $this->scenario();
		$viewer                  = $this->makeAccessUser('plain', [$viewerGroup]);

		$page = $this->prepare($view, $model, $method, (int) $viewer->getId());

		$this->assertContains($this->title($ga), array_values($page->groupMap));
		$this->assertNotContains($this->title($gb), array_values($page->groupMap), 'Group of a site the user cannot see');
		$this->assertArrayNotHasKey($gb, $page->groupColours);
		$this->assertSame(array_keys($page->groupMap), array_keys($page->groupColours));
	}

	/**
	 * @dataProvider pageProvider
	 */
	public function testSuperuserSeesAllGroupsOfSites(string $view, string $model, string $method): void
	{
		[$ga, $gb] = $this->scenario();
		$super     = $this->makeAccessUser('super');

		$page = $this->prepare($view, $model, $method, (int) $super->getId());

		$this->assertContains($this->title($ga), array_values($page->groupMap));
		$this->assertContains($this->title($gb), array_values($page->groupMap));
	}

	private function prepare(string $view, string $model, string $method, int $userId): object
	{
		$this->loginAs($userId);

		$class = 'Akeeba\\Panopticon\\View\\' . $view . '\\Html';
		$page  = new $class($this->container);
		$m     = $this->container->mvcFactory->makeTempModel($model);
		$m->setIgnoreRequest(true);
		$page->setDefaultModel($m);

		$ref = new \ReflectionMethod($page, $method);
		$ref->setAccessible(true);
		$ref->invoke($page);

		return $page;
	}

	/**
	 * Group GA on site A, which a Viewer group can see; group GB only on site B, which it cannot.
	 *
	 * @return  int[]  [GA, GB, the Viewer group]
	 */
	private function scenario(): array
	{
		$ga          = $this->makeGroup('none');
		$gb          = $this->makeGroup('none');
		$viewerGroup = $this->makeGroup(SiteRole::VIEWER);

		$this->makeAccessSite(null, [$viewerGroup, $ga]);
		$this->makeAccessSite(null, [$gb]);

		return [$ga, $gb, $viewerGroup];
	}

	private function title(int $groupId): string
	{
		return (string) $this->container->db->setQuery(
			'SELECT ' . $this->container->db->quoteName('title') . ' FROM ' . $this->container->db->quoteName('#__groups')
			. ' WHERE ' . $this->container->db->quoteName('id') . ' = ' . $groupId
		)->loadResult();
	}
}
