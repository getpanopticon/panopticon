<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\UserConfigSet;
use Akeeba\Panopticon\Library\Permissions\AccessPolicy;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The Superuser and Self-serve flags are set only by `true`, `1`, `"1"` and `"true"`, in PHP and in SQL alike.
 * Anything else, such as the string "false" which `user:config:set` stores, means the flag is not set.
 */
class FlagParsingTest extends AbstractIntegrationTestCase
{
	use AccessFixtures;

	/**
	 * [JSON as stored, is the flag set?]
	 */
	public static function valueProvider(): array
	{
		return [
			'true'          => ['true', true],
			'1'             => ['1', true],
			'"1"'           => ['"1"', true],
			'"true"'        => ['"true"', true],
			'false'         => ['false', false],
			'0'             => ['0', false],
			'"0"'           => ['"0"', false],
			'""'            => ['""', false],
			'"false"'       => ['"false"', false],
			'"no"'          => ['"no"', false],
			'"off"'         => ['"off"', false],
			'"yes"'         => ['"yes"', false],
			'null'          => ['null', false],
			'[]'            => ['[]', false],
			'[1]'           => ['[1]', false],
			'{"a":1}'       => ['{"a":1}', false],
			'2'             => ['2', false],
			'"TRUE"'        => ['"TRUE"', false],
		];
	}

	#[DataProvider('valueProvider')]
	public function testSuperFlagAgreesBetweenPhpAndSql(string $json, bool $expected): void
	{
		$user = $this->storeFlag('super', $json);

		$this->assertSame($expected, $user->isSuperUser(), 'isSuperUser() with ' . $json);
		$this->assertSame($expected, $user->getPrivilege('panopticon.super'), 'getPrivilege() with ' . $json);
		$this->assertSame($expected, $this->container->accessPolicy->isSuper($user), 'isSuper() with ' . $json);
		$this->assertSame(
			$expected,
			in_array((int) $user->getId(), $this->container->accessPolicy->superuserIds(), true),
			'superuserIds() (SQL) with ' . $json
		);

		// Something which only a Superuser may do, in PHP and in SQL
		$site = $this->makeAccessSite(null);
		$this->assertSame($expected, $user->canManageSite($site), 'canManageSite() with ' . $json);
	}

	#[DataProvider('valueProvider')]
	public function testSelfServeFlagAgreesBetweenPhpAndSql(string $json, bool $expected): void
	{
		$user = $this->storeFlag('selfserve', $json);
		$site = $this->makeAccessSite((int) $user->getId());

		$this->assertSame($expected, $user->isSelfServe(), 'isSelfServe() with ' . $json);
		$this->assertSame($expected, $user->canManageSite($site), 'canManageSite() of an owned site with ' . $json);
		$this->assertSame(
			$expected,
			in_array((int) $user->getId(), $this->container->accessPolicy->siteAudienceUserIds($site, false), true),
			'siteAudienceUserIds() with ' . $json
		);

		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select($db->quoteName('id'))
			->from($db->quoteName('#__sites'))
			->where($db->quoteName('id') . ' = ' . (int) $site->getId());
		$this->container->accessPolicy->scopeSites($query, $user, \Akeeba\Panopticon\Library\Permissions\SiteRole::MANAGER);

		$this->assertSame(
			$expected,
			(int) $db->setQuery($query)->loadResult() === (int) $site->getId(),
			'scopeSites() with ' . $json
		);
	}

	#[DataProvider('valueProvider')]
	public function testIsFlagSet(string $json, bool $expected): void
	{
		$this->assertSame($expected, AccessPolicy::isFlagSet(json_decode($json)), $json);
	}

	public function testConfigSetWithFalseDoesNotGrantSelfServe(): void
	{
		$user = $this->makeAccessUser('plain');
		$app  = new Application();
		$app->add(new UserConfigSet());
		$tester = new CommandTester($app->find('user:config:set'));

		$tester->execute(['id' => (string) $user->getId(), 'key' => 'acl.panopticon.selfserve', 'value' => 'false']);

		$reloaded = $this->container->userManager->getUser((int) $user->getId());

		$this->assertFalse($reloaded->isSelfServe(), $tester->getDisplay());
	}

	public function testConfigSetWithFalseDoesNotGrantSuper(): void
	{
		$user = $this->makeAccessUser('plain');
		$app  = new Application();
		$app->add(new UserConfigSet());
		$tester = new CommandTester($app->find('user:config:set'));

		$tester->execute(['id' => (string) $user->getId(), 'key' => 'acl.panopticon.super', 'value' => 'false']);

		$reloaded = $this->container->userManager->getUser((int) $user->getId());

		$this->assertFalse($reloaded->isSuperUser(), $tester->getDisplay());
		$this->assertNotContains((int) $user->getId(), $this->container->accessPolicy->superuserIds());
	}

	/**
	 * Create a plain user and store the raw JSON value under the flag, then load the user afresh.
	 */
	private function storeFlag(string $flag, string $json): \Akeeba\Panopticon\Library\User\User
	{
		$user = $this->makeAccessUser('plain');
		$db   = $this->container->db;

		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__users') . ' SET ' . $db->quoteName('parameters') . ' = JSON_SET('
			. $db->quoteName('parameters') . ', ' . $db->quote('$.acl.panopticon.' . $flag)
			. ', JSON_EXTRACT(' . $db->quote('{"v":' . $json . '}') . ', ' . $db->quote('$.v') . ')'
			. ') WHERE ' . $db->quoteName('id') . ' = ' . (int) $user->getId()
		)->execute();

		return $this->container->userManager->getUser((int) $user->getId());
	}
}
