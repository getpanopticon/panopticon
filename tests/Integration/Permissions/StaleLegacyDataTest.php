<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\GroupList;
use Akeeba\Panopticon\CliCommand\UserConfigSet;
use Akeeba\Panopticon\Controller\Api\V1\Site\Add;
use Akeeba\Panopticon\Controller\Api\V1\Site\CmsUpdate;
use Akeeba\Panopticon\Controller\Api\V1\Site\Get;
use Akeeba\Panopticon\Controller\Api\V1\Site\Modify;
use Akeeba\Panopticon\Controller\Api\V1\Site\Refresh;
use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Library\Mcp\Tool\GetSite;
use Akeeba\Panopticon\Library\Mcp\Tool\ScheduleCmsUpdate;
use Akeeba\Panopticon\Library\Notification\RecipientResolver;
use Akeeba\Panopticon\Library\Permissions\RemovedPrivileges;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Task\ExtensionInstall;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\SiteViewAccessFixtures;
use Awf\Input\Input;
use Awf\Registry\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Stale legacy data is inert (gh-1131).
 *
 * A group row may still hold the old `privileges` column, and a user's stored parameters may still hold the old
 * `acl.panopticon.*` keys (a restored backup, an old `user:config:set`, a downgrade of the role in the Groups form).
 * Since 2.6.0 none of it grants anything. This is checked through the real entry point of every surface: the web ACL,
 * the JSON API, the MCP tools, the task authority check, the email audience and the CLI.
 *
 * This file is allowed to name the removed privileges (see RemovedPrivilegeNamesTest).
 */
class StaleLegacyDataTest extends AbstractApiIntegrationTestCase
{
	use SiteViewAccessFixtures;

	private const STALE_GROUP_PRIVILEGES = '["panopticon.view","panopticon.run","panopticon.admin"]';

	private const DENIED = 'The initiating user is not allowed to install extensions on this site.';

	private mixed $originalSuperuserSiteEmails = null;

	protected function setUp(): void
	{
		parent::setUp();

		$this->originalSuperuserSiteEmails = $this->container->appConfig->get('superuser_site_emails', true);
		$this->container->appConfig->set('superuser_site_emails', false);
	}

	protected function tearDown(): void
	{
		$this->container->appConfig->set('superuser_site_emails', $this->originalSuperuserSiteEmails);

		parent::tearDown();

		$this->purgeCommittedAccessFixtures();
	}

	public static function scenarioProvider(): array
	{
		return [
			'viewer group still holding view+run+admin'  => ['viewer-group', true, false, true],
			'role none group still holding the same'     => ['none-group', false, false, false],
			'plain user holding all five old user keys'  => ['plain-user', false, false, false],
			'plain owner holding all five old user keys' => ['plain-owner', false, false, false],
		];
	}

	/**
	 * Build the scenario and log the user in.
	 *
	 * @return  array{userId: int, siteId: int, groupId: int|null}
	 */
	private function buildScenario(string $scenario): array
	{
		$groupId = null;
		$stale   = array_fill_keys(
			array_map(fn(string $name) => 'acl.' . $name, RemovedPrivileges::NAMES), true
		);

		if ($scenario === 'viewer-group' || $scenario === 'none-group')
		{
			// site_emails on, to prove a role of none overrides it
			$groupId = $this->makeGroup(
				$scenario === 'viewer-group' ? SiteRole::VIEWER : SiteRole::NONE, false, true
			);

			$db = $this->container->db;
			$db->setQuery(
				'UPDATE ' . $db->quoteName('#__groups') . ' SET ' . $db->quoteName('privileges') . ' = '
				. $db->quote(self::STALE_GROUP_PRIVILEGES) . ' WHERE ' . $db->quoteName('id') . ' = ' . (int) $groupId
			)->execute();

			$userId = (int) $this->makeAccessUser('plain', [$groupId])->getId();
			$siteId = (int) $this->makeAccessSite(null, [$groupId], ['config' => ['apiKey' => 'SECRET-APIKEY']])->getId();
		}
		else
		{
			$userId = (int) $this->createUser(['parameters' => $stale])->getId();
			$other  = $this->makeGroup(SiteRole::MANAGER);
			$ownerId = $scenario === 'plain-owner' ? $userId : null;
			$siteId = (int) $this->makeAccessSite($ownerId, [$other], ['config' => ['apiKey' => 'SECRET-APIKEY']])->getId();
		}

		$this->stubRefreshTasks();
		$this->loginAs($userId);

		return ['userId' => $userId, 'siteId' => $siteId, 'groupId' => $groupId];
	}

	private function aclAllows(string $task, ?int $siteId): bool
	{
		$originalInput = $this->container->input;
		$input         = ['view' => 'sites', 'task' => $task];

		if ($siteId !== null)
		{
			$input['id'] = $siteId;
		}

		$newInput = new Input($input);

		unset($this->container['input']);
		$this->container['input'] = fn() => $newInput;

		try
		{
			$controller = new Sites($this->container);

			return (bool) (new \ReflectionMethod($controller, 'hasAccess'))->invoke($controller, $task, 'sites');
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $originalInput;
		}
	}

	private function mcpRefused(string $tool, int $siteId): bool
	{
		try
		{
			(new $tool($this->container))(site_id: $siteId);
		}
		catch (\RuntimeException $e)
		{
			return str_starts_with($e->getMessage(), 'You do not have permission to access site');
		}

		return false;
	}

	#[DataProvider('scenarioProvider')]
	public function testWebAclIgnoresStaleData(string $scenario, bool $view, bool $manage, bool $inAudience): void
	{
		['siteId' => $siteId] = $this->buildScenario($scenario);

		$this->assertSame($view, $this->aclAllows('refreshSiteInformation', $siteId), 'reload');
		$this->assertFalse($this->aclAllows('scheduleJoomlaUpdate', $siteId), 'manage');
		$this->assertFalse($this->aclAllows('akeebaBackupEnqueue', $siteId), 'manage (backup)');
		$this->assertFalse($this->aclAllows('remove', $siteId), 'delete');
		$this->assertFalse($this->aclAllows('publish', $siteId), 'publish');
		$this->assertFalse($this->aclAllows('add', null), 'add');
	}

	#[DataProvider('scenarioProvider')]
	public function testJsonApiIgnoresStaleData(string $scenario, bool $view, bool $manage, bool $inAudience): void
	{
		['siteId' => $siteId] = $this->buildScenario($scenario);

		$response = $this->invokeHandler(Get::class, ['id' => $siteId]);
		$this->assertSame($view ? 200 : 403, $response['status'], 'get site');

		if ($view)
		{
			$this->assertStringNotContainsString('SECRET-APIKEY', $response['raw'], 'A Viewer never sees the secrets');
		}

		$this->assertSame(
			$view ? 200 : 403, $this->invokeHandler(Refresh::class, ['id' => $siteId])['status'], 'refresh'
		);
		$this->assertSame(403, $this->invokeHandler(CmsUpdate::class, ['id' => $siteId])['status'], 'CMS update');

		$this->setJsonRequestBody(['name' => 'Renamed ' . bin2hex(random_bytes(3))]);
		$this->assertSame(403, $this->invokeHandler(Modify::class, ['id' => $siteId])['status'], 'modify');

		$this->setJsonRequestBody(
			['name' => 'New ' . bin2hex(random_bytes(3)), 'url' => 'https://new-' . bin2hex(random_bytes(3)) . '.example.test/api']
		);
		$this->assertSame(403, $this->invokeHandler(Add::class)['status'], 'add');
	}

	#[DataProvider('scenarioProvider')]
	public function testMcpToolsIgnoreStaleData(string $scenario, bool $view, bool $manage, bool $inAudience): void
	{
		['siteId' => $siteId] = $this->buildScenario($scenario);

		$this->assertSame($view, !$this->mcpRefused(GetSite::class, $siteId), 'get_site');
		$this->assertTrue($this->mcpRefused(ScheduleCmsUpdate::class, $siteId), 'schedule_cms_update');
	}

	#[DataProvider('scenarioProvider')]
	public function testTaskAuthorityIgnoresStaleData(string $scenario, bool $view, bool $manage, bool $inAudience): void
	{
		['userId' => $userId, 'siteId' => $siteId] = $this->buildScenario($scenario);

		$task         = new \stdClass();
		$task->params = new Registry(['sites' => [$siteId], 'initiating_user' => $userId]);
		$storage      = new Registry();

		(new ExtensionInstall($this->container))($task, $storage);

		$this->assertSame(self::DENIED, ((array) $storage->get('results')[$siteId])['message']);
	}

	#[DataProvider('scenarioProvider')]
	public function testEmailAudienceIgnoresStaleData(string $scenario, bool $view, bool $manage, bool $inAudience): void
	{
		['userId' => $userId, 'siteId' => $siteId] = $this->buildScenario($scenario);

		$ids = (new RecipientResolver())->resolveUserIds(new Registry(['audience' => 'site']), $siteId);

		$this->assertSame($inAudience, in_array($userId, $ids, true));
	}

	#[DataProvider('scenarioProvider')]
	public function testPolicyAndPrivilegeLookupsIgnoreStaleData(string $scenario, bool $view, bool $manage, bool $inAudience): void
	{
		['userId' => $userId, 'siteId' => $siteId] = $this->buildScenario($scenario);

		$user = $this->container->userManager->getUser($userId);
		$site = $this->container->mvcFactory->makeTempModel('Site')->findOrFail($siteId);

		$this->assertSame($view, $user->canViewSite($site));
		$this->assertFalse($user->canManageSite($site));
		$this->assertFalse($user->canPublishSite($site));
		$this->assertFalse($user->canAddSites());
		$this->assertFalse($user->isSuperUser());
		$this->assertFalse($user->isSelfServe());
		$this->assertFalse($user->canManageAnySite());

		foreach (RemovedPrivileges::NAMES as $name)
		{
			$this->assertFalse($user->getPrivilege($name), $name);
		}
	}

	public function testCliShowsTheRoleNotTheStalePrivileges(): void
	{
		$viewer = $this->makeGroup(SiteRole::VIEWER);
		$none   = $this->makeGroup(SiteRole::NONE);
		$db     = $this->container->db;

		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__groups') . ' SET ' . $db->quoteName('privileges') . ' = '
			. $db->quote(self::STALE_GROUP_PRIVILEGES) . ' WHERE ' . $db->quoteName('id') . ' IN (' . $viewer . ',' . $none . ')'
		)->execute();

		$list = $this->makeTester(new GroupList(), 'group:list');
		$this->assertSame(Command::SUCCESS, $list->execute(['--format' => 'json', '--search' => 'Access group'], ['interactive' => false]));

		$rows = [];

		foreach (json_decode($list->getDisplay(), true) ?: [] as $row)
		{
			$rows[(int) $row['id']] = $row;
		}

		$this->assertSame('viewer', $rows[$viewer]['role'] ?? null);
		$this->assertSame('none', $rows[$none]['role'] ?? null);
		$this->assertArrayNotHasKey('privileges', $rows[$viewer] ?? []);
	}

	public function testCliWrittenOldUserKeysGrantNothing(): void
	{
		$userId = (int) $this->makeAccessUser('plain')->getId();
		$siteId = (int) $this->makeAccessSite(null, [$this->makeGroup(SiteRole::MANAGER)])->getId();

		foreach (RemovedPrivileges::NAMES as $name)
		{
			$tester = $this->makeTester(new UserConfigSet(), 'user:config:set');
			$this->assertSame(
				Command::SUCCESS,
				$tester->execute(['id' => (string) $userId, 'key' => 'acl.' . $name, 'value' => '1'], ['interactive' => false]),
				$tester->getDisplay()
			);
		}

		$user = $this->container->userManager->getUser($userId);

		$this->assertTrue((bool) $user->getParameters()->get('acl.panopticon.admin'), 'The stale key really is stored');
		$this->assertFalse($user->canViewSite($siteId));
		$this->assertFalse($user->canManageSite($siteId));
		$this->assertFalse($user->canAddSites());
		$this->assertFalse($user->isSuperUser());
	}

	private function makeTester(Command $command, string $name): CommandTester
	{
		$application = new Application('Akeeba Panopticon CLI', 'test');
		$application->setAutoExit(false);
		$application->add($command);

		return new CommandTester($application->find($name));
	}
}
