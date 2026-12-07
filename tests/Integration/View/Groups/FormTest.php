<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Groups;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\View\Groups\Html;

/**
 * The group form offers the role, "applies to all sites" and "members receive emails"; the old privilege switches are
 * gone. The list shows the role, an "All sites" badge and the emails icon.
 */
class FormTest extends AbstractIntegrationTestCase
{
	use AccessFixtures;

	private function render(string $template, int $groupId): string
	{
		$this->accessLoginAs((int) $this->makeAccessUser('super')->getId());

		$model = $this->container->mvcFactory->makeTempModel('Groups');
		$groupId > 0 ? $model->findOrFail($groupId) : $model->reset();

		$view = new Html($this->container);
		$view->setDefaultModel($model);

		return $view->loadAnyTemplate($template);
	}

	public function testFormOffersTheNewFieldsAndNotTheOldSwitches(): void
	{
		$html = $this->render('Groups/form', $this->makeGroup(SiteRole::VIEWER, true, false));

		$this->assertStringContainsString('name="role"', $html);
		$this->assertStringContainsString('name="all_sites"', $html);
		$this->assertStringContainsString('name="site_emails"', $html);

		foreach (['none', 'viewer', 'manager'] as $role)
		{
			$this->assertStringContainsString('<option value="' . $role . '"', $html);
		}

		$this->assertStringNotContainsString('permissions[', $html);
		$this->assertStringNotContainsString('panopticon.admin', $html);
		$this->assertStringNotContainsString('panopticon.run', $html);
		$this->assertStringNotContainsString('panopticon.view', $html);
	}

	public function testFormShowsTheStoredSettings(): void
	{
		$html = $this->render('Groups/form', $this->makeGroup(SiteRole::VIEWER, true, false));

		$this->assertMatchesRegularExpression('#<option value="viewer"\s+selected#', $html);
		$this->assertMatchesRegularExpression('#name="all_sites"[^>]*checked#s', $html);
		$this->assertDoesNotMatchRegularExpression('#id="site_emails"[^>]*checked#s', $html);
	}

	public function testNewGroupStartsWithNoAccessAndTheEmailsSwitchDisabled(): void
	{
		$html = $this->render('Groups/form', 0);

		$this->assertMatchesRegularExpression('#<option value="none"\s+selected#', $html);
		$this->assertMatchesRegularExpression('#id="site_emails"[^>]*disabled#s', $html);
	}

	public function testListShowsRoleAllSitesAndEmails(): void
	{
		$manager = $this->makeGroup(SiteRole::MANAGER, true);
		$viewer  = $this->makeGroup(SiteRole::VIEWER, false, false);
		$none    = $this->makeGroup(SiteRole::NONE);

		$this->accessLoginAs((int) $this->makeAccessUser('super')->getId());

		$model = $this->container->mvcFactory->makeTempModel('Groups');
		$model->setState('limit', 0);

		$view = new Html($this->container);
		$view->setDefaultModel($model);

		$ids = [$manager, $viewer, $none];

		// Only the groups of this test, so the assertions do not depend on what else is in the table
		$view->items      = $model->get(true)->filter(fn($group) => in_array((int) $group->getId(), $ids, true));
		$lists            = new \ReflectionProperty($view, 'lists');
		$lists->setValue($view, (object) ['order' => 'id', 'order_Dir' => 'ASC']);
		$view->pagination = new class {
			public function getListFooter(array $options = []): string
			{
				return '';
			}
		};

		$html = $view->loadAnyTemplate('Groups/default');

		$this->assertStringContainsString('badge text-bg-warning', $html, 'Manager role badge');
		$this->assertStringContainsString('badge text-bg-info', $html, 'Viewer role badge');
		$this->assertStringContainsString('badge text-bg-primary', $html, 'All sites badge');
		$this->assertStringContainsString('fa-envelope', $html, 'The Manager group sends site emails');
		// One envelope: the Viewer group has its emails switched off, the No access group never sends any
		$this->assertSame(1, substr_count($html, 'fa-envelope'));
		$this->assertCount(3, $view->items);
	}
}
