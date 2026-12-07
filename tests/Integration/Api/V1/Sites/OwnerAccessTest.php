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
use Akeeba\Panopticon\Controller\Api\V1\Site\ExtensionDownloadKeyGet;
use Akeeba\Panopticon\Controller\Api\V1\Site\ExtensionDownloadKeySet;
use Akeeba\Panopticon\Controller\Api\V1\Site\Modify;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;

/**
 * What Self-serve owners may do with their site through the API: the same as on the web. An owner without the
 * Self-serve flag gets nothing from having created the site.
 */
class OwnerAccessTest extends AbstractApiIntegrationTestCase
{
	use AccessFixtures;

	/** A Self-serve user who owns the site. */
	private int $owner;

	/** A Self-serve user who owns another site. */
	private int $stranger;

	/** A user without the Self-serve flag who created the site. */
	private int $ownerWithoutFlag;

	private int $siteId;

	private int $unflaggedSiteId;

	protected function setUp(): void
	{
		parent::setUp();

		$this->owner            = (int) $this->makeAccessUser('selfserve')->getId();
		$this->stranger         = (int) $this->makeAccessUser('selfserve')->getId();
		$this->ownerWithoutFlag = (int) $this->makeAccessUser('plain')->getId();

		$config = ['extensions' => ['list' => [42 => ['id' => 42, 'name' => 'com_example']]]];

		$this->siteId          = (int) $this->makeAccessSite($this->owner, [], $config)->getId();
		$this->unflaggedSiteId = (int) $this->makeAccessSite($this->ownerWithoutFlag, [], $config)->getId();
	}

	protected function tearDown(): void
	{
		parent::tearDown();

		$this->purgeCommittedAccessFixtures();
	}

	public function testOwnersWithoutTheSelfServeFlagGetNothing(): void
	{
		$this->loginAs($this->ownerWithoutFlag);

		$this->setJsonRequestBody(['name' => 'Renamed']);
		$this->assertSame(403, $this->invokeHandler(Modify::class, ['id' => $this->unflaggedSiteId])['status']);

		$this->assertSame(
			403,
			$this->invokeHandler(ExtensionDownloadKeyGet::class, ['id' => $this->unflaggedSiteId, 'extId' => 42])['status']
		);

		$this->setJsonRequestBody(
			['name' => 'New', 'url' => 'https://new-' . bin2hex(random_bytes(3)) . '.example/api', 'enabled' => true]
		);
		$this->assertSame(403, $this->invokeHandler(Add::class)['status']);
	}

	public function testOwnersCannotUnpublish(): void
	{
		$this->loginAs($this->owner);

		$this->setJsonRequestBody(['enabled' => false]);
		$response = $this->invokeHandler(Modify::class, ['id' => $this->siteId]);
		$this->assertSame(403, $response['status']);

		// Sending the value back unchanged is fine
		$this->setJsonRequestBody(['enabled' => true, 'name' => 'Renamed']);
		$response = $this->invokeHandler(Modify::class, ['id' => $this->siteId]);
		$this->assertSame(200, $response['status']);
		$this->assertTrue($response['body']['data']['enabled']);
	}

	public function testOwnersCannotAddAnUnpublishedSite(): void
	{
		$this->loginAs($this->owner);
		$this->setJsonRequestBody(
			['name' => 'New', 'url' => 'https://new-' . bin2hex(random_bytes(3)) . '.example/api', 'enabled' => false]
		);

		$this->assertSame(403, $this->invokeHandler(Add::class)['status']);
	}

	public function testOwnersReadAndSetDownloadKeys(): void
	{
		$input = ['id' => $this->siteId, 'extId' => 42];

		$this->loginAs($this->owner);
		$this->assertSame(200, $this->invokeHandler(ExtensionDownloadKeyGet::class, $input)['status']);

		// An unknown extension: gets past the permission check without calling the site
		$this->setJsonRequestBody(['key' => 'abc']);
		$response = $this->invokeHandler(ExtensionDownloadKeySet::class, ['id' => $this->siteId, 'extId' => 99]);
		$this->assertSame('extension.not_found', $response['body']['code']);

		$this->loginAs($this->stranger);
		$this->assertSame(403, $this->invokeHandler(ExtensionDownloadKeyGet::class, $input)['status']);
		$this->setJsonRequestBody(['key' => 'abc']);
		$this->assertSame(403, $this->invokeHandler(ExtensionDownloadKeySet::class, $input)['status']);
	}
}
