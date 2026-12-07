<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Mcp\Tool\GetSite;
use Akeeba\Panopticon\Library\Mcp\Tool\RefreshSite;
use Akeeba\Panopticon\Library\Mcp\Tool\ScheduleCmsUpdate;
use Akeeba\Panopticon\Tests\Integration\SiteViewAccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The MCP tools for every row of the access matrix: `get_site` follows `view`, `refresh_site` follows `reload`,
 * `schedule_cms_update` follows `manage`.
 */
class McpMatrixTest extends AbstractApiIntegrationTestCase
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
	 * Does the tool refuse the current user for lack of access to the site?
	 */
	private function isRefused(string $tool, int $siteId): bool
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

	#[DataProvider('matrixProvider')]
	public function testToolsFollowTheMatrix(
		string $kind, string $ownership, string $attached, string $allSites, array $expected
	): void
	{
		$this->stubRefreshTasks();

		$fixture = $this->setUpMatrixRow(
			['kind' => $kind, 'ownership' => $ownership, 'attached' => $attached, 'allsites' => $allSites]
		);
		$siteId = (int) $fixture['site']->getId();
		$row    = sprintf('[%s, %s site, attached: %s, all-sites: %s]', $kind, $ownership, $attached, $allSites);

		$this->assertSame($expected['view'], !$this->isRefused(GetSite::class, $siteId), "$row get_site");
		$this->assertSame($expected['reload'], !$this->isRefused(RefreshSite::class, $siteId), "$row refresh_site");
		$this->assertSame($expected['manage'], !$this->isRefused(ScheduleCmsUpdate::class, $siteId), "$row schedule_cms_update");
	}
}
