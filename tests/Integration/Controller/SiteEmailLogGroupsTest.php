<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\View\Sites\Html;
use Awf\Application\ApplicationServiceProvider;

/**
 * The "Groups which receive the log files" field of the site form (Sites > Updates tab) names user groups. Only
 * Superusers see every group; everyone else who can edit the site sees, and can choose, only the site's own groups.
 */
class SiteEmailLogGroupsTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	private int $siteGroup;

	private int $otherGroup;

	private string $siteGroupTitle;

	private string $otherGroupTitle;

	protected function setUp(): void
	{
		parent::setUp();

		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}

		$this->siteGroup       = $this->makeGroup(SiteRole::MANAGER);
		$this->otherGroup      = $this->makeGroup(SiteRole::VIEWER);
		$this->siteGroupTitle  = $this->titleOf($this->siteGroup);
		$this->otherGroupTitle = $this->titleOf($this->otherGroup);
	}

	public function testManagerSeesOnlyTheSitesOwnGroups(): void
	{
		$manager = (int) $this->makeAccessUser('plain', [$this->siteGroup])->getId();
		$site    = $this->makeAccessSite(null, [$this->siteGroup]);

		$this->loginAs($manager);
		$html = $this->renderUpdateTab((int) $site->getId());

		$this->assertStringContainsString($this->siteGroupTitle, $html);
		$this->assertStringNotContainsString($this->otherGroupTitle, $html);
	}

	public function testSelfServeOwnerOfASiteWithoutGroupsSeesNoGroups(): void
	{
		$owner = (int) $this->makeAccessUser('selfserve')->getId();
		$site  = $this->makeAccessSite($owner, []);

		$this->loginAs($owner);
		$html = $this->renderUpdateTab((int) $site->getId());

		$this->assertStringNotContainsString($this->siteGroupTitle, $html);
		$this->assertStringNotContainsString($this->otherGroupTitle, $html);
	}

	public function testSuperuserSeesEveryGroup(): void
	{
		$super = (int) $this->makeAccessUser('super')->getId();
		$site  = $this->makeAccessSite(null, [$this->siteGroup]);

		$this->loginAs($super);
		$html = $this->renderUpdateTab((int) $site->getId());

		$this->assertStringContainsString($this->siteGroupTitle, $html);
		$this->assertStringContainsString($this->otherGroupTitle, $html);
	}

	public function testManagerCannotStoreAGroupTheFormDidNotOffer(): void
	{
		$manager = (int) $this->makeAccessUser('plain', [$this->siteGroup])->getId();
		$site    = $this->makeAccessSite(null, [$this->siteGroup], ['config' => ['apiKey' => 'abc123']]);

		$this->loginAs($manager);
		$this->saveForm($site, [$this->siteGroup, $this->otherGroup]);

		$this->assertSame([$this->siteGroup], $this->logGroupsOf((int) $site->getId()));
	}

	public function testManagerSavingKeepsTheGroupsASuperuserChoseWhichTheFormDidNotShow(): void
	{
		$manager = (int) $this->makeAccessUser('plain', [$this->siteGroup])->getId();
		$site    = $this->makeAccessSite(
			null, [$this->siteGroup],
			['config' => ['apiKey' => 'abc123', 'core_update' => ['email_log_groups' => [$this->otherGroup]]]]
		);

		$this->loginAs($manager);
		$this->saveForm($site, [$this->siteGroup]);

		$stored = $this->logGroupsOf((int) $site->getId());
		sort($stored);
		$expected = [$this->siteGroup, $this->otherGroup];
		sort($expected);

		$this->assertSame($expected, $stored);
	}

	public function testSuperuserCanStoreAnyGroup(): void
	{
		$super = (int) $this->makeAccessUser('super')->getId();
		$site  = $this->makeAccessSite(null, [$this->siteGroup], ['config' => ['apiKey' => 'abc123']]);

		$this->loginAs($super);
		$this->saveForm($site, [$this->otherGroup]);

		$this->assertSame([$this->otherGroup], $this->logGroupsOf((int) $site->getId()));
	}

	private function titleOf(int $groupId): string
	{
		$group = $this->container->mvcFactory->makeTempModel('Groups');
		$group->findOrFail($groupId);

		return (string) $group->title;
	}

	private function renderUpdateTab(int $siteId): string
	{
		$model = $this->container->mvcFactory->makeTempModel('Site');
		$model->findOrFail($siteId);

		$view = new Html($this->container);
		(new \ReflectionProperty($view, 'item'))->setValue($view, $model);

		return (string) $view->loadAnyTemplate('Sites/form_update');
	}

	private function saveForm(object $site, array $logGroups): void
	{
		$this->dispatch(
			Sites::class, 'save',
			[
				'view'     => 'sites',
				'id'       => (int) $site->getId(),
				'name'     => 'Saved by form',
				'url'      => $site->url,
				'apiToken' => 'abc123',
				'enabled'  => '1',
				'config'   => ['config.core_update.email_log_groups' => $logGroups],
			]
		);

		$this->assertSame('Saved by form', $this->reload((int) $site->getId())->name, 'The form was not saved');
	}

	private function reload(int $siteId): object
	{
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->findOrFail($siteId);

		return $site;
	}

	private function logGroupsOf(int $siteId): array
	{
		return array_map(
			'intval',
			array_values((array) ($this->reload($siteId)->getConfig()->get('config.core_update.email_log_groups', []) ?: []))
		);
	}
}
