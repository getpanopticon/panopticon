<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Api\V1\Tasks;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\V1\Task\Add;
use Akeeba\Panopticon\Controller\Api\V1\Task\Modify;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;

/**
 * A non-super user who manages one site must not be able to point a task's `params.sites` at other sites, nor
 * impersonate another user through `params.initiating_user` (gh-1089 follow-up).
 */
class ParamsAuthorityTest extends AbstractApiIntegrationTestCase
{
	use AccessFixtures;

	private int $groupId;

	private int $ownSiteId;

	private int $otherSiteId;

	private int $adminId;

	private int $otherUserId;

	protected function setUp(): void
	{
		parent::setUp();

		$db = $this->container->db;
		$db->setQuery($db->getQuery(true)->delete($db->quoteName('#__tasks')))->execute();

		$this->groupId = $this->makeGroup(SiteRole::MANAGER);

		$super         = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->adminId = (int) $this->createUser(['parameters' => ['usergroups' => [$this->groupId]]])->getId();

		$this->ownSiteId   = $this->makeSite((int) $super->getId(), [$this->groupId]);
		$this->otherSiteId = $this->makeSite((int) $super->getId(), []);
		$this->otherUserId = (int) $super->getId();
	}

	private function makeSite(int $actorId, array $groups): int
	{
		$manager  = $this->container->userManager;
		$property = (new \ReflectionObject($manager))->getProperty('currentUser');
		$previous = $manager->getUser();
		$property->setValue($manager, $manager->getUser($actorId));

		try
		{
			$suffix = bin2hex(random_bytes(3));

			/** @var Site $site */
			$site = $this->container->mvcFactory->makeTempModel('Site');
			$site->save(
				[
					'name'    => 'Site ' . $suffix,
					'url'     => 'https://test-' . $suffix . '.example/',
					'enabled' => 1,
					'config'  => json_encode(['config' => ['groups' => $groups]]),
				]
			);

			return (int) $site->getId();
		}
		finally
		{
			$property->setValue($manager, $previous);
		}
	}

	private function storedParams(int $taskId): array
	{
		$db  = $this->container->db;
		$raw = $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName('params'))
				->from($db->quoteName('#__tasks'))
				->where($db->quoteName('id') . ' = ' . $taskId)
		)->loadResult();

		return json_decode((string) $raw, true) ?: [];
	}

	private function add(array $params): array
	{
		$this->loginAs($this->adminId);
		$this->setJsonRequestBody(
			[
				'site_id'         => $this->ownSiteId,
				'type'            => 'extensioninstall',
				'cron_expression' => '@daily',
				'params'          => $params,
			]
		);

		return $this->invokeHandler(Add::class);
	}

	/**
	 * `file` is a path on this server which gets sent to the site and then deleted. Only the upload form may set it.
	 */
	public function testAddRejectsAServerFilePath(): void
	{
		$response = $this->add(['sites' => [$this->ownSiteId], 'file' => '/etc/passwd']);

		$this->assertSame(403, $response['status']);
		$this->assertSame('auth.forbidden', $response['body']['code']);
	}

	public static function serverWideTypeProvider(): array
	{
		return [
			['joomlaupdatedirector'], ['wordpressupdatedirector'], ['extensionupdatesdirector'],
			['pluginupdatesdirector'], ['refreshsiteinfo'], ['databasebackup'], ['sendmail'],
		];
	}

	/**
	 * These types ignore the task's site: they act on other sites, or on Panopticon itself.
	 *
	 * @dataProvider serverWideTypeProvider
	 */
	public function testOnlySuperUsersMayAddServerWideTasks(string $type): void
	{
		$body = ['site_id' => $this->ownSiteId, 'type' => $type, 'cron_expression' => '@daily'];

		$this->loginAs($this->adminId);
		$this->setJsonRequestBody($body);
		$response = $this->invokeHandler(Add::class);

		$this->assertSame(403, $response['status']);
		$this->assertSame('auth.forbidden', $response['body']['code']);

		$this->loginAs($this->otherUserId);
		$this->setJsonRequestBody($body);

		$this->assertSame(201, $this->invokeHandler(Add::class)['status']);
	}

	public function testATaskCannotBeTurnedIntoAServerWideOne(): void
	{
		$taskId = (int) $this->add([])['body']['data']['id'];

		$this->setJsonRequestBody(['type' => 'joomlaupdatedirector']);

		$this->assertSame(403, $this->invokeHandler(Modify::class, ['id' => $taskId])['status']);
	}

	public function testAServerWideTaskOnTheUsersSiteCannotBeChanged(): void
	{
		$this->loginAs($this->otherUserId);
		$this->setJsonRequestBody(
			['site_id' => $this->ownSiteId, 'type' => 'joomlaupdatedirector', 'cron_expression' => '@daily']
		);
		$taskId = (int) $this->invokeHandler(Add::class)['body']['data']['id'];

		$this->loginAs($this->adminId);
		$this->setJsonRequestBody(['params' => ['force' => true]]);

		$this->assertSame(403, $this->invokeHandler(Modify::class, ['id' => $taskId])['status']);
	}

	/**
	 * Changing only the schedule must not set running what the user could not have asked for.
	 */
	public function testStoredParamsAreCheckedWhenATaskIsChanged(): void
	{
		$taskId = $this->superTask(['sites' => [$this->ownSiteId, $this->otherSiteId], 'url' => 'https://x.test/a.zip']);

		$this->loginAs($this->adminId);
		$this->setJsonRequestBody(['enabled' => true, 'cron_expression' => '* * * * *']);
		$response = $this->invokeHandler(Modify::class, ['id' => $taskId]);

		$this->assertSame(403, $response['status']);
		$this->assertSame([$this->ownSiteId, $this->otherSiteId], $this->storedParams($taskId)['sites']);
	}

	public function testATaskChangedByAUserInstallsUnderTheirName(): void
	{
		$taskId = $this->superTask(['sites' => [$this->ownSiteId], 'url' => 'https://x.test/a.zip']);

		$this->loginAs($this->adminId);
		$this->setJsonRequestBody(['enabled' => true]);

		$this->assertSame(200, $this->invokeHandler(Modify::class, ['id' => $taskId])['status']);
		$this->assertSame($this->adminId, $this->storedParams($taskId)['initiating_user']);
		$this->assertSame('https://x.test/a.zip', $this->storedParams($taskId)['url']);
	}

	private function superTask(array $params): int
	{
		$this->loginAs($this->otherUserId);
		$this->setJsonRequestBody(
			[
				'site_id'         => $this->ownSiteId,
				'type'            => 'extensioninstall',
				'cron_expression' => '@daily',
				'enabled'         => false,
				'params'          => $params,
			]
		);

		return (int) $this->invokeHandler(Add::class)['body']['data']['id'];
	}

	public function testAddRejectsSitesTheUserDoesNotManage(): void
	{
		$response = $this->add(['sites' => [$this->ownSiteId, $this->otherSiteId]]);

		$this->assertSame(403, $response['status']);
		$this->assertSame('auth.forbidden', $response['body']['code']);
	}

	/**
	 * A Viewer of a site may not make a task which acts on it.
	 */
	public function testAViewerCannotTargetTheirSite(): void
	{
		$viewerGroup = $this->makeGroup(SiteRole::VIEWER);
		$siteId      = $this->makeSite($this->otherUserId, [$viewerGroup]);
		$viewerId    = (int) $this->makeAccessUser('plain', [$viewerGroup])->getId();

		$this->loginAs($viewerId);
		$this->setJsonRequestBody(
			['site_id' => $siteId, 'type' => 'extensioninstall', 'cron_expression' => '@daily', 'params' => ['sites' => [$siteId]]]
		);

		$this->assertSame(403, $this->invokeHandler(Add::class)['status']);

		// Nor may a Manager of one site use a site they only view
		$mixedId = (int) $this->makeAccessUser('plain', [$viewerGroup, $this->groupId])->getId();
		$this->loginAs($mixedId);
		$this->setJsonRequestBody(
			[
				'site_id'         => $this->ownSiteId,
				'type'            => 'extensioninstall',
				'cron_expression' => '@daily',
				'params'          => ['sites' => [$this->ownSiteId, $siteId]],
			]
		);

		$this->assertSame(403, $this->invokeHandler(Add::class)['status']);
	}

	public function testAddRejectsSitesGivenAsJsonString(): void
	{
		$response = $this->add(['sites' => json_encode([$this->otherSiteId])]);

		$this->assertSame(403, $response['status']);
	}

	public function testAddAcceptsOwnSitesAndForcesInitiatingUser(): void
	{
		$response = $this->add(['sites' => [$this->ownSiteId], 'initiating_user' => $this->otherUserId]);

		$this->assertSame(201, $response['status']);

		$stored = $this->storedParams((int) $response['body']['data']['id']);
		$this->assertEquals([$this->ownSiteId], $stored['sites']);
		$this->assertSame($this->adminId, (int) $stored['initiating_user']);
	}

	public function testSuperUserMayTargetAnySiteAndUser(): void
	{
		$this->loginAs($this->otherUserId);
		$this->setJsonRequestBody(
			[
				'site_id'         => $this->ownSiteId,
				'type'            => 'extensioninstall',
				'cron_expression' => '@daily',
				'params'          => ['sites' => [$this->otherSiteId], 'initiating_user' => $this->adminId],
			]
		);

		$response = $this->invokeHandler(Add::class);

		$this->assertSame(201, $response['status']);
		$stored = $this->storedParams((int) $response['body']['data']['id']);
		$this->assertEquals([$this->otherSiteId], $stored['sites']);
		$this->assertSame($this->adminId, (int) $stored['initiating_user']);
	}

	public function testModifyRejectsSitesTheUserDoesNotManage(): void
	{
		$created = $this->add(['sites' => [$this->ownSiteId]]);
		$id      = (int) $created['body']['data']['id'];

		$this->setJsonRequestBody(['params' => ['sites' => [$this->otherSiteId]]]);
		$response = $this->invokeHandler(Modify::class, ['id' => $id]);

		$this->assertSame(403, $response['status']);
		$this->assertEquals([$this->ownSiteId], $this->storedParams($id)['sites']);
	}

	public function testModifyForcesInitiatingUser(): void
	{
		$created = $this->add(['sites' => [$this->ownSiteId]]);
		$id      = (int) $created['body']['data']['id'];

		$this->setJsonRequestBody(
			['params' => ['sites' => [$this->ownSiteId], 'initiating_user' => $this->otherUserId]]
		);
		$response = $this->invokeHandler(Modify::class, ['id' => $id]);

		$this->assertSame(200, $response['status']);
		$this->assertSame($this->adminId, (int) $this->storedParams($id)['initiating_user']);
	}
}
