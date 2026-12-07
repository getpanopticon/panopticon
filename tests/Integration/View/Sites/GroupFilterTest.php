<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Sites;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Model\Groups;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\View\Sites\Html as SitesHtml;
use Awf\Application\ApplicationServiceProvider;

/**
 * The group filter of the Sites list offers the groups attached to the sites the user can see, and no others: a group
 * which is only attached to sites the user cannot see must not show its title.
 */
class GroupFilterTest extends AbstractControllerIntegrationTestCase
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

	public function testViewerSeesTheGroupsOfTheirSitesOnly(): void
	{
		[$ga, $gb, $viewerGroup] = $this->scenario();
		$viewer                  = $this->makeAccessUser('plain', [$viewerGroup]);

		$titles = $this->filterTitles((int) $viewer->getId());

		$this->assertContains($this->title($ga), $titles);
		$this->assertNotContains($this->title($gb), $titles, 'A group attached only to a site the user cannot see');
	}

	public function testSelfServeOwnerSeesTheGroupsOfTheirOwnSitesOnly(): void
	{
		[$ga, $gb] = $this->scenario();
		$owner     = $this->makeAccessUser('selfserve');
		$this->makeAccessSite((int) $owner->getId(), [$ga]);

		$titles = $this->filterTitles((int) $owner->getId());

		$this->assertContains($this->title($ga), $titles);
		$this->assertNotContains($this->title($gb), $titles);
	}

	public function testSuperuserSeesAllGroupsOfSites(): void
	{
		[$ga, $gb] = $this->scenario();
		$super     = $this->makeAccessUser('super');

		$titles = $this->filterTitles((int) $super->getId());

		$this->assertContains($this->title($ga), $titles);
		$this->assertContains($this->title($gb), $titles);
	}

	public function testAnAllSitesGroupWhichIsAttachedToNoSiteIsNotOffered(): void
	{
		$allSites = $this->makeGroup(SiteRole::VIEWER, true);
		$user     = $this->makeAccessUser('plain', [$allSites]);
		$this->makeAccessSite(null, []);

		$this->assertNotContains($this->title($allSites), $this->filterTitles((int) $user->getId()));
	}

	public function testGroupTitlesAreEscapedInTheFilter(): void
	{
		$group = $this->makeGroup('none');
		$this->container->db->setQuery(
			'UPDATE ' . $this->container->db->quoteName('#__groups') . ' SET '
			. $this->container->db->quoteName('title') . ' = ' . $this->container->db->quote('<img src=x onerror=alert(1)>')
			. ' WHERE ' . $this->container->db->quoteName('id') . ' = ' . $group
		)->execute();
		$this->makeAccessSite(null, [$group]);
		$super = $this->makeAccessUser('super');

		$this->loginAs((int) $super->getId());

		$view = new SitesHtml($this->container);
		$view->setDefaultModel($this->container->mvcFactory->makeTempModel('Sites'));
		$view->onBeforeBrowse();
		$html = $view->loadAnyTemplate('Sites/default');

		$this->assertStringNotContainsString('<img src=x', $html);
		$this->assertStringContainsString('&lt;img src=x', $html);
	}

	public function testTheModelMapAndColoursHaveTheSameKeysForAUser(): void
	{
		[$ga, , $viewerGroup] = $this->scenario();
		$viewer               = $this->makeAccessUser('plain', [$viewerGroup]);

		/** @var Groups $model */
		$model = $this->container->mvcFactory->makeTempModel('Groups');

		$this->assertSame(
			array_keys($model->getGroupMap(false, $viewer)),
			array_keys($model->getGroupColours(false, $viewer))
		);
		$this->assertContains($ga, array_keys($model->getGroupMap(false, $viewer)));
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

	/**
	 * Log in, render the Sites list and return the option texts of its group filter.
	 *
	 * @return  string[]
	 */
	private function filterTitles(int $userId): array
	{
		$this->loginAs($userId);

		$view = new SitesHtml($this->container);
		$view->setDefaultModel($this->container->mvcFactory->makeTempModel('Sites'));
		$view->onBeforeBrowse();

		$html = $view->loadAnyTemplate('Sites/default');

		if (!preg_match('#<select[^>]*name="group\[\]"[^>]*>(.*?)</select>#s', $html, $select))
		{
			return [];
		}

		preg_match_all('#<option value="([^"]+)"[^>]*>(.*?)</option>#s', $select[1], $matches);

		return array_map(fn(string $t) => html_entity_decode($t), $matches[2]);
	}
}
