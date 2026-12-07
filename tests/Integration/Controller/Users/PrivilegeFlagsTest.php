<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Users;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Users;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;

/**
 * Saving a user through the controller stores exactly two privilege flags, Superuser and Self-serve, and only when a
 * Superuser asks for them.
 */
class PrivilegeFlagsTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	private array $originalPost;

	protected function setUp(): void
	{
		parent::setUp();

		$this->originalPost = $_POST;
	}

	protected function tearDown(): void
	{
		$_POST = $this->originalPost;

		parent::tearDown();
	}

	/**
	 * Save the user through the controller, as a browser would (the form data is in the POST superglobal).
	 */
	private function saveUser(int $userId, array $post): void
	{
		$user = $this->container->userManager->getUser($userId);

		$post += [
			'id'       => $userId,
			'username' => $user->getUsername(),
			'name'     => 'Flags test user',
			'email'    => 'flags-' . $userId . '@example.test',
		];

		$_POST = $post;

		$this->dispatch(Users::class, 'save', $post + ['view' => 'users']);
	}

	/**
	 * What is stored for the user in `acl.panopticon`, read straight from the database.
	 */
	private function storedFlags(int $userId): array
	{
		$db  = $this->container->db;
		$raw = $db->setQuery(
			$db->getQuery(true)->select($db->quoteName('parameters'))->from($db->quoteName('#__users'))
				->where($db->quoteName('id') . ' = ' . (int) $userId)
		)->loadResult();

		$parameters = json_decode((string) $raw, true) ?: [];

		return array_keys(array_filter($parameters['acl']['panopticon'] ?? []));
	}

	public function testSuperuserSetsTheTwoFlags(): void
	{
		$admin  = (int) $this->makeAccessUser('super')->getId();
		$target = (int) $this->makeAccessUser('plain')->getId();

		$this->loginAs($admin);
		$this->saveUser($target, ['permissions' => ['panopticon.super' => '1', 'panopticon.selfserve' => '1']]);

		$flags = $this->storedFlags($target);
		sort($flags);

		$this->assertSame(['selfserve', 'super'], $flags);
		$this->assertTrue($this->container->userManager->getUser($target)->isSelfServe());
	}

	public function testRemovedAndUnknownNamesStoreNothing(): void
	{
		$admin  = (int) $this->makeAccessUser('super')->getId();
		$target = (int) $this->makeAccessUser('plain')->getId();

		$this->loginAs($admin);
		$this->saveUser($target, [
			'permissions' => [
				'panopticon.admin'    => '1',
				'panopticon.view'     => '1',
				'panopticon.run'      => '1',
				'panopticon.addown'   => '1',
				'panopticon.editown'  => '1',
				'panopticon.nonsense' => '1',
				'other.thing'         => '1',
			],
		]);

		$this->assertSame([], $this->storedFlags($target));
	}

	public function testUntickedSwitchesClearTheFlags(): void
	{
		$admin  = (int) $this->makeAccessUser('super')->getId();
		$target = (int) $this->makeAccessUser('selfserve')->getId();

		$this->assertSame(['selfserve'], $this->storedFlags($target));

		$this->loginAs($admin);
		$this->saveUser($target, []);

		$this->assertSame([], $this->storedFlags($target));
	}

	public function testNonSuperuserCannotSetEitherFlagOnThemselves(): void
	{
		$self = (int) $this->makeAccessUser('plain')->getId();

		$this->loginAs($self);
		$this->saveUser($self, ['permissions' => ['panopticon.super' => '1', 'panopticon.selfserve' => '1']]);

		$this->assertSame([], $this->storedFlags($self));
	}

	public function testSelfServeUserCannotBecomeSuperuserOrLoseTheirFlagByEditingThemselves(): void
	{
		$self = (int) $this->makeAccessUser('selfserve')->getId();

		$this->loginAs($self);
		$this->saveUser($self, ['permissions' => ['panopticon.super' => '1']]);

		// Nothing changed: not a Superuser now, and the flag a Superuser gave them stays
		$this->assertSame(['selfserve'], $this->storedFlags($self));
	}

	public function testSuperuserCannotRemoveTheirOwnSuperuserFlag(): void
	{
		$admin = (int) $this->makeAccessUser('super')->getId();

		$this->loginAs($admin);
		$this->saveUser($admin, ['permissions' => ['panopticon.selfserve' => '1']]);

		$this->assertContains('super', $this->storedFlags($admin));
	}
}
