<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Sites;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;

/**
 * A failed Akeeba Backup relink must be reported as an error, not as an informational message.
 *
 * @since  2.5.0
 */
class AkeebaBackupRelinkTest extends AbstractControllerIntegrationTestCase
{
	private array $savedGet = [];

	/**
	 * Rows committed by saveSite() (it issues COMMIT and LOCK TABLES), which the test transaction cannot roll back.
	 *
	 * @var   array<int>
	 */
	private array $siteIds = [];

	private array $userIds = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->savedGet = $_GET;
	}

	protected function tearDown(): void
	{
		$_GET = $this->savedGet;

		$db = $this->container->db;

		foreach ($this->siteIds as $id)
		{
			$db->setQuery('DELETE FROM ' . $db->quoteName('#__sites') . ' WHERE ' . $db->quoteName('id') . ' = ' . (int) $id)->execute();
		}

		foreach ($this->userIds as $id)
		{
			$db->setQuery('DELETE FROM ' . $db->quoteName('#__users') . ' WHERE ' . $db->quoteName('id') . ' = ' . (int) $id)->execute();
		}

		parent::tearDown();
	}

	/**
	 * A site which does not exist can be managed by nobody, not even a Superuser: the ACL stops the request before the
	 * relink can fail.
	 */
	public function testRelinkOfASiteWhichDoesNotExistIsRefused(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());

		$input = ['format' => 'json', 'ajax' => 1, 'id' => 999999, 'token' => $this->csrfToken()];
		$_GET  = $input;

		$this->expectException(\Akeeba\Panopticon\Exception\AccessDenied::class);

		$this->dispatch(Sites::class, 'akeebaBackupRelink', $input);
	}

	public function testRelinkOfUnreachableSiteIsReportedAsErrorAndKeepsDiagnostics(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());
		$this->userIds[] = (int) $user->getId();

		// A reserved TLD never resolves, so the connection fails fast.
		$site            = $this->createSite(['url' => 'http://panopticon-test.invalid/', 'created_by' => (int) $user->getId()]);
		$this->siteIds[] = (int) $site->getId();

		$input = ['format' => 'json', 'ajax' => 1, 'id' => (int) $site->getId(), 'token' => $this->csrfToken()];
		$_GET  = $input;

		/** @var Sites $controller */
		$controller = $this->dispatch(Sites::class, 'akeebaBackupRelink', $input);

		$method = new \ReflectionMethod($controller, 'getAjaxResponseData');
		$method->setAccessible(true);
		$data = $method->invoke($controller);

		$this->assertSame('error', $data['type']);
		$this->assertNotSame('', trim((string) $data['message']));

		// The diagnostic state must have been saved, so the backup card can explain what went wrong.
		$reloaded = $this->container->mvcFactory->makeTempModel('Site');
		$reloaded->findOrFail((int) $site->getId());
		$config = $reloaded->getConfig();

		$this->assertEmpty($config->get('akeebabackup.endpoint'));
		$this->assertNotEmpty($config->get('akeebabackup.lastRefreshResponse'));
	}
}
