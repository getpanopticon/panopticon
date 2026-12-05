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
 * The uptime monitor's search string check (gh-1127).
 *
 * The whitespace-collapsing pattern had no delimiters, so preg_replace() returned NULL and a site with a search string
 * was always reported as down.
 *
 * The check runs in a private method, called through reflection with a mocked HTTP response. Saving the site's uptime
 * state commits the transaction, so the rows the test creates are deleted in tearDown().
 *
 * @see  https://github.com/getpanopticon/panopticon/issues/1127
 */
class UptimeMonitorSearchStringTest extends AbstractControllerIntegrationTestCase
{
	/**
	 * A public IP literal, so that the forbidden IP ranges guard does not depend on DNS. No request leaves the machine.
	 */
	private const SITE_URL = 'http://93.184.216.34/';

	private const DOWN_SINCE = 1000000000;

	private mixed $originalHttpFactory = null;

	/** @var array<int> */
	private array $siteIds = [];

	/** @var array<int> */
	private array $userIds = [];

	protected function tearDown(): void
	{
		if ($this->originalHttpFactory !== null)
		{
			unset($this->container['httpFactory']);
			$this->container['httpFactory'] = $this->originalHttpFactory;
			$this->originalHttpFactory      = null;
		}

		$db = $this->container->db;

		foreach ($this->siteIds as $id)
		{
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

		// saveSite() leaves autocommit off; make the deletions stick, whatever the parent's rollback does.
		$db->setQuery('COMMIT')->execute();
		$db->setQuery('SET autocommit = 1')->execute();

		parent::tearDown();
	}

	public function testSiteWithTheSearchStringIsUp(): void
	{
		$siteId = $this->checkSite(
			'<html><body><h1>Welcome</h1><p>Powered by Panopticon</p></body></html>',
			'Powered by Panopticon'
		);

		$this->assertNull($this->downSince($siteId), 'A site whose page contains the search string must be up');
	}

	public function testSiteWithoutTheSearchStringIsDown(): void
	{
		$siteId = $this->checkSite(
			'<html><body><h1>Database error</h1></body></html>',
			'Powered by Panopticon',
			self::DOWN_SINCE
		);

		$this->assertNotNull(
			$this->downSince($siteId), 'A site whose page lacks the search string must be down'
		);
	}

	/**
	 * Words separated only by a line break must not be glued together.
	 */
	public function testSearchStringAcrossALineBreakIsFound(): void
	{
		$siteId = $this->checkSite(
			"<html><body><p>Powered\nby\r\nPanopticon</p></body></html>",
			'Powered by Panopticon'
		);

		$this->assertNull($this->downSince($siteId));
	}

	/**
	 * Runs of whitespace, in the page and in the search string, compare as a single space.
	 */
	public function testRunsOfWhitespaceCompareAsOneSpace(): void
	{
		$siteId = $this->checkSite(
			"<html><body><p>Powered \t <b>by</b>\n\n   Panopticon</p></body></html>",
			'Powered  by Panopticon'
		);

		$this->assertNull($this->downSince($siteId));
	}

	/**
	 * A page which is not valid UTF-8 (here, ISO-8859-1) must still be searched, not reported as down.
	 */
	public function testPageWhichIsNotValidUtf8IsSearched(): void
	{
		$siteId = $this->checkSite(
			"<html><body><p>Caf\xE9 \xE0 la carte</p><p>Powered by Panopticon</p></body></html>",
			'Powered by Panopticon'
		);

		$this->assertNull($this->downSince($siteId));
	}

	/**
	 * Creates a site with the given search string, checks it against a mocked response, and returns its ID.
	 */
	private function checkSite(string $responseBody, string $searchString, ?int $downSince = null): int
	{
		$site = $this->createSite(
			[
				'url'    => self::SITE_URL,
				'config' => json_encode(
					[
						'uptime' => [
							'enable'         => 1,
							'string'         => $searchString,
							'downtime_start' => $downSince,
						],
					]
				),
			]
		);

		$siteId          = (int) $site->getId();
		$this->siteIds[] = $siteId;
		$this->userIds[] = (int) $site->created_by;

		$this->mockHttpResponse(new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], $responseBody));

		$method = new \ReflectionMethod(UptimeMonitor::class, 'checkUptimeOfSiteIDs');
		$method->setAccessible(true);
		$method->invoke(new UptimeMonitor($this->container), [$siteId]);

		return $siteId;
	}

	private function downSince(int $siteId): mixed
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
