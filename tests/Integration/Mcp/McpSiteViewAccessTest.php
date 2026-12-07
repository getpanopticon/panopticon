<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Mcp;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Mcp\Tool\GetSite;
use Akeeba\Panopticon\Library\Mcp\Tool\GetSiteStatus;
use Akeeba\Panopticon\Library\Mcp\Tool\ListSiteExtensions;
use Akeeba\Panopticon\Library\Mcp\Tool\RefreshSite;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\SiteViewAccessFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who may read a site through the MCP server (gh-1122).
 *
 * @since  __DEPLOY_VERSION__
 */
class McpSiteViewAccessTest extends AbstractApiIntegrationTestCase
{
	use SiteViewAccessFixtures;

	public static function allowedViewers(): array
	{
		$cases = [];

		foreach ([GetSite::class, GetSiteStatus::class, ListSiteExtensions::class] as $tool)
		{
			foreach (['viewer', 'allsites-viewer'] as $viewer)
			{
				$cases[basename(str_replace('\\', '/', $tool)) . ", $viewer"] = [$tool, $viewer];
			}
		}

		return $cases;
	}

	#[DataProvider('allowedViewers')]
	public function testViewerMayReadWithoutSeeingSecrets(string $tool, string $viewer): void
	{
		$id     = $this->loginViewerOfNewSite($viewer);
		$result = (new $tool($this->container))(site_id: $id);

		$this->assertStringNotContainsString('SECRET', json_encode($result));
	}

	public static function readTools(): array
	{
		return [[GetSite::class], [GetSiteStatus::class], [ListSiteExtensions::class], [RefreshSite::class]];
	}

	public static function deniedKinds(): array
	{
		$cases = [];

		foreach (self::readTools() as [$tool])
		{
			foreach (['none-group', 'owner', 'stranger'] as $kind)
			{
				$cases[basename(str_replace('\\', '/', $tool)) . ", $kind"] = [$tool, $kind];
			}
		}

		return $cases;
	}

	/**
	 * A group whose role is none gives no access, and neither does owning a site without the Self-serve flag.
	 */
	#[DataProvider('deniedKinds')]
	public function testNoAccessIsDenied(string $tool, string $kind): void
	{
		$id = $this->loginViewerOfNewSite($kind);

		$this->expectExceptionMessage('You do not have permission to access site');

		(new $tool($this->container))(site_id: $id);
	}

	public static function refreshers(): array
	{
		return ['viewer' => ['viewer'], 'all-sites viewer' => ['allsites-viewer'], 'self-serve owner' => ['selfserve-owner']];
	}

	#[DataProvider('refreshers')]
	public function testViewerMayRefresh(string $kind): void
	{
		$this->stubRefreshTasks();
		$id = $this->loginViewerOfNewSite($kind);

		$this->assertTrue((new RefreshSite($this->container))(site_id: $id)['success']);
	}
}
