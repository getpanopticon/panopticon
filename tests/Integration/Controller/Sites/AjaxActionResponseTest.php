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
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;

/**
 * Site page actions requested through fetch() (`format=json&ajax=1`) answer with a JSON payload instead of a
 * redirect plus flash message. redirect() itself echoes and exits, so the tests exercise the isAjaxRequest() switch
 * and the payload builder getAjaxResponseData() directly.
 *
 * @since  2.5.0
 */
class AjaxActionResponseTest extends AbstractControllerIntegrationTestCase
{
	private const AJAX = ['format' => 'json', 'ajax' => 1];

	private array $savedGet = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->savedGet = $_GET;
	}

	protected function tearDown(): void
	{
		$_GET = $this->savedGet;

		parent::tearDown();
	}

	/**
	 * Run a task with the given request parameters.
	 *
	 * Many Sites tasks read `$this->input->get`, which AWF backs with the $_GET superglobal, so the parameters are
	 * mirrored there too (a real fetch() is a GET request).
	 */
	private function runTask(string $task, array $input): Sites
	{
		$input['token'] ??= $this->csrfToken();
		$_GET = $input;

		/** @var Sites $controller */
		$controller = $this->dispatch(Sites::class, $task, $input);

		return $controller;
	}

	private function superUserId(): int
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);

		return (int) $user->getId();
	}

	private function payload(Sites $controller): array
	{
		$method = new \ReflectionMethod($controller, 'getAjaxResponseData');
		$method->setAccessible(true);

		return $method->invoke($controller);
	}

	private function isAjax(Sites $controller): bool
	{
		$method = new \ReflectionMethod($controller, 'isAjaxRequest');
		$method->setAccessible(true);

		return $method->invoke($controller);
	}

	private function getProp(object $object, string $name): mixed
	{
		$ref = new \ReflectionProperty($object, $name);
		$ref->setAccessible(true);

		return $ref->getValue($object);
	}

	public function testAjaxPayloadHasTypeMessageAndSections(): void
	{
		$this->loginAs($this->superUserId());
		$site = $this->createSite();

		$controller = $this->runTask('clearUpdateScheduleError', self::AJAX + ['id' => $site->getId()]);

		$this->assertTrue($this->isAjax($controller));

		$data = $this->payload($controller);

		$this->assertSame(['type', 'message', 'sections'], array_keys($data));
		$this->assertContains($data['type'], ['info', 'success', 'warning', 'error']);
		$this->assertIsString($data['message']);
		$this->assertNotSame('', $data['message']);
		$this->assertIsArray($data['sections']);

		foreach (['php', 'extensions', 'backup', 'admintools'] as $key)
		{
			$this->assertArrayHasKey($key, $data['sections']);
			$this->assertSame(md5($data['sections'][$key]['html']), $data['sections'][$key]['hash']);
		}

		$this->assertArrayHasKey('cmsUpdate', $data['sections']);
		$this->assertArrayHasKey('corechecksums', $data['sections']);
	}

	public function testAjaxModeQueuesNoFlashMessageAndLeavesRedirectUnexposed(): void
	{
		$this->loginAs($this->superUserId());
		$site   = $this->createSite();
		$return = base64_encode('index.php?view=sites');

		$controller = $this->runTask('clearUpdateScheduleError', self::AJAX + ['id' => $site->getId(), 'return' => $return]);

		// Executing the task never touches the application message queue.
		$queue = new \ReflectionProperty($this->container->application, 'messageQueue');
		$queue->setAccessible(true);
		$this->assertCount(0, $queue->getValue($this->container->application));

		$data = $this->payload($controller);
		$json = json_encode($data);

		// The sections' own HTML legitimately contains index.php links; the payload must not echo the redirect.
		$this->assertSame(['type', 'message', 'sections'], array_keys($data));
		$this->assertStringNotContainsString($return, $json);
		$this->assertStringNotContainsString('"return"', $json);
		$this->assertStringNotContainsString('"redirect"', $json);
		$this->assertCount(0, $queue->getValue($this->container->application));
	}

	public function testWithoutAjaxFlagBehaviourIsUnchanged(): void
	{
		$this->loginAs($this->superUserId());
		$site = $this->createSite();

		$controller = $this->runTask('clearUpdateScheduleError', ['id' => $site->getId()]);

		$this->assertFalse($this->isAjax($controller));
		$this->assertStringContainsString(
			'view=site&task=read&id=' . $site->getId(), (string) $this->getProp($controller, 'redirect')
		);
		$this->assertNotEmpty($this->getProp($controller, 'message'));

		// format=json alone, or ajax=1 alone, is not an AJAX request
		$c = $this->runTask('clearUpdateScheduleError', ['id' => $site->getId(), 'format' => 'json']);
		$this->assertFalse($this->isAjax($c));
		$c = $this->runTask('clearUpdateScheduleError', ['id' => $site->getId(), 'ajax' => 1]);
		$this->assertFalse($this->isAjax($c));
	}

	public function testSectionsAreEmptyWithoutViewAccessToTheSite(): void
	{
		$site = $this->createSite();

		// A Superuser runs the action. Their answer shows the site...
		$this->loginAs($this->superUserId());
		$controller = $this->runTask('clearUpdateScheduleError', self::AJAX + ['id' => $site->getId()]);
		$this->assertNotEmpty($this->payload($controller)['sections']);

		// ...but the same answer, built for someone who cannot view the site, must not.
		$this->loginAs((int) $this->createUser()->getId());
		$data = $this->payload($controller);

		$this->assertSame([], $data['sections']);
	}

	public function testSiteIdTakesPrecedenceOverId(): void
	{
		$this->loginAs($this->superUserId());
		$site = $this->createSite();

		// scheduleExtensionUpdate style: `id` is the extension, `site_id` the site. The task itself fails
		// (the site has no such extension), but the target site must be resolved from site_id.
		$controller = $this->runTask('scheduleExtensionUpdate', self::AJAX + ['id' => 999999, 'site_id' => $site->getId()]);

		$data = $this->payload($controller);

		$this->assertNotEmpty($data['sections']);
		$this->assertArrayHasKey('extensions', $data['sections']);
	}

	public function testMessageIsPlainText(): void
	{
		$this->loginAs($this->superUserId());
		$site = $this->createSite();

		$controller = $this->runTask('clearUpdateScheduleError', self::AJAX + ['id' => $site->getId()]);
		$controller->setRedirect('index.php', 'Done <strong>very</strong> well &amp; truly', 'success');

		$data = $this->payload($controller);

		$this->assertSame('Done very well & truly', $data['message']);
		$this->assertSame('success', $data['type']);
	}

	public function testNoRedirectStillYieldsInfoAndEmptyMessage(): void
	{
		$this->loginAs($this->superUserId());
		$site = $this->createSite();

		$originalInput = $this->container->input;
		$_GET          = self::AJAX + ['id' => $site->getId()];
		$input         = new \Awf\Input\Input($_GET);
		unset($this->container['input']);
		$this->container['input'] = fn() => $input;

		try
		{
			$controller = new Sites($this->container);
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $originalInput;
		}

		$data = $this->payload($controller);

		$this->assertSame('info', $data['type']);
		$this->assertSame('', $data['message']);
		$this->assertNotEmpty($data['sections']);
	}

	public function testForceFlagsReachModelStateAndAreNotPersisted(): void
	{
		$this->loginAs($this->superUserId());
		$site = $this->createSite();

		$input = ['id' => $site->getId(), 'akeebaBackupForce' => 1, 'adminToolsForce' => 1];

		$controller = $this->runTask('clearUpdateScheduleError', $input);

		$apply = new \ReflectionMethod($controller, 'applyForceFlagsFromRequest');
		$apply->setAccessible(true);

		/** @var Site $model */
		$model = $this->container->mvcFactory->makeModel('Site');
		$apply->invoke($controller, $model);

		$this->assertTrue($model->getState('akeebaBackupForce', false, 'bool'));
		$this->assertTrue($model->getState('adminToolsForce', false, 'bool'));

		// A later request without the flags must not see them, i.e. nothing was saved in the session.
		$plain = $this->runTask('clearUpdateScheduleError', ['id' => $site->getId()]);
		$model2 = $this->container->mvcFactory->makeModel('Site');
		$apply->invoke($plain, $model2);

		$this->assertFalse($model2->getState('akeebaBackupForce', false, 'bool'));
		$this->assertFalse($model2->getState('adminToolsForce', false, 'bool'));
	}
}
