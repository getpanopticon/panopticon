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
			foreach (['global', 'group', 'owner'] as $viewer)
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

	#[DataProvider('readHandlers')]
	public function testGroupWithoutViewIsDenied(string $handler): void
	{
		$id = $this->loginViewerOfNewSite('group-run-only');

		$this->assertSame(403, $this->invokeHandler($handler, ['id' => $id])['status']);
	}

	#[DataProvider('refreshHandlers')]
	public function testOwnerWithoutViewMayNotRefresh(string $handler): void
	{
		$id = $this->loginViewerOfNewSite('owner');

		$this->assertSame(403, $this->invokeHandler($handler, ['id' => $id])['status']);
	}

	#[DataProvider('refreshHandlers')]
	public function testEditOwnOwnerMayRefresh(string $handler): void
	{
		$this->stubRefreshTasks();
		$id = $this->loginViewerOfNewSite('owner-editown');

		$this->assertSame(200, $this->invokeHandler($handler, ['id' => $id])['status']);
	}

	#[DataProvider('refreshHandlers')]
	public function testViewerMayRefresh(string $handler): void
	{
		$this->stubRefreshTasks();
		$id = $this->loginViewerOfNewSite('group');

		$this->assertSame(200, $this->invokeHandler($handler, ['id' => $id])['status']);
	}

	public static function viewersWithoutAdmin(): array
	{
		return ['global view' => ['global'], 'group view' => ['group'], 'owner' => ['owner']];
	}

	#[DataProvider('viewersWithoutAdmin')]
	public function testSiteSecretsAreRemovedWithoutAdmin(string $viewer): void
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

	#[DataProvider('viewersWithoutAdmin')]
	public function testDownloadKeysAreRemovedWithoutAdmin(string $viewer): void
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

	public static function administrators(): array
	{
		return ['super user' => ['super'], 'group admin' => ['group-admin']];
	}

	#[DataProvider('administrators')]
	public function testAdministratorsGetEverything(string $viewer): void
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
