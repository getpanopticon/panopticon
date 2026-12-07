<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Library\User\User;
use Akeeba\Panopticon\Model\Users;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;

/**
 * The options which used to name Administrators (`mfa_admin`, `passkey_login_force_admin`, `pwreset_admin`) apply to
 * Managers: members of any group whose role is Manager, all-sites groups included. Not to Viewers, not to Self-serve
 * users, and not to a group which merely gives no access.
 */
class ManagerSecurityOptionsTest extends AbstractIntegrationTestCase
{
	use AccessFixtures;

	private const OPTIONS = ['mfa_admin', 'passkey_login_force_admin', 'pwreset_admin', 'pwreset', 'mfa_superuser'];

	private array $original = [];

	protected function setUp(): void
	{
		parent::setUp();

		foreach (self::OPTIONS as $key)
		{
			$this->original[$key] = $this->container->appConfig->get($key);
		}

		$this->container->appConfig->set('pwreset', true);
		$this->container->appConfig->set('mfa_superuser', false);
	}

	protected function tearDown(): void
	{
		foreach ($this->original as $key => $value)
		{
			$this->container->appConfig->set($key, $value);
		}

		parent::tearDown();
	}

	/**
	 * @return  array<string, User>
	 */
	private function users(): array
	{
		return [
			'manager'          => $this->makeAccessUser('plain', [$this->makeGroup(SiteRole::MANAGER)]),
			'allsites manager' => $this->makeAccessUser('plain', [$this->makeGroup(SiteRole::MANAGER, true)]),
			'viewer'           => $this->makeAccessUser('plain', [$this->makeGroup(SiteRole::VIEWER)]),
			'no access'        => $this->makeAccessUser('plain', [$this->makeGroup(SiteRole::NONE, true)]),
			'self-serve'       => $this->makeAccessUser('selfserve'),
			'plain'            => $this->makeAccessUser('plain'),
		];
	}

	private function call(string $method, User $user): bool
	{
		$model = new Users($this->container);

		return (bool) (new \ReflectionMethod($model, $method))->invoke($model, $user);
	}

	public function testForcedMfaForManagers(): void
	{
		$users = $this->users();

		$this->container->appConfig->set('mfa_admin', false);

		foreach ($users as $name => $user)
		{
			$this->assertFalse($this->call('isForcedMFAEnabled', $user), $name . ' with the option off');
		}

		$this->container->appConfig->set('mfa_admin', true);

		$expected = ['manager' => true, 'allsites manager' => true];

		foreach ($users as $name => $user)
		{
			$this->assertSame($expected[$name] ?? false, $this->call('isForcedMFAEnabled', $user), $name);
		}
	}

	public function testForcedPasskeyLoginForManagers(): void
	{
		$users = $this->users();

		$this->container->appConfig->set('passkey_login_force_admin', false);

		foreach ($users as $name => $user)
		{
			$this->assertFalse($this->call('isForcedPasskeyLoginEnabled', $user), $name . ' with the option off');
		}

		$this->container->appConfig->set('passkey_login_force_admin', true);

		$expected = ['manager' => true, 'allsites manager' => true];

		foreach ($users as $name => $user)
		{
			$this->assertSame($expected[$name] ?? false, $this->call('isForcedPasskeyLoginEnabled', $user), $name);
		}
	}

	public function testPasswordResetForManagers(): void
	{
		$users  = $this->users();
		$model  = new Users($this->container);

		$this->container->appConfig->set('pwreset_admin', false);

		foreach ($users as $name => $user)
		{
			$this->assertSame(
				!in_array($name, ['manager', 'allsites manager'], true),
				$model->canResetPassword($user),
				$name . ' with the option off'
			);
		}

		$this->container->appConfig->set('pwreset_admin', true);

		foreach ($users as $name => $user)
		{
			$this->assertTrue($model->canResetPassword($user), $name . ' with the option on');
		}
	}
}
