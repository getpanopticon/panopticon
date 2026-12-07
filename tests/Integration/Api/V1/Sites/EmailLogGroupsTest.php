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
 * The groups which receive the log files follow the same rule through the API as in the site form: anybody but a
 * Superuser can only choose among the site's own groups, and what a Superuser stored beyond them is kept.
 */
class EmailLogGroupsTest extends AbstractApiIntegrationTestCase
{
	use AccessFixtures;

	private int $siteGroup;

	private int $foreignGroup;

	protected function setUp(): void
	{
		parent::setUp();

		$this->siteGroup    = $this->makeGroup(SiteRole::MANAGER);
		$this->foreignGroup = $this->makeGroup(SiteRole::VIEWER);
	}

	protected function tearDown(): void
	{
		parent::tearDown();

		$this->purgeCommittedAccessFixtures();
	}

	/**
	 * The ways a payload can name the key.
	 */
	public static function payloadShapes(): array
	{
		return [
			'flat key'    => [fn(array $g, int $own) => ['config' => ['config.core_update.email_log_groups' => $g]]],
			// Replaces the whole node: the site's groups must be sent along, or the request is refused
			'nested node' => [
				fn(array $g, int $own) => ['config' => ['config' => ['groups' => [$own], 'core_update' => ['email_log_groups' => $g]]]],
			],
			'core_update' => [fn(array $g, int $own) => ['config' => ['config.core_update' => ['email_log_groups' => $g]]]],
		];
	}

	#[DataProvider('payloadShapes')]
	public function testManagerCannotStoreAForeignGroup(\Closure $shape): void
	{
		$manager = (int) $this->makeAccessUser('plain', [$this->siteGroup])->getId();
		$siteId  = (int) $this->makeAccessSite(null, [$this->siteGroup])->getId();

		$this->loginAs($manager);
		$this->setJsonRequestBody($shape([$this->siteGroup, $this->foreignGroup], $this->siteGroup));
		$response = $this->invokeHandler(Modify::class, ['id' => $siteId]);

		$this->assertSame(200, $response['status']);
		$this->assertSame([$this->siteGroup], $this->logGroupsOf($siteId));
		$this->assertSame([$this->siteGroup], $this->groupsOf($siteId));
	}

	#[DataProvider('payloadShapes')]
	public function testManagerKeepsTheGroupsASuperuserStored(\Closure $shape): void
	{
		$manager = (int) $this->makeAccessUser('plain', [$this->siteGroup])->getId();
		$siteId  = (int) $this->makeAccessSite(
			null, [$this->siteGroup], ['config' => ['core_update' => ['email_log_groups' => [$this->foreignGroup]]]]
		)->getId();

		$this->loginAs($manager);
		$this->setJsonRequestBody($shape([$this->siteGroup], $this->siteGroup));
		$response = $this->invokeHandler(Modify::class, ['id' => $siteId]);

		$this->assertSame(200, $response['status']);
		$this->assertEqualsCanonicalizing([$this->siteGroup, $this->foreignGroup], $this->logGroupsOf($siteId));
	}

	public function testManagerRenamingTheSiteKeepsTheStoredGroups(): void
	{
		$manager = (int) $this->makeAccessUser('plain', [$this->siteGroup])->getId();
		$siteId  = (int) $this->makeAccessSite(
			null, [$this->siteGroup], ['config' => ['core_update' => ['email_log_groups' => [$this->foreignGroup]]]]
		)->getId();

		$this->loginAs($manager);
		$this->setJsonRequestBody(['name' => 'Renamed']);
		$response = $this->invokeHandler(Modify::class, ['id' => $siteId]);

		$this->assertSame(200, $response['status']);
		$this->assertSame([$this->foreignGroup], $this->logGroupsOf($siteId));
	}

	#[DataProvider('payloadShapes')]
	public function testSuperuserCanStoreAForeignGroup(\Closure $shape): void
	{
		$super  = (int) $this->makeAccessUser('super')->getId();
		$siteId = (int) $this->makeAccessSite(null, [$this->siteGroup])->getId();

		$this->loginAs($super);
		$this->setJsonRequestBody($shape([$this->foreignGroup], $this->siteGroup));
		$response = $this->invokeHandler(Modify::class, ['id' => $siteId]);

		$this->assertSame(200, $response['status']);
		$this->assertSame([$this->foreignGroup], $this->logGroupsOf($siteId));
	}

	public function testSelfServeUserAddingASiteCannotStoreAnyGroup(): void
	{
		$user = (int) $this->makeAccessUser('selfserve')->getId();
		$url  = 'https://new-' . bin2hex(random_bytes(3)) . '.example/api';

		$this->loginAs($user);
		$this->setJsonRequestBody(
			[
				'name'   => 'New site',
				'url'    => $url,
				'config' => ['config.core_update.email_log_groups' => [$this->foreignGroup, $this->siteGroup]],
			]
		);
		$response = $this->invokeHandler(Add::class);

		$this->assertSame(201, $response['status']);

		$db     = $this->container->db;
		$siteId = (int) $db->setQuery(
			$db->getQuery(true)->select($db->quoteName('id'))->from($db->quoteName('#__sites'))
				->where($db->quoteName('url') . ' = ' . $db->quote($url))
		)->loadResult();

		$this->assertGreaterThan(0, $siteId, 'The site was not created');
		$this->assertSame([], $this->logGroupsOf($siteId));
	}

	private function reload(int $siteId): object
	{
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->findOrFail($siteId);

		return $site;
	}

	private function logGroupsOf(int $siteId): array
	{
		return array_map(
			'intval',
			array_values((array) ($this->reload($siteId)->getConfig()->get('config.core_update.email_log_groups', []) ?: []))
		);
	}

	private function groupsOf(int $siteId): array
	{
		return array_map('intval', array_values((array) $this->reload($siteId)->getConfig()->get('config.groups', [])));
	}
}
