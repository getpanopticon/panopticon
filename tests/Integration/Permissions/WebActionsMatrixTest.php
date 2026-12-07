<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Input\Input;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The actions on a site in the web interface, for every row of the access matrix.
 *
 * - `refreshSiteInformation` follows `reload`; `scheduleJoomlaUpdate`, `edit` and `save` of an existing site follow
 *   `manage`; `remove` follows `delete`; `publish` and `unpublish` follow `publish`; `add` follows `addsite`.
 * - Saving a site never changes its groups unless the user may `assign`, nor its published state unless they may
 *   `publish`. Batch changes groups only for `assign`.
 */
class WebActionsMatrixTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	public static function matrixProvider(): array
	{
		return AccessMatrix::rows();
	}

	protected function tearDown(): void
	{
		parent::tearDown();

		$this->purgeCommittedAccessFixtures();
	}

	/**
	 * Does the controller's ACL let the current user run the task on the site?
	 */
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

	private function row(string $kind, string $ownership, string $attached, string $allSites): string
	{
		return sprintf('[%s, %s site, attached: %s, all-sites: %s]', $kind, $ownership, $attached, $allSites);
	}

	#[DataProvider('matrixProvider')]
	public function testAclFollowsTheMatrix(
		string $kind, string $ownership, string $attached, string $allSites, array $expected
	): void
	{
		$fixture = $this->setUpMatrixRow(
			['kind' => $kind, 'ownership' => $ownership, 'attached' => $attached, 'allsites' => $allSites]
		);
		$siteId = (int) $fixture['site']->getId();
		$row    = $this->row($kind, $ownership, $attached, $allSites);

		$this->assertSame($expected['reload'], $this->aclAllows('refreshSiteInformation', $siteId), "$row reload");
		$this->assertSame($expected['reload'], $this->aclAllows('refreshExtensionsInformation', $siteId), "$row reload extensions");
		$this->assertSame($expected['manage'], $this->aclAllows('scheduleJoomlaUpdate', $siteId), "$row manage");
		$this->assertSame($expected['manage'], $this->aclAllows('akeebaBackupEnqueue', $siteId), "$row manage (backup)");
		$this->assertSame($expected['delete'], $this->aclAllows('remove', $siteId), "$row delete");
		$this->assertSame($expected['publish'], $this->aclAllows('publish', $siteId), "$row publish");
		$this->assertSame($expected['publish'], $this->aclAllows('unpublish', $siteId), "$row unpublish");
		$this->assertSame($expected['addsite'], $this->aclAllows('add', null), "$row add");
	}

	#[DataProvider('matrixProvider')]
	public function testControllerDecisionsFollowTheMatrix(
		string $kind, string $ownership, string $attached, string $allSites, array $expected
	): void
	{
		$fixture = $this->setUpMatrixRow(
			['kind' => $kind, 'ownership' => $ownership, 'attached' => $attached, 'allsites' => $allSites]
		);
		$row        = $this->row($kind, $ownership, $attached, $allSites);
		$controller = new Sites($this->container);
		$site       = $fixture['site'];

		$canAddEditOrSave = new \ReflectionMethod($controller, 'canAddEditOrSave');
		$canSchedule      = new \ReflectionMethod($controller, 'canScheduleUpdateForSite');
		$onBeforeAdd      = new \ReflectionMethod($controller, 'onBeforeAdd');
		$newSite          = $this->container->mvcFactory->makeTempModel('Site');

		$this->assertSame($expected['manage'], $canAddEditOrSave->invoke($controller, $site), "$row edit");
		$this->assertSame($expected['manage'], $canAddEditOrSave->invoke($controller, $site, true), "$row save");
		$this->assertSame($expected['manage'], $canSchedule->invoke($controller, $site), "$row schedule extension update");
		$this->assertSame($expected['addsite'], $canAddEditOrSave->invoke($controller, $newSite, true), "$row save a new site");
		$this->assertSame($expected['addsite'], (bool) $onBeforeAdd->invoke($controller), "$row add");
	}

	/**
	 * Make the site's stored configuration carry the API key the form sends back, so that saving it does not test
	 * the connection.
	 */
	private function setApiKey(int $siteId): void
	{
		$db     = $this->container->db;
		$config = json_decode((string) $db->setQuery(
			$db->getQuery(true)->select($db->quoteName('config'))->from($db->quoteName('#__sites'))
				->where($db->quoteName('id') . ' = ' . $siteId)
		)->loadResult(), true) ?: [];

		$config['config']['apiKey'] = 'abc123';

		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName('#__sites'))
				->set($db->quoteName('config') . ' = ' . $db->quote(json_encode($config)))
				->where($db->quoteName('id') . ' = ' . $siteId)
		)->execute();
	}

	private function load(int $siteId): object
	{
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->findOrFail($siteId);

		return $site;
	}

	private function groupsOf(int $siteId): array
	{
		return array_map('intval', array_values((array) $this->load($siteId)->getConfig()->get('config.groups', [])));
	}

	#[DataProvider('matrixProvider')]
	public function testSavingKeepsGroupsAndPublicationUnlessAllowed(
		string $kind, string $ownership, string $attached, string $allSites, array $expected
	): void
	{
		if (!$expected['manage'])
		{
			$this->addToAssertionCount(1);

			return;
		}

		$fixture  = $this->setUpMatrixRow(
			['kind' => $kind, 'ownership' => $ownership, 'attached' => $attached, 'allsites' => $allSites]
		);
		$siteId   = (int) $fixture['site']->getId();
		$row      = $this->row($kind, $ownership, $attached, $allSites);
		$before   = $this->groupsOf($siteId);
		$newGroup = $this->makeGroup(SiteRole::VIEWER);
		$this->setApiKey($siteId);

		// Change the groups and unpublish the site, in one go
		$this->dispatch(
			Sites::class, 'save',
			[
				'view'     => 'sites',
				'id'       => $siteId,
				'name'     => 'Saved by the matrix',
				'url'      => $this->load($siteId)->url,
				'apiToken' => 'abc123',
				'enabled'  => '0',
				'groups'   => [$newGroup],
			]
		);

		$site = $this->load($siteId);

		$this->assertSame('Saved by the matrix', $site->name, "$row the form was not saved");
		$this->assertSame($expected['assign'] ? [$newGroup] : $before, $this->groupsOf($siteId), "$row groups");
		$this->assertSame($expected['publish'] ? 0 : 1, (int) $site->enabled, "$row published");
	}

	#[DataProvider('matrixProvider')]
	public function testBatchChangesGroupsOnlyForAssign(
		string $kind, string $ownership, string $attached, string $allSites, array $expected
	): void
	{
		$fixture  = $this->setUpMatrixRow(
			['kind' => $kind, 'ownership' => $ownership, 'attached' => $attached, 'allsites' => $allSites]
		);
		$siteId   = (int) $fixture['site']->getId();
		$row      = $this->row($kind, $ownership, $attached, $allSites);
		$before   = $this->groupsOf($siteId);
		$newGroup = $this->makeGroup(SiteRole::VIEWER);

		try
		{
			$this->dispatch(Sites::class, 'batch', ['view' => 'sites', 'cid' => [$siteId], 'groups' => [$newGroup]]);
		}
		catch (AccessDenied)
		{
			// A guest never gets this far
		}

		$expectedGroups = $expected['assign'] ? array_values(array_unique(array_merge($before, [$newGroup]))) : $before;

		$this->assertEqualsCanonicalizing($expectedGroups, $this->groupsOf($siteId), "$row batch groups");
	}

	public function testNoViewOtherThanSitesUsesAPerSiteToken(): void
	{
		$perSite  = ['view', 'manage', 'publish'];
		$defaults = (new \ReflectionClass(Sites::class))->getProperty('aclChecks')->getDefaultValue();

		$this->assertNotEmpty($defaults);

		foreach ($defaults as $view => $tasks)
		{
			if (in_array($view, ['sites', 'site'], true))
			{
				continue;
			}

			foreach ($tasks as $task => $tokens)
			{
				$this->assertSame([], array_intersect($tokens, $perSite), "View $view, task $task uses a per-site token");
			}
		}
	}

	public function testPerSiteTokenWithoutASiteIsDenied(): void
	{
		// A view other than `sites` has no site to evaluate a per-site token against: fail closed, even for a Superuser
		$this->accessLoginAs((int) $this->makeAccessUser('super')->getId());

		$controller = new class($this->container) extends \Akeeba\Panopticon\Controller\Main {
			public function __construct($container)
			{
				parent::__construct($container);
				$this->aclChecks = ['main' => ['*' => ['manage'], 'perview' => ['view'], 'publishit' => ['publish']]];
			}

			public function check(string $task): bool
			{
				return $this->hasAccess($task, 'main');
			}
		};

		$this->assertFalse($controller->check('anything'));
		$this->assertFalse($controller->check('perview'));
		$this->assertFalse($controller->check('publishit'));
	}
}
