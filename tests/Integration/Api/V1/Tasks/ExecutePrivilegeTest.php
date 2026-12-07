<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Api\V1\Tasks;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\V1\Task\Add;
use Akeeba\Panopticon\Controller\Api\V1\Task\Modify;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;

/**
 * Adding and changing a site's scheduled tasks through the API needs Execute on the site, as on the web pages.
 */
class ExecutePrivilegeTest extends AbstractApiIntegrationTestCase
{
	private int $runner;

	private int $administrator;

	private int $owner;

	private int $siteId;

	protected function setUp(): void
	{
		parent::setUp();

		$runGroup   = $this->createGroup(['panopticon.view', 'panopticon.run']);
		$adminGroup = $this->createGroup(['panopticon.view', 'panopticon.admin']);

		$creator             = (int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId();
		$this->runner        = (int) $this->createUser(['parameters' => ['usergroups' => [$runGroup]]])->getId();
		$this->administrator = (int) $this->createUser(['parameters' => ['usergroups' => [$adminGroup]]])->getId();
		$this->owner         = (int) $this->createUser(['parameters' => ['acl.panopticon.editown' => 1]])->getId();

		$this->loginAs($creator);
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save(
			[
				'name'       => 'Task site',
				'url'        => 'https://tasks-' . bin2hex(random_bytes(3)) . '.example/api',
				'enabled'    => 1,
				'created_by' => $this->owner,
				'config'     => json_encode(['config' => ['groups' => [$runGroup, $adminGroup]]]),
			]
		);
		$this->siteId = (int) $site->getId();
	}

	public function testExecuteIsNeededToAddAndChange(): void
	{
		foreach ([$this->runner, $this->owner] as $userId)
		{
			$response = $this->add($userId);
			$this->assertSame(201, $response['status']);

			$this->setJsonRequestBody(['enabled' => false]);
			$this->assertSame(
				200, $this->invokeHandler(Modify::class, ['id' => (int) $response['body']['data']['id']])['status']
			);
		}

		$taskId = (int) $this->add($this->runner)['body']['data']['id'];

		$this->assertSame(403, $this->add($this->administrator)['status']);

		$this->setJsonRequestBody(['enabled' => false]);
		$this->assertSame(403, $this->invokeHandler(Modify::class, ['id' => $taskId])['status']);
	}

	/**
	 * Installing extensions takes either Administration or Execute on each listed site.
	 */
	public function testOwnersMayListTheirSiteForInstallation(): void
	{
		$response = $this->add($this->owner, 'extensioninstall', ['sites' => [$this->siteId]]);

		$this->assertSame(201, $response['status']);
	}

	private function add(int $userId, string $type = 'akeebabackup', array $params = []): array
	{
		$this->loginAs($userId);
		$this->setJsonRequestBody(
			['site_id' => $this->siteId, 'type' => $type, 'cron_expression' => '@daily', 'params' => $params]
		);

		return $this->invokeHandler(Add::class);
	}

	private function createGroup(array $privileges): int
	{
		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->insert($db->quoteName('#__groups'))
				->columns([$db->quoteName('title'), $db->quoteName('privileges')])
				->values(
					$db->quote('Group ' . bin2hex(random_bytes(4))) . ', ' . $db->quote(json_encode($privileges))
				)
		)->execute();

		return (int) $db->insertid();
	}
}
