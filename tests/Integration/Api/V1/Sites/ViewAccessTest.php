<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Api\V1\Sites;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\V1\Site\ExtensionsList;
use Akeeba\Panopticon\Controller\Api\V1\Site\ExtensionsRefresh;
use Akeeba\Panopticon\Controller\Api\V1\Site\Get;
use Akeeba\Panopticon\Controller\Api\V1\Site\Refresh;
use Akeeba\Panopticon\Controller\Api\V1\Site\Status;
use Akeeba\Panopticon\Tests\Integration\SiteViewAccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who may read a site through the JSON API, and what they get to see of its secrets (gh-1122).
 *
 * @since  __DEPLOY_VERSION__
 */
class ViewAccessTest extends AbstractApiIntegrationTestCase
{
	use SiteViewAccessFixtures;

	public static function readHandlers(): array
	{
		return [
			'site'       => [Get::class],
			'status'     => [Status::class],
			'extensions' => [ExtensionsList::class],
		];
	}

	public static function refreshHandlers(): array
	{
		return [
			'site'       => [Refresh::class],
			'extensions' => [ExtensionsRefresh::class],
		];
	}

	public static function allowedViewers(): array
	{
		$cases = [];

		foreach (self::readHandlers() as $name => [$handler])
		{
			foreach (['viewer', 'allsites-viewer', 'manager', 'selfserve-owner'] as $viewer)
			{
				$cases["$name, $viewer"] = [$handler, $viewer];
			}
		}

		return $cases;
	}

	#[DataProvider('allowedViewers')]
	public function testViewerMayRead(string $handler, string $viewer): void
	{
		$id = $this->loginViewerOfNewSite($viewer);

		$this->assertSame(200, $this->invokeHandler($handler, ['id' => $id])['status']);
	}

	public static function deniedKinds(): array
	{
		$cases = [];

		foreach (self::readHandlers() as $name => [$handler])
		{
			foreach (['none-group', 'owner', 'stranger'] as $kind)
			{
				$cases["$name, $kind"] = [$handler, $kind];
			}
		}

		return $cases;
	}

	/**
	 * A group whose role is none gives no access, and neither does owning a site without the Self-serve flag.
	 */
	#[DataProvider('deniedKinds')]
	public function testNoAccessIsDenied(string $handler, string $kind): void
	{
		$id = $this->loginViewerOfNewSite($kind);

		$this->assertSame(403, $this->invokeHandler($handler, ['id' => $id])['status']);
	}

	public static function refreshDenied(): array
	{
		$cases = [];

		foreach (self::refreshHandlers() as $name => [$handler])
		{
			foreach (['none-group', 'owner', 'stranger'] as $kind)
			{
				$cases["$name, $kind"] = [$handler, $kind];
			}
		}

		return $cases;
	}

	#[DataProvider('refreshDenied')]
	public function testWithoutViewMayNotRefresh(string $handler, string $kind): void
	{
		$id = $this->loginViewerOfNewSite($kind);

		$this->assertSame(403, $this->invokeHandler($handler, ['id' => $id])['status']);
	}

	public static function refreshAllowed(): array
	{
		$cases = [];

		foreach (self::refreshHandlers() as $name => [$handler])
		{
			foreach (['viewer', 'allsites-viewer', 'manager', 'selfserve-owner'] as $kind)
			{
				$cases["$name, $kind"] = [$handler, $kind];
			}
		}

		return $cases;
	}

	#[DataProvider('refreshAllowed')]
	public function testViewerMayRefresh(string $handler, string $kind): void
	{
		$this->stubRefreshTasks();
		$id = $this->loginViewerOfNewSite($kind);

		$this->assertSame(200, $this->invokeHandler($handler, ['id' => $id])['status']);
	}

	public static function viewersWithoutManage(): array
	{
		return ['viewer group' => ['viewer'], 'all-sites viewer group' => ['allsites-viewer']];
	}

	#[DataProvider('viewersWithoutManage')]
	public function testSiteSecretsAreRemovedWithoutManage(string $viewer): void
	{
		$id       = $this->loginViewerOfNewSite($viewer);
		$response = $this->invokeHandler(Get::class, ['id' => $id]);

		$this->assertSame(200, $response['status']);
		$this->assertStringNotContainsString('SECRET', $response['raw']);

		$data = $response['body']['data'];

		$this->assertSame('https://example.test/api', $data['url']);
		$this->assertSame('5.2.0', $data['config']['core']['current']['version']);
		$this->assertSame('8.3.1', $data['config']['core']['php']);
		$this->assertSame('1.0.0', $data['config']['extensions']['list']['42']['version']['current']);
	}

	#[DataProvider('viewersWithoutManage')]
	public function testDownloadKeysAreRemovedWithoutManage(string $viewer): void
	{
		$id       = $this->loginViewerOfNewSite($viewer);
		$response = $this->invokeHandler(ExtensionsList::class, ['id' => $id]);

		$this->assertSame(200, $response['status']);
		$this->assertStringNotContainsString('SECRET', $response['raw']);

		$extension = $response['body']['data']['extensions']['42'];

		$this->assertSame('com_example', $extension['name']);
		$this->assertSame('1.1.0', $extension['version']['new']);
		$this->assertSame(3, $extension['version']['security']);
		$this->assertSame(['supported' => true, 'valid' => true], $extension['downloadkey']);
	}

	public static function managers(): array
	{
		return [
			'super user'       => ['super'],
			'manager group'    => ['manager'],
			'all-sites manager' => ['allsites-manager'],
			'self-serve owner' => ['selfserve-owner'],
		];
	}

	#[DataProvider('managers')]
	public function testManagersGetEverything(string $viewer): void
	{
		$id = $this->loginViewerOfNewSite($viewer);

		$site = $this->invokeHandler(Get::class, ['id' => $id])['raw'];
		$list = $this->invokeHandler(ExtensionsList::class, ['id' => $id])['raw'];

		foreach (self::secrets() as $secret)
		{
			$this->assertStringContainsString($secret, $site);
		}

		$this->assertStringContainsString('SECRET-DLKEY', $list);
	}
}
