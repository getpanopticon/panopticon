<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Users;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\View\Sysconfig\Html as SysconfigHtml;
use Akeeba\Panopticon\View\Users\Html;

/**
 * The user form offers two switches, Superuser and Self-serve, to Superusers only. The list shows the same two badges.
 */
class PrivilegeSwitchesTest extends AbstractIntegrationTestCase
{
	use AccessFixtures;

	private function renderForm(string $viewerKind, string $editedKind): string
	{
		$edited = $this->makeAccessUser($editedKind);
		$this->accessLoginAs((int) $this->makeAccessUser($viewerKind)->getId());

		$model = $this->container->mvcFactory->makeTempModel('Users');
		$model->findOrFail((int) $edited->getId());

		$view = new Html($this->container);
		$view->setDefaultModel($model);

		return $view->loadAnyTemplate('Users/form');
	}

	public function testSuperuserSeesTheTwoSwitchesAndNoOthers(): void
	{
		$html = $this->renderForm('super', 'selfserve');

		$this->assertStringContainsString('name="permissions[panopticon.super]"', $html);
		$this->assertMatchesRegularExpression('#name="permissions\[panopticon\.selfserve\]"[^>]*checked#s', $html);
		$this->assertDoesNotMatchRegularExpression('#name="permissions\[panopticon\.super\]"[^>]*checked#s', $html);

		foreach (['admin', 'view', 'run', 'addown', 'editown'] as $removed)
		{
			$this->assertStringNotContainsString('panopticon.' . $removed, $html);
		}

		$this->assertSame(2, substr_count($html, 'name="permissions['));
	}

	public function testNonSuperuserSeesNoPrivilegeSwitches(): void
	{
		$html = $this->renderForm('selfserve', 'plain');

		$this->assertStringNotContainsString('name="permissions[', $html);
	}

	public function testListShowsSuperuserAndSelfServeBadges(): void
	{
		$super     = $this->makeAccessUser('super');
		$selfServe = $this->makeAccessUser('selfserve');
		$plain     = $this->makeAccessUser('plain');

		$this->accessLoginAs((int) $super->getId());

		$model = $this->container->mvcFactory->makeTempModel('Users');
		$ids   = [(int) $super->getId(), (int) $selfServe->getId(), (int) $plain->getId()];

		$view = new Html($this->container);
		$view->setDefaultModel($model);

		$view->items      = $model->get(true)->filter(fn($user) => in_array((int) $user->getId(), $ids, true));
		$lists            = new \ReflectionProperty($view, 'lists');
		$lists->setValue($view, (object) ['order' => 'id', 'order_Dir' => 'ASC']);
		$view->pagination = new class {
			public function getListFooter(array $options = []): string
			{
				return '';
			}
		};

		$html = $view->loadAnyTemplate('Users/default');

		$this->assertSame(1, substr_count($html, 'fa-id-card-clip'), 'One Superuser badge');
		$this->assertSame(1, substr_count($html, 'fa-user-pen'), 'One Self-serve badge');
		$this->assertStringContainsString(
			$this->container->language->text('PANOPTICON_PRIVILEGE_SELFSERVE'), $html
		);
		$this->assertStringContainsString($this->container->language->text('PANOPTICON_USERS_LBL_NOACCESS'), $html);
	}
}
