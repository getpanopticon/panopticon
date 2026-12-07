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
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;

/**
 * Through the API too, only global administrators may change a site's groups.
 */
class GroupAssignmentTest extends AbstractApiIntegrationTestCase
{
	private int $power;

	private int $existing;

	protected function setUp(): void
	{
		parent::setUp();

		$this->power    = $this->createGroup(['panopticon.view', 'panopticon.admin', 'panopticon.run']);
		$this->existing = $this->createGroup(['panopticon.view', 'panopticon.admin']);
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
	 * @dataProvider apiPayloadProvider
	 */
	public function testApiRefusesAGroupChangeWithoutGlobalAdmin(\Closure $payload): void
	{
		$owner  = $this->owner();
		$siteId = $this->site($owner, [$this->existing]);

		$this->loginAs($owner);
		$this->setJsonRequestBody($payload($this->power));
		$response = $this->invokeHandler(Modify::class, ['id' => $siteId]);

		$this->assertSame(403, $response['status']);
		$this->assertSame('auth.forbidden', $response['body']['code']);
		$this->assertSame([$this->existing], $this->groupsOf($siteId));
	}

	/**
	 * Reading a site returns its groups, so a client posting them back unchanged must keep working.
	 */
	public function testApiAcceptsTheUnchangedGroups(): void
	{
		$owner  = $this->owner();
		$siteId = $this->site($owner, [$this->existing]);

		$this->loginAs($owner);
		$this->setJsonRequestBody(
			['name' => 'Renamed', 'groups' => [$this->existing], 'config' => ['config.groups' => [$this->existing]]]
		);
		$response = $this->invokeHandler(Modify::class, ['id' => $siteId]);

		$this->assertSame(200, $response['status']);
		$this->assertSame([$this->existing], $this->groupsOf($siteId));
	}

	public function testApiCannotCreateASiteInAGroupWithoutGlobalAdmin(): void
	{
		$user = (int) $this->createUser(
			[
				'parameters' => [
					'acl.panopticon.addown'  => 1,
					'acl.panopticon.editown' => 1,
					'usergroups'             => [$this->power],
				],
			]
		)->getId();
		$url  = 'https://new-' . bin2hex(random_bytes(3)) . '.example/api';

		$this->loginAs($user);
		$this->setJsonRequestBody(['name' => 'New site', 'url' => $url, 'groups' => [$this->power]]);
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

	public function testApiLetsGlobalAdministratorsChooseGroups(): void
	{
		$admin  = (int) $this->createUser(['parameters' => ['acl.panopticon.admin' => 1]])->getId();
		$siteId = $this->site($admin, []);

		$this->loginAs($admin);
		$this->setJsonRequestBody(['groups' => [$this->power]]);
		$response = $this->invokeHandler(Modify::class, ['id' => $siteId]);

		$this->assertSame(200, $response['status']);
		$this->assertSame([$this->power], $this->groupsOf($siteId));
	}

	private function owner(): int
	{
		return (int) $this->createUser(
			['parameters' => ['acl.panopticon.editown' => 1, 'usergroups' => [$this->power]]]
		)->getId();
	}

	private function site(int $ownerId, array $groups): int
	{
		$creator = (int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId();
		$this->loginAs($creator);

		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save(
			[
				'name'       => 'Grouped site',
				'url'        => 'https://site-' . bin2hex(random_bytes(3)) . '.example/api',
				'enabled'    => 1,
				'created_by' => $ownerId,
				'config'     => json_encode(['config' => ['groups' => $groups]]),
			]
		);

		return (int) $site->getId();
	}

	private function groupsOf(int $siteId): array
	{
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->findOrFail($siteId);

		return array_map('intval', array_values((array) $site->getConfig()->get('config.groups', [])));
	}

	private function createGroup(array $privileges): int
	{
		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->insert($db->quoteName('#__groups'))
				->columns([$db->quoteName('title'), $db->quoteName('privileges')])
				->values(
					$db->quote('Group ' . bin2hex(random_bytes(4))) . ', ' . $db->quote(json_encode($privileges))
				)
		)->execute();

		return (int) $db->insertid();
	}
}
