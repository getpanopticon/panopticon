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
use Akeeba\Panopticon\View\Users\Html;

/**
 * The groups drop-down of the user edit form must submit group IDs, not list positions (gh-1130).
 */
class GroupSelectTest extends AbstractIntegrationTestCase
{
	public function testOptionsSubmitGroupIdsAndPreselectTheUsersGroups(): void
	{
		// Rolled back transactions do not reset AUTO_INCREMENT, but do not rely on it: leave gaps in the IDs.
		$this->createGroup('gh1130 skipped', 900001);
		$first  = $this->createGroup('gh1130 first', 900006);
		$second = $this->createGroup('gh1130 second', 900008);

		$superUser = $this->createUser(['parameters' => ['acl.panopticon.super' => true]]);
		$user      = $this->createUser(['parameters' => ['usergroups' => [$second]]]);

		$this->actAs($superUser);

		$options = $this->renderGroupOptions((int) $user->getId());

		$this->assertSame($first, $options['gh1130 first']['value']);
		$this->assertSame($second, $options['gh1130 second']['value']);
		$this->assertFalse($options['gh1130 first']['selected']);
		$this->assertTrue($options['gh1130 second']['selected']);
	}

	private function createGroup(string $title, int $id): int
	{
		$row = (object) ['id' => $id, 'title' => $title, 'privileges' => '[]'];

		$this->container->db->insertObject('#__groups', $row);

		return $id;
	}

	private function actAs(object $user): void
	{
		$manager  = $this->container->userManager;
		$property = (new \ReflectionObject($manager))->getProperty('currentUser');
		$property->setValue($manager, $user);
	}

	/**
	 * @return  array<string, array{value: int, selected: bool}>  Keyed by option text
	 */
	private function renderGroupOptions(int $userId): array
	{
		$model = $this->container->mvcFactory->makeTempModel('Users');
		$model->findOrFail($userId);

		$view = new Html($this->container);
		$view->setDefaultModel($model);

		$html = $view->loadAnyTemplate('Users/form');

		$this->assertSame(1, preg_match('#<select[^>]*name="groups\[\]"[^>]*>(.*?)</select>#s', $html, $select));

		preg_match_all('#<option value="([^"]*)"([^>]*)>(.*?)</option>#s', $select[1], $matches, PREG_SET_ORDER);

		$options = [];

		foreach ($matches as [, $value, $attributes, $text])
		{
			$options[$text] = ['value' => (int) $value, 'selected' => str_contains($attributes, 'selected')];
		}

		return $options;
	}
}
