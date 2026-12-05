<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\Http;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Http\HttpFactory;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Task\ExtensionInstall;
use Akeeba\Panopticon\Task\FileScanner;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use RuntimeException;

/**
 * Code paths which broke with Guzzle 8: its new exception hierarchy and stricter request option validation.
 *
 * All requests are served by a MockHandler; no test here touches the network.
 */
class GuzzleEightCompatibilityTest extends AbstractControllerIntegrationTestCase
{
	private ?HttpFactory $originalHttpFactory = null;

	protected function tearDown(): void
	{
		if ($this->originalHttpFactory !== null)
		{
			unset($this->container['httpFactory']);
			$factory                        = $this->originalHttpFactory;
			$this->container['httpFactory'] = fn() => $factory;
			$this->originalHttpFactory      = null;
		}

		parent::tearDown();
	}

	public function testExtensionInstallReadsTheReasonOfAnHttpError(): void
	{
		$exception = new ClientException(
			'Client error',
			new Request('POST', 'https://test.example/'),
			new Response(403, [], '{"errors":[{"title":"Remote extension installation is disabled"}]}')
		);

		$result = $this->handleInstallException($exception);

		$this->assertSame('disabled', $result['status']);
		$this->assertSame('Remote extension installation is disabled', $result['message']);
	}

	public function testExtensionInstallReportsAFailureWithoutAResponse(): void
	{
		$exception = new RequestException('Something broke', new Request('POST', 'https://test.example/'));

		$result = $this->handleInstallException($exception);

		$this->assertSame(['status' => 'failed', 'message' => 'Something broke'], $result);
	}

	public function testSavingADownloadKeyReportsANetworkFailure(): void
	{
		$this->mockHttp(
			new MockHandler([new NetworkException('Connection reset', new Request('PATCH', 'https://test.example/'))])
		);

		$site = $this->createSite(
			[
				'config' => json_encode([
					'config'     => ['apiKey' => 'dummy'],
					'extensions' => [
						'list' => [
							'10' => [
								'description' => 'Test extension',
								'downloadkey' => ['supported' => true, 'updatesites' => [1]],
							],
						],
					],
				]),
			]
		);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Could not save the Download Key');

		$site->saveDownloadKey(10, 'abc');
	}

	public function testFileScannerSendsANestedSessionBackToTheSite(): void
	{
		$handler = new MockHandler([new Response(200, [], '{"data":{"attributes":{"done":true}}}')]);
		$this->mockHttp($handler);

		$task = new FileScanner($this->container);
		$this->setPrivate($task, FileScanner::class, 'site', $this->createSite());

		$session = (object) ['id' => 5, 'progress' => (object) ['files' => 10]];

		$this->invokePrivate($task, FileScanner::class, 'stepScan', [$session]);

		parse_str((string) $handler->getLastRequest()->getBody(), $sent);

		$this->assertSame(['session' => ['id' => '5', 'progress' => ['files' => '10']]], $sent);
	}

	public function testUpdateDoctorAcceptsAnAdministratorUsernameWithoutAPassword(): void
	{
		$handler = new MockHandler([new Response(200, [], '{}')]);
		$this->mockHttp($handler);

		$site = $this->createSite(['config' => json_encode(['config' => ['diaxeiristis_onoma' => 'admin']])]);

		$result = $this->invokePrivate($site, Site::class, 'probeExtractionEndpoint', []);

		$this->assertSame('ok', $result->status);
		$this->assertSame('Basic ' . base64_encode('admin:'), $handler->getLastRequest()->getHeaderLine('Authorization'));
	}

	public function testNumericApiTokenIsSentAsAString(): void
	{
		$site = $this->createSite(['config' => json_encode(['config' => ['apiKey' => 123456]])]);

		[, $options] = $this->invokePrivate($site, Site::class, 'getRequestOptions', [$site, '/']);

		$this->assertSame('123456', $options['headers']['X-Joomla-Token']);
	}

	private function handleInstallException(\Throwable $exception): array
	{
		$task = new ExtensionInstall($this->container);

		return $this->invokePrivate($task, ExtensionInstall::class, 'handleHttpException', [$exception, $this->createSite()]);
	}

	private function invokePrivate(object $object, string $class, string $method, array $arguments): mixed
	{
		return (new \ReflectionMethod($class, $method))->invokeArgs($object, $arguments);
	}

	private function setPrivate(object $object, string $class, string $property, mixed $value): void
	{
		(new \ReflectionProperty($class, $property))->setValue($object, $value);
	}

	private function mockHttp(MockHandler $handler): void
	{
		$this->originalHttpFactory = $this->container->httpFactory;

		unset($this->container['httpFactory']);

		$this->container['httpFactory'] = fn($c) => new class($c, $handler) extends HttpFactory {
			public function __construct($container, private MockHandler $handler)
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
}
