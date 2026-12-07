<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Http\HttpFactory;
use Akeeba\Panopticon\Task\JoomlaUpdate;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use ArrayObject;
use Awf\Registry\Registry;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Log\AbstractLogger;
use Psr\Http\Message\RequestInterface;

/**
 * The extraction password which Joomla Update's extract.php hands back when it is enabled must never reach the task
 * log: debug logs can be attached to emails.
 */
class JoomlaUpdateEnableLogTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	private const PASSWORD = 'hunter2-extraction-password';

	private mixed $originalHttpFactory = null;

	protected function tearDown(): void
	{
		if ($this->originalHttpFactory !== null)
		{
			unset($this->container['httpFactory']);
			$this->container['httpFactory'] = $this->originalHttpFactory;
			$this->originalHttpFactory      = null;
		}

		parent::tearDown();
	}

	/**
	 * Run the "enable extraction" step against a canned response; return everything which was logged.
	 *
	 * @param   array  $attributes  The attributes of the response
	 */
	private function runEnable(array $attributes, string $storedBasename = 'joomla.zip'): string
	{
		$body                       = json_encode(['data' => ['type' => 'x', 'attributes' => $attributes]]);
		$this->originalHttpFactory = $this->container->httpFactory;
		unset($this->container['httpFactory']);
		$this->container['httpFactory'] = fn($c) => new class($c, $body) extends HttpFactory {
			public function __construct($container, private string $body)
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
				$body = $this->body;

				return new Client([
					'handler' => HandlerStack::create(
						fn(RequestInterface $request) => Create::promiseFor(new Response(200, [], $body))
					),
				]);
			}
		};

		$site = $this->makeAccessSite(null);
		$log  = new ArrayObject();

		$logger = new class($log) extends AbstractLogger {
			public function __construct(private readonly ArrayObject $log) {}

			public function log($level, string|\Stringable $message, array $context = []): void
			{
				$this->log[] = $message . ' ' . json_encode($context);
			}
		};

		$task = new JoomlaUpdate($this->container);
		$task->setLogger($logger);

		$storage = new Registry();
		$storage->set('update.basename', $storedBasename);

		try
		{
			(new \ReflectionMethod($task, 'runEnable'))->invoke($task, (object) ['site_id' => (int) $site->getId()], $storage);
		}
		catch (\Throwable)
		{
			// Expected for the failure cases, and the success case cannot advance a state machine it never started;
			// what was logged is what matters
		}

		return implode("\n", $log->getArrayCopy());
	}

	public function testPasswordIsNotLoggedWhenTheUpdateFileHasDisappeared(): void
	{
		$logged = $this->runEnable(['file' => 'other.zip', 'password' => self::PASSWORD, 'filesize' => 100]);

		$this->assertNotSame('', $logged, 'Something must be logged');
		$this->assertStringNotContainsString(self::PASSWORD, $logged);
	}

	public function testPasswordIsNotLoggedOnSuccess(): void
	{
		$logged = $this->runEnable(['file' => 'joomla.zip', 'password' => self::PASSWORD, 'filesize' => 100]);

		$this->assertStringContainsString('Received activation response', $logged);
		$this->assertStringNotContainsString(self::PASSWORD, $logged);
	}

	public function testOtherDetailsOfAFailedResponseAreStillLogged(): void
	{
		$logged = $this->runEnable(['file' => 'other.zip', 'password' => self::PASSWORD, 'filesize' => 100]);

		$this->assertStringContainsString('other.zip', $logged);
	}
}
