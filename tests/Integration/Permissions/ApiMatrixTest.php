<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\V1\Site\Add;
use Akeeba\Panopticon\Controller\Api\V1\Site\CmsUpdate;
use Akeeba\Panopticon\Controller\Api\V1\Site\Get;
use Akeeba\Panopticon\Controller\Api\V1\Site\Modify;
use Akeeba\Panopticon\Controller\Api\V1\Site\Refresh;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\SiteViewAccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The site endpoints of the JSON API for every row of the access matrix.
 *
 * - `GET site` follows `view`, and shows the secrets only to whoever may `manage` the site.
 * - Refreshing a site follows `reload`; scheduling a CMS update and modifying a site follow `manage`.
 * - Changing `enabled` follows `publish`; changing the groups follows `assign`; adding a site follows `addsite`.
 *
 * Where the action is allowed, only "not 403" is asserted: what it does next is not what is tested here.
 */
class ApiMatrixTest extends AbstractApiIntegrationTestCase
{
	use SiteViewAccessFixtures;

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
	 * Give the site secrets to hide, keeping the rest of its configuration (its groups, above all).
	 */
	private function addSecrets(int $siteId): void
	{
		$db     = $this->container->db;
		$config = json_decode((string) $db->setQuery(
			$db->getQuery(true)->select($db->quoteName('config'))->from($db->quoteName('#__sites'))
				->where($db->quoteName('id') . ' = ' . $siteId)
		)->loadResult(), true) ?: [];

		$config['config']['apiKey'] = 'SECRET-APIKEY';

		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName('#__sites'))
				->set($db->quoteName('config') . ' = ' . $db->quote(json_encode($config)))
				->where($db->quoteName('id') . ' = ' . $siteId)
		)->execute();
	}

	#[DataProvider('matrixProvider')]
	public function testSiteEndpointsFollowTheMatrix(
		string $kind, string $ownership, string $attached, string $allSites, array $expected
	): void
	{
		$this->stubRefreshTasks();

		$fixture = $this->setUpMatrixRow(
			['kind' => $kind, 'ownership' => $ownership, 'attached' => $attached, 'allsites' => $allSites]
		);
		$siteId = (int) $fixture['site']->getId();
		$row    = sprintf('[%s, %s site, attached: %s, all-sites: %s]', $kind, $ownership, $attached, $allSites);
		$other  = $this->makeGroup(SiteRole::NONE);

		$this->addSecrets($siteId);

		// Log in again, which also gives the request its API token
		$this->loginAs((int) $fixture['user']->getId());

		// Reading
		$response = $this->invokeHandler(Get::class, ['id' => $siteId]);
		$this->assertSame($expected['view'] ? 200 : 403, $response['status'], "$row get site");

		if ($expected['view'])
		{
			$this->assertSame(
				$expected['manage'], str_contains($response['raw'], 'SECRET-APIKEY'), "$row secrets shown to managers only"
			);
		}

		$this->assertSame(
			$expected['reload'] ? 200 : 403, $this->invokeHandler(Refresh::class, ['id' => $siteId])['status'], "$row refresh"
		);

		// Managing
		$this->assertSame(
			$expected['manage'], $this->invokeHandler(CmsUpdate::class, ['id' => $siteId])['status'] !== 403, "$row schedule CMS update"
		);

		$this->setJsonRequestBody(['name' => 'Renamed ' . bin2hex(random_bytes(3))]);
		$this->assertSame(
			$expected['manage'], $this->invokeHandler(Modify::class, ['id' => $siteId])['status'] !== 403, "$row modify"
		);

		// Publishing, and changing the groups
		$this->setJsonRequestBody(['enabled' => false]);
		$this->assertSame(
			$expected['publish'], $this->invokeHandler(Modify::class, ['id' => $siteId])['status'] !== 403, "$row unpublish"
		);

		$this->setJsonRequestBody(['groups' => [$other]]);
		$this->assertSame(
			$expected['assign'], $this->invokeHandler(Modify::class, ['id' => $siteId])['status'] !== 403, "$row change groups"
		);

		// Adding
		$this->setJsonRequestBody(
			['name' => 'New ' . bin2hex(random_bytes(3)), 'url' => 'https://new-' . bin2hex(random_bytes(3)) . '.example.test/api']
		);
		$this->assertSame($expected['addsite'], $this->invokeHandler(Add::class)['status'] !== 403, "$row add site");
	}
}
