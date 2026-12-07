<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\Http\HttpFactory;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/**
 * A privilege on one site, held through its group, must never carry over to another site named in the same request.
 */
class SiteIdAuthorityTest extends AbstractControllerIntegrationTestCase
{
	private int $mine;

	private int $alsoMine;

	private int $theirs;

	private $originalHttpFactory = null;

	protected function setUp(): void
	{
		parent::setUp();

		$this->stubTheRemoteSite();

		$group = $this->createGroup(['panopticon.admin', 'panopticon.view', 'panopticon.run']);
		$me    = $this->createUser(['parameters' => ['usergroups' => [$group]]]);
		$config = json_encode(['config' => ['groups' => [$group]]]);

		$this->mine     = (int) $this->createSite(['config' => $config])->getId();
		$this->alsoMine = (int) $this->createSite(['config' => $config])->getId();
		$this->theirs   = (int) $this->createSite()->getId();

		$this->loginAs((int) $me->getId());
	}

	protected function tearDown(): void
	{
		if ($this->originalHttpFactory !== null)
		{
			unset($this->container['httpFactory']);
			$this->container['httpFactory'] = $this->originalHttpFactory;
		}

		parent::tearDown();
	}

	/**
	 * Saving a site whose URL or API token changed tests the connection to it. Answer as a healthy Joomla site would:
	 * the unauthenticated probe gets a 401, the authenticated request gets the list of extensions.
	 */
	private function stubTheRemoteSite(): void
	{
		$handler = static function (\Psr\Http\Message\RequestInterface $request): \GuzzleHttp\Promise\PromiseInterface
		{
			static $calls = 0;
			$calls++;

			$response = ($calls % 2 === 1)
				? new Response(401, [], '{"errors":[{"code":401}]}')
				: new Response(
					200, [],
					json_encode(['data' => [['attributes' => ['name' => 'Panopticon Connector', 'status' => 1]]]])
				);

			return \GuzzleHttp\Promise\Create::promiseFor($response);
		};

		$this->originalHttpFactory = $this->container->httpFactory;
		unset($this->container['httpFactory']);
		$this->container['httpFactory'] = fn($c) => new class($c, $handler) extends HttpFactory {
			public function __construct($container, private \Closure $handler)
			{
				parent::__construct($container);
			}

			public function makeClient(
				?HandlerStack $stack = null,
				array $clientOptions = [],
				bool $cache = true,
				?int $cacheTTL = null,
				bool $singleton = true
			): Client
			{
				return new Client(['handler' => HandlerStack::create($this->handler)]);
			}
		};
	}

	public static function foreignSiteProvider(): array
	{
		return [
			'mine in id, theirs in cid'   => [fn(int $mine, int $theirs) => ['id' => $mine, 'cid' => [$theirs]]],
			'theirs first in cid'         => [fn(int $mine, int $theirs) => ['cid' => [$theirs, $mine]]],
			'theirs last in cid'          => [fn(int $mine, int $theirs) => ['cid' => [$mine, $theirs]]],
			'theirs in id, mine in cid'   => [fn(int $mine, int $theirs) => ['id' => $theirs, 'cid' => [$mine]]],
			'theirs disguised as a string' => [fn(int $mine, int $theirs) => ['id' => $mine, 'cid' => [$theirs . 'x']]],
		];
	}

	/**
	 * @dataProvider foreignSiteProvider
	 */
	public function testAnotherSiteCannotBeSmuggledIn(\Closure $input): void
	{
		foreach (['remove', 'publish', 'unpublish'] as $task)
		{
			try
			{
				$this->runSites($task, $input($this->mine, $this->theirs));
				$this->fail("Access must be denied: $task");
			}
			catch (AccessDenied)
			{
				$this->addToAssertionCount(1);
			}
		}

		$this->assertRowCount('#__sites', $this->theirs, 1);
		$this->assertRowCount('#__sites', $this->mine, 1);
	}

	public function testAdministratorCanRemoveTheSelectedSitesTheyAdminister(): void
	{
		$this->runSites(
			'remove', ['id' => $this->mine, 'cid' => [(string) $this->mine, (string) $this->alsoMine]]
		);

		$this->assertRowCount('#__sites', $this->mine, 0);
		$this->assertRowCount('#__sites', $this->alsoMine, 0);
		$this->assertRowCount('#__sites', $this->theirs, 1);
	}

	public static function urlReadingTaskProvider(): array
	{
		return [
			'clear core update error'      => ['clearUpdateScheduleError', 'joomlaupdate'],
			'clear extension update error' => ['clearExtensionUpdatesScheduleError', 'extensionsupdate'],
		];
	}

	/**
	 * Several tasks read the site ID from the URL, whereas form data overrides it in the request as a whole.
	 *
	 * @dataProvider urlReadingTaskProvider
	 */
	public function testSiteInTheUrlIsAuthorisedToo(string $task, string $type): void
	{
		$theirTask = $this->createTask($this->theirs, $type);

		try
		{
			$this->runWithUrlId($task, $this->theirs, $this->mine);
			$this->fail('Access must be denied');
		}
		catch (AccessDenied)
		{
			$this->assertRowCount('#__tasks', $theirTask, 1);
		}
	}

	/**
	 * @dataProvider urlReadingTaskProvider
	 */
	public function testUrlTasksStillWorkOnMyOwnSite(string $task, string $type): void
	{
		$myTask = $this->createTask($this->mine, $type);

		$this->runWithUrlId($task, $this->mine, $this->mine);

		$this->assertRowCount('#__tasks', $myTask, 0);
	}

	public static function saveTaskProvider(): array
	{
		return [
			'save'  => ['save'],
			'apply' => ['apply'],
		];
	}

	/**
	 * Exploit A: allowed to edit site "cid", but the site written is the one named in "id".
	 *
	 * @dataProvider saveTaskProvider
	 */
	public function testCannotOverwriteAnotherSiteWhileEditingMine(string $task): void
	{
		$before = $this->siteRow($this->theirs);

		$thrown = $this->postSite(
			$task, ['cid' => [$this->mine], 'id' => $this->theirs] + $this->siteFields($this->mine, 'Hijacked')
		);

		$this->assertSame($before, $this->siteRow($this->theirs), 'The other site must not change');
		$this->assertInstanceOf(AccessDenied::class, $thrown, 'The request must be refused');
	}

	/**
	 * Exploit B: allowed to add sites ("cid" 0), but the site written is the one named in "id".
	 *
	 * @dataProvider saveTaskProvider
	 */
	public function testCannotTakeOverAnotherSiteWhileAddingOne(string $task): void
	{
		$selfServe = $this->createUser(
			['parameters' => ['acl.panopticon.addown' => 1, 'acl.panopticon.editown' => 1]]
		);
		$this->loginAs((int) $selfServe->getId());

		$before = $this->siteRow($this->theirs);

		$thrown = $this->postSite(
			$task, ['cid' => [0], 'id' => $this->theirs] + $this->siteFields(null, 'Taken over')
		);

		$this->assertSame($before, $this->siteRow($this->theirs), 'The other site must not change owner or data');
		$this->assertInstanceOf(AccessDenied::class, $thrown, 'The request must be refused');
	}

	/**
	 * @dataProvider saveTaskProvider
	 */
	public function testCannotTakeOverAnotherSiteWithoutCid(string $task): void
	{
		$selfServe = $this->createUser(
			['parameters' => ['acl.panopticon.addown' => 1, 'acl.panopticon.editown' => 1]]
		);
		$this->loginAs((int) $selfServe->getId());

		$before = $this->siteRow($this->theirs);

		$thrown = $this->postSite($task, ['id' => $this->theirs] + $this->siteFields(null, 'Taken over'));

		$this->assertSame($before, $this->siteRow($this->theirs));
		$this->assertNotNull($thrown, 'The request must be refused');
	}

	public static function editMySiteProvider(): array
	{
		$cases = [];

		foreach (['save', 'apply'] as $task)
		{
			$cases[$task . ', cid and id']  = [$task, true, true];
			$cases[$task . ', id only']     = [$task, false, true];
			$cases[$task . ', cid only']    = [$task, true, false];
		}

		return $cases;
	}

	/**
	 * @dataProvider editMySiteProvider
	 */
	public function testEditingMySiteStillWorks(string $task, bool $withCid, bool $withId): void
	{
		$ids  = ($withCid ? ['cid' => [$this->mine]] : []) + ($withId ? ['id' => $this->mine] : []);
		$name = 'Renamed';

		$thrown = $this->postSite($task, $ids + $this->siteFields($this->mine, $name));

		$this->assertNull($thrown);
		$this->assertSame($name, $this->siteRow($this->mine)['name']);
	}

	/**
	 * @dataProvider saveTaskProvider
	 */
	public function testAddingASiteStillWorks(string $task): void
	{
		$selfServe = $this->createUser(
			['parameters' => ['acl.panopticon.addown' => 1, 'acl.panopticon.editown' => 1]]
		);
		$this->loginAs((int) $selfServe->getId());

		$before = $this->siteCount();

		$thrown = $this->postSite($task, ['id' => 0] + $this->siteFields(null, 'Brand new'));

		$this->assertNull($thrown);
		$this->assertSame($before + 1, $this->siteCount());

		$db  = $this->container->db;
		$row = $db->setQuery(
			$db->getQuery(true)->select('*')->from($db->quoteName('#__sites'))
				->where($db->quoteName('name') . ' = ' . $db->quote('Brand new'))
		)->loadAssoc();

		$this->assertSame((int) $selfServe->getId(), (int) $row['created_by']);
	}

	/**
	 * The fields of the site edit form. The core and extension information is present, so that saving never tries to
	 * refresh it from a real site; see also {@see self::stubTheRemoteSite()}.
	 */
	private function siteFields(?int $siteId, string $name): array
	{
		$suffix = bin2hex(random_bytes(3));

		return [
			'view'     => 'sites',
			'apiToken' => base64_encode('token-' . $suffix),
			'url'      => 'https://save-' . $suffix . '.example/',
			'name'     => $name,
			'enabled'  => 'on',
			'config'   => ['core.php' => '8.3.0', 'extensions.list' => ['1' => ['name' => 'x']]],
		];
	}

	private function postSite(string $task, array $input): ?\Throwable
	{
		try
		{
			$this->dispatch(Sites::class, $task, $input);
		}
		catch (\Throwable $e)
		{
			return $e;
		}

		return null;
	}

	private function siteRow(int $id): array
	{
		$db = $this->container->db;

		return (array) $db->setQuery(
			$db->getQuery(true)
				->select(['name', 'url', 'enabled', 'config', 'created_by'])
				->from($db->quoteName('#__sites'))
				->where($db->quoteName('id') . ' = ' . $id)
		)->loadAssoc();
	}

	private function siteCount(): int
	{
		$db = $this->container->db;

		return (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__sites')))
			->loadResult();
	}

	private function runWithUrlId(string $task, int $urlId, int $requestId): void
	{
		$get  = $_GET;
		$_GET = ['id' => (string) $urlId];

		try
		{
			$this->runSites($task, ['id' => $requestId]);
		}
		finally
		{
			$_GET = $get;
		}
	}

	private function createTask(int $siteId, string $type): int
	{
		$db   = $this->container->db;
		$task = (object) [
			'site_id'         => $siteId,
			'type'            => $type,
			'params'          => '{}',
			'cron_expression' => '@daily',
			'enabled'         => 0,
			'last_exit_code'  => 0,
		];
		$db->insertObject('#__tasks', $task);

		return (int) $db->insertid();
	}

	private function runSites(string $task, array $input): void
	{
		$this->dispatch(Sites::class, $task, $input + ['view' => 'sites']);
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
