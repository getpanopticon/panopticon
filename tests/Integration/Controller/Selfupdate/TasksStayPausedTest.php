<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Selfupdate;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Controller\Selfupdate;
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\Task\TasksPausedTrait;
use Akeeba\Panopticon\Model\Selfupdate as SelfupdateModel;
use Awf\Application\ApplicationServiceProvider;

/**
 * gh-1105: the scheduled tasks stay paused after a failed update, the user is told, and a Super User can resume them.
 *
 * NOTE: TasksPausedTrait uses LOCK TABLES, which implicitly commits the test transaction. These tests therefore clean
 * up after themselves: the flag is reset and the users they created are deleted.
 *
 * @since  2.5.0
 */
class TasksStayPausedTest extends AbstractSelfupdateTestCase
{
	private string $savedMethod = '';

	private bool $hadMethod = false;

	protected function setUp(): void
	{
		parent::setUp();

		$this->hadMethod   = array_key_exists('REQUEST_METHOD', $_SERVER);
		$this->savedMethod = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
		$_SERVER['REQUEST_METHOD'] = 'POST';
	}

	protected function tearDown(): void
	{
		if ($this->hadMethod)
		{
			$_SERVER['REQUEST_METHOD'] = $this->savedMethod;
		}
		else
		{
			unset($_SERVER['REQUEST_METHOD']);
		}

		$this->setFlag(false);

		parent::tearDown();

		// The trait's LOCK TABLES committed the transaction, so the users created by the tests persisted.
		$db = $this->container->db;
		$db->setQuery(
			'DELETE FROM ' . $db->quoteName('#__users') . ' WHERE ' . $db->quoteName('username') . ' LIKE '
			. $db->quote('testuser\\_%')
		)->execute();
	}

	private function setFlag(bool $paused): void
	{
		(new class {
			use TasksPausedTrait;

			public function set(bool $paused): void
			{
				$this->setTasksPausedFlag($paused);
			}
		})->set($paused);
	}

	private function getFlag(): bool
	{
		return (new class {
			use TasksPausedTrait;

			public function get(): bool
			{
				return $this->getTasksPausedFlag();
			}
		})->get();
	}

	private function failingModel(string $method, string $message): SelfupdateModel
	{
		$model = $this->createMock(SelfupdateModel::class);
		$model->method($method)->willThrowException(new \RuntimeException($message));

		return $model;
	}

	public function testFailedStepsLeaveTheTasksPausedAndSayThatTheyStayPaused(): void
	{
		$this->container->segment->setFlash('selfupdate.localfile', '/tmp/update.zip');

		$steps = [
			['update', 'download', 'PANOPTICON_SELFUPDATE_ERR_DOWNLOADFAILED'],
			['install', 'performInstall', 'PANOPTICON_SELFUPDATE_ERR_EXTRACTFAILED'],
			['postinstall', 'postUpdate', 'PANOPTICON_SELFUPDATE_ERR_POSTINSTALLFAILED'],
		];

		foreach ($steps as [$task, $method, $key])
		{
			$this->setFlag(true);
			$this->container->segment->setFlash('selfupdate.localfile', '/tmp/update.zip');

			$controller = $this->runSelfupdate($task, [], $this->failingModel($method, 'boom'));
			$redirect   = $this->pendingRedirect($controller);

			$this->assertSame('error', $redirect['type'], $task);
			$this->assertSame(
				$this->container->language->text($key) . ' boom '
				. $this->container->language->text('PANOPTICON_SELFUPDATE_ERR_TASKS_STAY_PAUSED'),
				$redirect['message'],
				$task
			);
			$this->assertTrue($this->getFlag(), "The $task failure must leave the tasks paused");
		}
	}

	public function testFailureMessageDoesNotClaimThatTasksAreHeldWhenTheyAreNot(): void
	{
		$this->setFlag(false);

		$controller = $this->runSelfupdate('update', [], $this->failingModel('download', 'boom'));

		$this->assertStringNotContainsString(
			$this->container->language->text('PANOPTICON_SELFUPDATE_ERR_TASKS_STAY_PAUSED'),
			(string) $this->pendingRedirect($controller)['message']
		);
	}

	public function testLoadingTheSelfUpdatePageDoesNotResumeTheTasks(): void
	{
		$this->setFlag(true);

		$controller = new Selfupdate($this->container);
		$controller->setModel('selfupdate', $this->createMock(SelfupdateModel::class));
		$controller->onBeforeDefault();

		$this->assertTrue($this->getFlag(), 'Opening the self-update page must not resume the tasks');
		$this->assertTrue($controller->getView()->tasksPaused, 'The view must know that the tasks are paused');
	}

	public function testSuccessfulPostinstallResumesTheTasks(): void
	{
		$this->setFlag(true);

		$model = $this->createMock(SelfupdateModel::class);
		$model->expects($this->once())->method('postUpdate');

		$controller = $this->runSelfupdate('postinstall', [], $model);

		$this->assertFalse($this->getFlag());
		$this->assertSame('success', $this->pendingRedirect($controller)['type']);
	}

	public function testSuperUserCanResumeTasksWithAToken(): void
	{
		$this->setFlag(true);

		$controller = $this->runSelfupdate('resumetasks');
		$redirect   = $this->pendingRedirect($controller);

		$this->assertFalse($this->getFlag());
		$this->assertSame('warning', $redirect['type']);
		$this->assertSame(
			$this->container->language->text('PANOPTICON_SELFUPDATE_LBL_TASKS_RESUMED'),
			$redirect['message']
		);
	}

	public function testResumeWithoutATokenIsRejected(): void
	{
		$this->setFlag(true);

		try
		{
			$this->runSelfupdate('resumetasks', ['token' => 'not-the-token']);
			$this->fail('A request without a valid token must be rejected');
		}
		catch (\Throwable $e)
		{
			$this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
		}

		$this->assertTrue($this->getFlag());
	}

	public function testResumeByGetIsRefused(): void
	{
		$this->setFlag(true);
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$controller = $this->runSelfupdate('resumetasks');

		$this->assertTrue($this->getFlag(), 'A GET request must not change the flag');
		$this->assertSame('error', $this->pendingRedirect($controller)['type']);
	}

	public function testNonSuperUserCannotResumeTasks(): void
	{
		$this->setFlag(true);

		$user = $this->createUser(['parameters' => ['acl.panopticon.selfserve' => 1]]);
		$this->loginAs((int) $user->getId());

		try
		{
			$this->runSelfupdate('resumetasks');
			$this->fail('A non-Super User must be denied');
		}
		catch (AccessDenied)
		{
			// Expected.
		}

		$this->assertTrue($this->getFlag());
	}

	private function renderNotice(bool $paused): string
	{
		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}

		$view              = $this->container->mvcFactory->makeView('Selfupdate', 'html');
		$view->tasksPaused = $paused;

		return $view->loadAnyTemplate('Selfupdate/default_paused');
	}

	public function testNoticeAndResumeButtonRenderForSuperUsers(): void
	{
		$html = $this->renderNotice(true);

		$this->assertStringContainsString('selfupdate-tasks-paused', $html);
		$this->assertStringContainsString('selfupdate-resume-tasks', $html);
		$this->assertMatchesRegularExpression('/<form[^>]+method="post"/', $html);
		$this->assertStringContainsString($this->csrfToken(), $html);
		$this->assertStringNotContainsString('{{', $html);
	}

	public function testResumeButtonIsHiddenFromOtherUsers(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.selfserve' => 1]]);
		$this->loginAs((int) $user->getId());

		$html = $this->renderNotice(true);

		$this->assertStringContainsString('selfupdate-tasks-paused', $html);
		$this->assertStringNotContainsString('selfupdate-resume-tasks', $html);
	}

	public function testDefaultTemplateShowsTheNoticeOnlyWhileThePausedFlagIsSet(): void
	{
		$template = (string) file_get_contents(APATH_BASE . '/ViewTemplates/Selfupdate/default.blade.php');

		$this->assertMatchesRegularExpression(
			"/@if \(\\\$this->tasksPaused\)\s+@include\('Selfupdate\/default_paused'\)\s+@endif/",
			$template
		);
	}
}
