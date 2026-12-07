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
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;

/**
 * What Edit Own owners may do with their site through the API: the same as on the web.
 */
class OwnerAccessTest extends AbstractApiIntegrationTestCase
{
	private int $owner;

	private int $stranger;

	private int $siteId;

	protected function setUp(): void
	{
		parent::setUp();

		$creator        = (int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId();
		$this->owner    = (int) $this->createUser(
			['parameters' => ['acl.panopticon.editown' => 1, 'acl.panopticon.addown' => 1, 'acl.panopticon.selfserve' => 1]]
		)->getId();
		$this->stranger = (int) $this->createUser(['parameters' => ['acl.panopticon.editown' => 1]])->getId();

		$this->loginAs($creator);
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save(
			[
				'name'       => 'Owned site',
				'url'        => 'https://owned-' . bin2hex(random_bytes(3)) . '.example/api',
				'enabled'    => 1,
				'created_by' => $this->owner,
				'config'     => json_encode(
					[
						'cmsType'    => 'joomla',
						'extensions' => ['list' => [42 => ['id' => 42, 'name' => 'com_example']]],
					]
				),
			]
		);
		$this->siteId = (int) $site->getId();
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
