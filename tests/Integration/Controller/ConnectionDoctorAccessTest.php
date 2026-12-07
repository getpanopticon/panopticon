<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Library\Permissions\AccessPolicy;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Library\User\User;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionObject;
use RuntimeException;

/**
 * Tests the configurable secondary access control on the Connection Doctor (2.6.0 model).
 *
 * The Connection Doctor renders the raw response body and headers of whatever URL it is pointed at. The Forbidden IP
 * Ranges list bounds where it can be pointed, but only as far as the operator enumerated their network correctly, and
 * a hand-maintained list is eventually incomplete. This control is what limits the damage when the list is wrong.
 *
 * The option has three values: `super` (Superusers), `manager` (the default: also Managers of the site through a
 * group, all-sites groups included), `selfserve` (also the site's Self-serve owner). The pre-2.6.0 values keep
 * working: `admin` is `manager`, `own` is `selfserve`.
 *
 * The tests exercise the access decision directly rather than dispatching the whole controller task, because the task
 * itself performs a live connection test.
 *
 * @since 1.4.0
 */
class ConnectionDoctorAccessTest extends AbstractIntegrationTestCase
{
	use AccessFixtures;

	private mixed $originalMode = null;

	protected function setUp(): void
	{
		parent::setUp();

		$this->originalMode = $this->container->appConfig->get('connection_doctor_access', 'manager');
	}

	protected function tearDown(): void
	{
		$this->container->appConfig->set('connection_doctor_access', $this->originalMode);

		parent::tearDown();
	}

	private function setMode(string $mode): void
	{
		$this->container->appConfig->set('connection_doctor_access', $mode);
	}

	/**
	 * Build one kind of actor and the site they act on, and log the actor in.
	 *
	 * @return  array{User, Site}
	 */
	private function makeActor(string $actor): array
	{
		switch ($actor)
		{
			case 'super':
				$user = $this->makeAccessUser('super');
				$site = $this->makeAccessSite(null);
				break;

			case 'allsites_manager':
				$user = $this->makeAccessUser('plain', [$this->makeGroup(SiteRole::MANAGER, true)]);
				$site = $this->makeAccessSite(null);
				break;

			case 'group_manager':
				$groupId = $this->makeGroup(SiteRole::MANAGER);
				$user    = $this->makeAccessUser('plain', [$groupId]);
				$site    = $this->makeAccessSite(null, [$groupId]);
				break;

			case 'viewer':
				$groupId = $this->makeGroup(SiteRole::VIEWER);
				$user    = $this->makeAccessUser('plain', [$groupId]);
				$site    = $this->makeAccessSite(null, [$groupId]);
				break;

			case 'selfserve_owner':
				$user = $this->makeAccessUser('selfserve');
				$site = $this->makeAccessSite((int) $user->getId());
				break;

			case 'selfserve_other':
				$user = $this->makeAccessUser('selfserve');
				$site = $this->makeAccessSite(null);
				break;

			default:
				throw new \InvalidArgumentException('Unknown actor ' . $actor);
		}

		$this->accessLoginAs((int) $user->getId());

		return [$user, $site];
	}

	/**
	 * Mode, actor, may they run it on the site they act on, may they run it on a site being added.
	 *
	 * A site being added has no groups and no owner yet: only Superusers get in, except in the `selfserve` mode, where
	 * whoever may add sites does.
	 */
	public static function accessProvider(): array
	{
		return [
			// mode, actor, existing site, new site
			['super', 'super', true, true],
			['super', 'allsites_manager', false, false],
			['super', 'group_manager', false, false],
			['super', 'viewer', false, false],
			['super', 'selfserve_owner', false, false],
			['super', 'selfserve_other', false, false],

			['manager', 'super', true, true],
			['manager', 'allsites_manager', true, false],
			['manager', 'group_manager', true, false],
			['manager', 'viewer', false, false],
			['manager', 'selfserve_owner', false, false],
			['manager', 'selfserve_other', false, false],

			['selfserve', 'super', true, true],
			['selfserve', 'allsites_manager', true, false],
			['selfserve', 'group_manager', true, false],
			['selfserve', 'viewer', false, false],
			['selfserve', 'selfserve_owner', true, true],
			['selfserve', 'selfserve_other', false, true],

			// Legacy values: admin is manager, own is selfserve
			['admin', 'super', true, true],
			['admin', 'allsites_manager', true, false],
			['admin', 'group_manager', true, false],
			['admin', 'viewer', false, false],
			['admin', 'selfserve_owner', false, false],
			['admin', 'selfserve_other', false, false],

			['own', 'super', true, true],
			['own', 'allsites_manager', true, false],
			['own', 'group_manager', true, false],
			['own', 'viewer', false, false],
			['own', 'selfserve_owner', true, true],
			['own', 'selfserve_other', false, true],
		];
	}

	#[DataProvider('accessProvider')]
	public function testPolicyDecision(string $mode, string $actor, bool $onExistingSite, bool $onNewSite): void
	{
		$this->setMode($mode);

		[$user, $site] = $this->makeActor($actor);
		$policy        = $this->container->accessPolicy;

		$this->assertSame(
			$onExistingSite,
			$policy->canUseConnectionDoctor($user, $site),
			sprintf('Mode %s, %s, on an existing site', $mode, $actor)
		);
		$this->assertSame(
			$onNewSite,
			$policy->canUseConnectionDoctor($user, null),
			sprintf('Mode %s, %s, on a site being added', $mode, $actor)
		);
	}

	public function testNormalisation(): void
	{
		$this->assertSame('super', AccessPolicy::normaliseConnectionDoctorMode('super'));
		$this->assertSame('manager', AccessPolicy::normaliseConnectionDoctorMode('manager'));
		$this->assertSame('selfserve', AccessPolicy::normaliseConnectionDoctorMode('selfserve'));
		$this->assertSame('manager', AccessPolicy::normaliseConnectionDoctorMode('admin'));
		$this->assertSame('selfserve', AccessPolicy::normaliseConnectionDoctorMode('own'));
		$this->assertSame('manager', AccessPolicy::normaliseConnectionDoctorMode(''));
		$this->assertSame('manager', AccessPolicy::normaliseConnectionDoctorMode(null));
		$this->assertSame('manager', AccessPolicy::normaliseConnectionDoctorMode(['super']));
		$this->assertSame('manager', AccessPolicy::normaliseConnectionDoctorMode('nonsense'));
	}

	/**
	 * A guest is never let in, whatever the mode.
	 */
	public function testGuestIsNeverAllowed(): void
	{
		$guest = $this->makeAccessUser('guest');
		$site  = $this->makeAccessSite(null);

		foreach (['super', 'manager', 'selfserve', 'admin', 'own'] as $mode)
		{
			$this->setMode($mode);

			$this->assertFalse($this->container->accessPolicy->canUseConnectionDoctor($guest, $site), $mode);
			$this->assertFalse($this->container->accessPolicy->canUseConnectionDoctor($guest, null), $mode);
		}
	}

	/**
	 * Invoke the controller's private access check and report whether it allowed the request.
	 */
	private function isAllowed(?Site $site): bool
	{
		$controller = new Sites($this->container);

		$method = (new ReflectionObject($controller))->getMethod('assertConnectionDoctorAccess');

		try
		{
			$method->invoke($controller, $site);

			return true;
		}
		catch (RuntimeException)
		{
			return false;
		}
	}

	public function testControllerCheckFollowsThePolicy(): void
	{
		$this->setMode('manager');
		[, $site] = $this->makeActor('group_manager');
		$this->assertTrue($this->isAllowed($site));

		[, $site] = $this->makeActor('selfserve_owner');
		$this->assertFalse($this->isAllowed($site));

		$this->setMode('selfserve');
		[, $site] = $this->makeActor('selfserve_owner');
		$this->assertTrue($this->isAllowed($site));

		$this->setMode('super');
		[, $site] = $this->makeActor('group_manager');
		$this->assertFalse($this->isAllowed($site));
	}

	/**
	 * Prove the check is actually wired into the controller task, not merely present as a method.
	 *
	 * The site is owned by the acting user, so the pre-existing canAddEditOrSave() gate passes and the refusal can
	 * only be coming from the new control, which the asserted message confirms. The task throws before it reaches
	 * testConnection(), so no network access happens here.
	 */
	public function testControllerTaskEnforcesTheCheck(): void
	{
		$this->setMode('selfserve');

		[, $site] = $this->makeActor('selfserve_owner');

		// Now tighten the policy. The same user may still edit the site, but may no longer diagnose it.
		$this->setMode('manager');

		// The task reads the id from the GET sub-input specifically, not from the merged input.
		$this->container->input->get->set('id', (int) $site->getId());
		$this->container->input->set('id', (int) $site->getId());

		// The task is CSRF protected. Supply the token the same way the real URL does, as `&<token>=1`.
		$this->container->input->set(
			$this->container->session->getCsrfToken()->getValue(),
			1
		);

		$controller = new Sites($this->container);

		try
		{
			$controller->connectionDoctor();

			$this->fail('Expected the Connection Doctor task to refuse a Self-serve owner in the manager mode');
		}
		catch (RuntimeException $e)
		{
			$this->assertSame(403, $e->getCode());
			$this->assertSame(
				$this->container->language->text('PANOPTICON_SITES_ERR_CONNECTION_DOCTOR_FORBIDDEN'),
				$e->getMessage(),
				'The refusal must come from the Connection Doctor access control, not the ownership check'
			);
		}
	}

	/**
	 * An unrecognised value must not silently fail open. The configuration validator coerces anything unexpected
	 * back to the default (`manager`), and the policy treats it the same, so this asserts the two layers agree.
	 */
	public function testUnknownModeFallsBackToTheDefault(): void
	{
		$this->setMode('this-is-not-a-valid-mode');

		$this->assertSame('manager', $this->container->appConfig->get('connection_doctor_access'));

		[, $site] = $this->makeActor('selfserve_owner');

		$this->assertFalse($this->isAllowed($site));
	}

	/**
	 * The legacy values pass the validator unchanged, so `.env` and `config.php` files written for 2.5 keep working.
	 */
	public function testLegacyValuesSurviveValidation(): void
	{
		foreach (['admin', 'own', 'super', 'manager', 'selfserve'] as $value)
		{
			$this->setMode($value);

			$this->assertSame($value, $this->container->appConfig->get('connection_doctor_access'));
		}
	}
}
