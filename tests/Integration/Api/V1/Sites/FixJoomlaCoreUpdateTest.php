<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Api\V1\Sites;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\V1\Site\FixJoomlaCoreUpdate;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;

/**
 * Integration tests for POST /v1/site/:id/fixjoomlacoreupdate.
 *
 * The 200-OK success path exercises the connector HTTP call and is therefore not asserted here.
 * The covered paths (401/403/404/422) cover all branches that do not require a real Joomla
 * connector to be reachable.
 *
 * @since  1.4.0
 */
class FixJoomlaCoreUpdateTest extends AbstractApiIntegrationTestCase
{
	public function testUnauthorisedWithNoToken(): void
	{
		$response = $this->dispatchApi('V1\\Site\\FixJoomlaCoreUpdate', ['id' => 1]);

		$this->assertSame(401, $response['status']);
		$this->assertSame('auth.invalid_token', $response['body']['code']);
	}

	public function testNotFoundForUnknownId(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());

		$response = $this->invokeHandler(FixJoomlaCoreUpdate::class, ['id' => 999999999]);

		$this->assertSame(404, $response['status']);
		$this->assertSame('site.not_found', $response['body']['code']);
	}

	public function testForbiddenWithoutExecute(): void
	{
		$owner = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $owner->getId());

		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save([
			'name'    => 'FixCore ACL site',
			'url'     => 'https://fix-acl.test/api',
			'enabled' => 1,
			'config'  => json_encode(['cmsType' => 'joomla']),
		]);

		$intruder = $this->createUser();
		$this->loginAs((int) $intruder->getId());

		$response = $this->invokeHandler(FixJoomlaCoreUpdate::class, ['id' => (int) $site->getId()]);

		$this->assertSame(403, $response['status']);
		$this->assertSame('auth.forbidden', $response['body']['code']);
	}

	/**
	 * Fixing the core update site is part of core updates, which need the Execute privilege.
	 *
	 * A WordPress site is used so that a user who gets past the permission check is stopped before the connector call.
	 */
	public function testNeedsExecuteNotAdministration(): void
	{
		$db = $this->container->db;

		foreach (['panopticon.run' => 'site.wrong_cms', 'panopticon.admin' => 'auth.forbidden'] as $privilege => $code)
		{
			$db->setQuery(
				$db->getQuery(true)
					->insert($db->quoteName('#__groups'))
					->columns([$db->quoteName('title'), $db->quoteName('privileges')])
					->values(
						$db->quote('Group ' . bin2hex(random_bytes(4))) . ', ' . $db->quote(json_encode([$privilege]))
					)
			)->execute();
			$group = (int) $db->insertid();

			$creator = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
			$this->loginAs((int) $creator->getId());

			/** @var Site $site */
			$site = $this->container->mvcFactory->makeTempModel('Site');
			$site->save([
				'name'    => 'Grouped WP site ' . $group,
				'url'     => 'https://grouped-' . $group . '.test/wp-json',
				'enabled' => 1,
				'config'  => json_encode(['cmsType' => 'wordpress', 'config' => ['groups' => [$group]]]),
			]);

			$user = $this->createUser(['parameters' => ['usergroups' => [$group]]]);
			$this->loginAs((int) $user->getId());

			$response = $this->invokeHandler(FixJoomlaCoreUpdate::class, ['id' => (int) $site->getId()]);

			$this->assertSame($code, $response['body']['code'], $privilege);
		}
	}

	public function testWrongCmsReturns422(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());

		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save([
			'name'    => 'WP site',
			'url'     => 'https://wp.test/wp-json',
			'enabled' => 1,
			'config'  => json_encode(['cmsType' => 'wordpress']),
		]);

		$response = $this->invokeHandler(FixJoomlaCoreUpdate::class, ['id' => (int) $site->getId()]);

		$this->assertSame(422, $response['status']);
		$this->assertSame('site.wrong_cms', $response['body']['code']);
	}
}
