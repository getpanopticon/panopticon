<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Container;
use Akeeba\Panopticon\Library\Http\HttpFactory;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Task\UptimeMonitor;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/**
 * Runs the uptime monitor's check of one site against a mocked HTTP response.
 *
 * The check runs in a private method, called through reflection. Saving the site's uptime state commits the
 * transaction and leaves autocommit off, and queueing an email commits too. tearDown() therefore rolls back whatever is
 * still uncommitted, then deletes the queued items, sites and users the commits made permanent.
 */
abstract class AbstractUptimeMonitorTestCase extends AbstractControllerIntegrationTestCase
{
	/**
	 * A public IP literal, so that the forbidden IP ranges guard does not depend on DNS. No request leaves the machine.
	 */
	protected const SITE_URL = 'http://93.184.216.34/';

	protected const DOWN_SINCE = 1000000000;

	private mixed $originalHttpFactory = null;

	/** @var array<int> */
	private array $siteIds = [];

	/** @var array<int> */
	private array $userIds = [];

	protected function setUp(): void
	{
		parent::setUp();

		/**
		 * Run as a guest, like the task does from the CLI. An earlier test may have left a user logged in whose row it
		 * has since rolled back; saving the site would then stamp modified_by with a user which does not exist, the
		 * foreign key would reject the save, and saveSite() would swallow the error.
		 */
		$this->loginAs(0);
	}

	protected function tearDown(): void
	{
		if ($this->originalHttpFactory !== null)
		{
			unset($this->container['httpFactory']);
			$this->container['httpFactory'] = $this->originalHttpFactory;
			$this->originalHttpFactory      = null;
		}

		$db = $this->container->db;

		// Discard what the task wrote after saveSite() committed.
		$db->setQuery('ROLLBACK')->execute();

		foreach ($this->siteIds as $id)
		{
			// Queueing an email or push notification commits its own transaction.
			$db->setQuery(
				'DELETE FROM ' . $db->quoteName('#__queue') . ' WHERE JSON_EXTRACT(' . $db->quoteName('item')
				. ', ' . $db->quote('$.siteId') . ') = ' . (int) $id
			)->execute();

			// Site Reports rows go with the site (ON DELETE CASCADE).
			$db->setQuery(
				'DELETE FROM ' . $db->quoteName('#__sites') . ' WHERE ' . $db->quoteName('id') . ' = ' . (int) $id
			)->execute();
		}

		foreach ($this->userIds as $id)
		{
			$db->setQuery(
				'DELETE FROM ' . $db->quoteName('#__users') . ' WHERE ' . $db->quoteName('id') . ' = ' . (int) $id
			)->execute();
		}

		// Make the deletions stick, whatever the parent's rollback does.
		$db->setQuery('COMMIT')->execute();
		$db->setQuery('SET autocommit = 1')->execute();

		parent::tearDown();
	}

	/**
	 * Creates a site with the given uptime configuration, checks it against the response, and returns its ID.
	 */
	protected function checkSite(Response $response, ?string $searchString = null, ?int $downSince = null): int
	{
		$site = $this->createSite(
			[
				'url'    => self::SITE_URL,
				'config' => json_encode(
					[
						'uptime' => [
							'enable'         => 1,
							'string'         => $searchString ?? '',
							'downtime_start' => $downSince,
						],
					]
				),
			]
		);

		$siteId          = (int) $site->getId();
		$this->siteIds[] = $siteId;
		$this->userIds[] = (int) $site->created_by;

		$this->mockHttpResponse($response);

		$method = new \ReflectionMethod(UptimeMonitor::class, 'checkUptimeOfSiteIDs');
		$method->setAccessible(true);
		$method->invoke(new UptimeMonitor($this->container), [$siteId]);

		return $siteId;
	}

	protected function htmlResponse(string $body, int $status = 200): Response
	{
		return new Response($status, ['Content-Type' => 'text/html; charset=utf-8'], $body);
	}

	protected function downSince(int $siteId): mixed
	{
		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->findOrFail($siteId);

		return $site->getConfig()->get('uptime.downtime_start', null);
	}

	/**
	 * Swap the HTTP factory for one whose clients answer with the given response, keeping the real factory's guard and
	 * default request options.
	 */
	private function mockHttpResponse(Response $response): void
	{
		$this->originalHttpFactory = $this->container->httpFactory;
		unset($this->container['httpFactory']);
		$this->container['httpFactory'] = new class($this->container, $response) extends HttpFactory {
			public function __construct(Container $container, private readonly Response $response)
			{
				parent::__construct($container);
			}

			public function makeClient(
				?HandlerStack $stack = null,
				array         $clientOptions = [],
				bool          $cache = true,
				?int          $cacheTTL = null,
				bool          $singleton = true
			): Client
			{
				return parent::makeClient(
					stack: HandlerStack::create(new MockHandler([$this->response])),
					clientOptions: $clientOptions,
					cache: false,
					singleton: false
				);
			}
		};
	}
}
