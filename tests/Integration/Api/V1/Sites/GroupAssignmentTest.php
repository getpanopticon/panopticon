<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Api\V1\Sites;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\V1\Site\Add;
use Akeeba\Panopticon\Controller\Api\V1\Site\Modify;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Through the API too, only Superusers may change a site's groups. Managers of the site and its Self-serve owner may
 * edit it, but not move it between groups.
 */
class GroupAssignmentTest extends AbstractApiIntegrationTestCase
{
	use AccessFixtures;

	private int $other;

	private int $existing;

	protected function setUp(): void
	{
		parent::setUp();

		$this->other    = $this->makeGroup(SiteRole::MANAGER);
		$this->existing = $this->makeGroup(SiteRole::MANAGER);
	}

	public static function apiPayloadProvider(): array
	{
		return [
			'groups'      => [fn(int $g) => ['groups' => [$g]]],
			'config key'  => [fn(int $g) => ['config' => ['config.groups' => [$g]]]],
			'whole node'  => [fn(int $g) => ['config' => ['config' => ['groups' => [$g]]]]],
			'emptied'     => [fn(int $g) => ['groups' => []]],
		];
	}

	/**
	 * The users who may edit the site but not change its groups.
	 */
	public static function editors(): array
	{
		$cases = [];

		foreach (self::apiPayloadProvider() as $name => [$payload])
		{
			foreach (['manager', 'selfserve-owner'] as $kind)
			{
				$cases["$name, $kind"] = [$payload, $kind];
			}
		}

		return $cases;
	}

	/**
	 * Create a site in the "existing" group, and log in as an editor of it.
	 *
	 * @return  int  The site ID
	 */
	private function siteFor(string $kind): int
	{
		if ($kind === 'manager')
		{
			$user = $this->makeAccessUser('plain', [$this->existing]);
			$site = $this->makeAccessSite(null, [$this->existing]);
		}
		else
		{
			$user = $this->makeAccessUser('selfserve');
			$site = $this->makeAccessSite((int) $user->getId(), [$this->existing]);
		}

		$this->loginAs((int) $user->getId());

		return (int) $site->getId();
	}

	#[DataProvider('editors')]
	public function testApiRefusesAGroupChangeWithoutSuperuser(\Closure $payload, string $kind): void
	{
		$siteId = $this->siteFor($kind);

		$this->setJsonRequestBody($payload($this->other));
		$response = $this->invokeHandler(Modify::class, ['id' => $siteId]);

		$this->assertSame(403, $response['status']);
		$this->assertSame('auth.forbidden', $response['body']['code']);
		$this->assertSame([$this->existing], $this->groupsOf($siteId));
	}

	/**
	 * Reading a site returns its groups, so a client posting them back unchanged must keep working.
	 */
	#[DataProvider('editorKinds')]
	public function testApiAcceptsTheUnchangedGroups(string $kind): void
	{
		$siteId = $this->siteFor($kind);

		$this->setJsonRequestBody(
			['name' => 'Renamed', 'groups' => [$this->existing], 'config' => ['config.groups' => [$this->existing]]]
		);
		$response = $this->invokeHandler(Modify::class, ['id' => $siteId]);

		$this->assertSame(200, $response['status']);
		$this->assertSame([$this->existing], $this->groupsOf($siteId));
	}

	public static function editorKinds(): array
	{
		return ['manager' => ['manager'], 'self-serve owner' => ['selfserve-owner']];
	}

	public function testApiCannotCreateASiteInAGroupWithoutSuperuser(): void
	{
		$user = (int) $this->makeAccessUser('selfserve', [$this->other])->getId();
		$url  = 'https://new-' . bin2hex(random_bytes(3)) . '.example/api';

		$this->loginAs($user);
		$this->setJsonRequestBody(['name' => 'New site', 'url' => $url, 'groups' => [$this->other]]);
		$response = $this->invokeHandler(Add::class);

		$this->assertSame(403, $response['status']);

		$db = $this->container->db;
		$this->assertSame(
			0, (int) $db->setQuery(
				$db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__sites'))->where(
					$db->quoteName('created_by') . ' = ' . $user
				)
			)->loadResult()
		);
	}

	public function testApiLetsSuperusersChooseGroups(): void
	{
		$admin  = $this->makeAccessUser('super');
		$site   = $this->makeAccessSite(null, []);
		$siteId = (int) $site->getId();

		$this->loginAs((int) $admin->getId());
		$this->setJsonRequestBody(['groups' => [$this->other]]);
		$response = $this->invokeHandler(Modify::class, ['id' => $siteId]);

		$this->assertSame(200, $response['status']);
		$this->assertSame([$this->other], $this->groupsOf($siteId));
	}

	private function groupsOf(int $siteId): array
	{
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->findOrFail($siteId);

		return array_map('intval', array_values((array) $site->getConfig()->get('config.groups', [])));
	}
}
