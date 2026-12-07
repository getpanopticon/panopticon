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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Saving a user account must write the account whose access was checked, never another one named in the same request.
 */
class SaveAuthorityTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	private int $me;

	private int $victim;

	private array $victimBefore;

	protected function setUp(): void
	{
		parent::setUp();

		$this->me     = (int) $this->makeAccessUser('plain')->getId();
		$this->victim = (int) $this->makeAccessUser('super')->getId();

		$this->victimBefore = $this->userRow($this->victim);

		$this->loginAs($this->me);
	}

	public static function taskProvider(): array
	{
		return [
			'save'  => ['save'],
			'apply' => ['apply'],
		];
	}

	#[DataProvider('taskProvider')]
	public function testCannotOverwriteAnotherUserThroughCid(string $task): void
	{
		$thrown = $this->post($task, [
			'cid'       => [$this->me],
			'id'        => $this->victim,
			'name'      => 'Pwned',
			'email'     => 'attacker@example.test',
			'password'  => 'Attacker_Pa55w0rd!',
			'password2' => 'Attacker_Pa55w0rd!',
		]);

		$this->assertSame($this->victimBefore, $this->userRow($this->victim), 'The other user must not change');
		$this->assertNotNull($thrown, 'The request must be refused');
	}

	#[DataProvider('taskProvider')]
	public function testCannotCreateAnAccount(string $task): void
	{
		$before = $this->userCount();

		$thrown = $this->post($task, [
			'cid'       => [$this->me],
			'id'        => 0,
			'name'      => 'Sock puppet',
			'email'     => 'puppet@example.test',
			'password'  => 'Attacker_Pa55w0rd!',
			'password2' => 'Attacker_Pa55w0rd!',
		]);

		$this->assertSame($before, $this->userCount(), 'No account may be created');
		$this->assertNotNull($thrown, 'The request must be refused');
	}

	#[DataProvider('taskProvider')]
	public function testCannotSneakInAnotherCid(string $task): void
	{
		$thrown = $this->post($task, [
			'cid'   => [$this->me, $this->victim],
			'id'    => $this->me,
			'name'  => 'Pwned',
			'email' => 'attacker@example.test',
		]);

		$this->assertSame($this->victimBefore, $this->userRow($this->victim));
		$this->assertNotNull($thrown);
	}

	#[DataProvider('taskProvider')]
	public function testCanSaveOwnProfile(string $task): void
	{
		$thrown = $this->post($task, [
			'cid'   => [$this->me],
			'id'    => $this->me,
			'name'  => 'My new name',
			'email' => 'mine@example.test',
		]);

		$this->assertNull($thrown);
		$row = $this->userRow($this->me);
		$this->assertSame('My new name', $row['name']);
		$this->assertSame('mine@example.test', $row['email']);
	}

	#[DataProvider('taskProvider')]
	public function testCanSaveOwnProfileWithoutCid(string $task): void
	{
		$thrown = $this->post($task, ['id' => $this->me, 'name' => 'My other name', 'email' => 'mine@example.test']);

		$this->assertNull($thrown);
		$this->assertSame('My other name', $this->userRow($this->me)['name']);
	}

	#[DataProvider('taskProvider')]
	public function testSuperUserCanEditAnotherUser(string $task): void
	{
		$this->loginAs($this->victim);

		$thrown = $this->post($task, [
			'cid'         => [$this->me],
			'id'          => $this->me,
			'username'    => 'renamed_' . $this->me,
			'name'        => 'Edited by super',
			'email'       => 'edited@example.test',
			'permissions' => [],
		]);

		$this->assertNull($thrown);
		$this->assertSame('Edited by super', $this->userRow($this->me)['name']);
	}

	#[DataProvider('taskProvider')]
	public function testSuperUserWithDisagreeingIdsIsRefused(string $task): void
	{
		$other = (int) $this->makeAccessUser('plain')->getId();
		$before = $this->userRow($other);
		$this->loginAs($this->victim);

		$thrown = $this->post($task, [
			'cid'         => [$this->me],
			'id'          => $other,
			'username'    => 'renamed_' . $other,
			'name'        => 'Edited by super',
			'email'       => 'edited@example.test',
			'permissions' => ['panopticon.super' => 'on'],
		]);

		$this->assertSame($before, $this->userRow($other));
		$this->assertNotNull($thrown);
	}

	private function post(string $task, array $input): ?\Throwable
	{
		// The controller reads the account details from the POST data, and the IDs from the merged request
		$post  = $_POST;
		$_POST = $input;

		try
		{
			$this->dispatch(Users::class, $task, $input + ['view' => 'users']);
		}
		catch (\Throwable $e)
		{
			return $e;
		}
		finally
		{
			$_POST = $post;
		}

		return null;
	}

	private function userRow(int $id): array
	{
		$db = $this->container->db;

		return (array) $db->setQuery(
			$db->getQuery(true)
				->select(['username', 'name', 'email', 'password', 'parameters'])
				->from($db->quoteName('#__users'))
				->where($db->quoteName('id') . ' = ' . $id)
		)->loadAssoc();
	}

	private function userCount(): int
	{
		$db = $this->container->db;

		return (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__users')))
			->loadResult();
	}
}
