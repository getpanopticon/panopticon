<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Application;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Permissions\RemovedPrivileges;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Psr\Log\AbstractLogger;

/**
 * The privileges removed in 2.6.0 fail closed, and can never be written back to a user (gh-1131).
 *
 * This file is allowed to name the removed privileges (see RemovedPrivilegeNamesTest).
 */
class RemovedPrivilegeGuardTest extends AbstractIntegrationTestCase
{
	private mixed $originalLoggerFactory;

	/** @var array<int, array{string, string}> */
	private array $logged = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->logged                = [];
		$this->originalLoggerFactory = $this->container->loggerFactory;

		$test   = $this;
		$logger = new class($test) extends AbstractLogger {
			public function __construct(private readonly RemovedPrivilegeGuardTest $test) {}

			public function log($level, string|\Stringable $message, array $context = []): void
			{
				$this->test->record((string) $level, (string) $message);
			}
		};

		unset($this->container['loggerFactory']);
		$this->container['loggerFactory'] = fn() => new class($logger) {
			public function __construct(private readonly object $logger) {}

			public function get(string $name): object
			{
				return $this->logger;
			}
		};
	}

	protected function tearDown(): void
	{
		unset($this->container['loggerFactory']);
		$this->container['loggerFactory'] = $this->originalLoggerFactory;

		parent::tearDown();
	}

	/**
	 * @internal Called by the spy logger.
	 */
	public function record(string $level, string $message): void
	{
		$this->logged[] = [$level, $message];
	}

	private function storedParameters(int $userId): array
	{
		$db = $this->container->db;

		return json_decode(
			(string) $db->setQuery(
				$db->getQuery(true)->select($db->quoteName('parameters'))->from($db->quoteName('#__users'))
					->where($db->quoteName('id') . ' = ' . $userId)
			)->loadResult(),
			true
		) ?: [];
	}

	public function testRemovedNamesAreFalseForEveryoneAndLogAWarningNamingTheReplacement(): void
	{
		foreach (['super' => ['acl.panopticon.super' => 1], 'plain' => []] as $kind => $parameters)
		{
			$user = $this->createUser(['parameters' => $parameters]);

			foreach (RemovedPrivileges::NAMES as $name)
			{
				$this->logged = [];

				$this->assertFalse($user->getPrivilege($name), "$kind: $name");
				$this->assertFalse($user->getPrivilege($name, true), "$kind: $name with a default of true");

				$this->assertCount(1, $this->logged, "$kind: $name is logged once per user object");
				$this->assertSame('warning', $this->logged[0][0]);
				$this->assertStringContainsString($name . ' was removed in Panopticon 2.6.0', $this->logged[0][1]);
				$this->assertStringContainsString(RemovedPrivileges::replacementFor($name), $this->logged[0][1]);
			}
		}
	}

	public function testStoredOldKeysDoNotGrantAnything(): void
	{
		$params = [];

		foreach (RemovedPrivileges::NAMES as $name)
		{
			$params['acl.' . $name] = 1;
		}

		$user = $this->createUser(['parameters' => $params]);
		$user = $this->container->userManager->getUser((int) $user->getId());

		foreach (RemovedPrivileges::NAMES as $name)
		{
			$this->assertFalse($user->getPrivilege($name), $name);
		}

		$this->assertFalse($user->isSuperUser());
		$this->assertFalse($user->isSelfServe());
	}

	public function testSettingARemovedNameAndSavingWritesNothing(): void
	{
		$user = $this->createUser();

		foreach (RemovedPrivileges::NAMES as $name)
		{
			$user->setPrivilege($name, true);
		}

		$user->setPrivilege('panopticon.nonsense', true);
		$this->container->userManager->saveUser($user);

		$acl = $this->storedParameters((int) $user->getId())['acl']['panopticon'] ?? [];

		foreach (RemovedPrivileges::NAMES as $name)
		{
			$this->assertArrayNotHasKey(substr($name, strlen('panopticon.')), $acl, $name);
		}

		$this->assertArrayNotHasKey('nonsense', $acl);
		$this->assertFalse($user->getPrivilege('panopticon.nonsense'));
	}

	public function testLookingUpARemovedNameAndSavingWritesNothing(): void
	{
		$user = $this->createUser();

		foreach (RemovedPrivileges::NAMES as $name)
		{
			$user->getPrivilege($name);
			$user->getPrivilege($name, true);
		}

		$user->getPrivilege('panopticon.nonsense', true);
		$this->container->userManager->saveUser($user);

		$acl = $this->storedParameters((int) $user->getId())['acl']['panopticon'] ?? [];

		$this->assertSame([], array_diff(array_keys($acl), ['super', 'selfserve']));
	}

	public function testTheTwoRealFlagsStillWork(): void
	{
		$user = $this->createUser();
		$user->setPrivilege('panopticon.selfserve', true);
		$this->container->userManager->saveUser($user);

		$reloaded = $this->container->userManager->getUser((int) $user->getId());

		$this->assertTrue($reloaded->isSelfServe());
		$this->assertFalse($reloaded->isSuperUser());
	}
}
