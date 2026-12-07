<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Queue\QueueInterface;
use Akeeba\Panopticon\Library\Queue\QueueItem;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Task\ActionSummaryEmail;
use Akeeba\Panopticon\Task\JoomlaUpdateDirector;
use Akeeba\Panopticon\Task\SendMail;
use Akeeba\Panopticon\Task\UpdateSummaryEmail;
use Akeeba\Panopticon\Task\UptimeMonitor;
use Akeeba\Panopticon\Task\WordPressUpdateDirector;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use ArrayObject;
use Awf\Registry\Registry;
use Psr\Log\AbstractLogger;

/**
 * Who receives the emails about a site: scheduled reports (gh-1130), uptime and core update notifications.
 *
 * Runs the real senders and the sendmail task as a guest, the way CRON does. The queue and the mailer are replaced with
 * in-memory spies: nothing is committed and no email leaves the machine.
 */
class SiteEmailRecipientsTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	private mixed $originalSuperuserSiteEmails = null;

	private mixed $originalMailer = null;

	private mixed $originalQueueFactory = null;

	private mixed $originalImmediateEmail = null;

	private ArrayObject $mailLog;

	private ArrayObject $taskLog;

	protected function setUp(): void
	{
		parent::setUp();

		$this->mailLog = new ArrayObject();
		$this->taskLog = new ArrayObject();

		$this->originalMailer       = $this->container->mailer;
		$this->originalQueueFactory = $this->container->queueFactory;
		unset($this->container['mailer'], $this->container['queueFactory']);
		$this->container['mailer']       = $this->makeSpyMailer($this->mailLog);
		$this->container['queueFactory'] = $this->makeInMemoryQueueFactory();

		// The test runs the sendmail task itself, so it must not also run on enqueueing.
		$this->originalImmediateEmail = $this->container->appConfig->get('immediate_email', 1);
		$this->container->appConfig->set('immediate_email', 0);

		$this->originalSuperuserSiteEmails = $this->container->appConfig->get('superuser_site_emails', true);
		$this->container->appConfig->set('superuser_site_emails', true);
	}

	protected function tearDown(): void
	{
		unset($this->container['mailer'], $this->container['queueFactory']);
		$this->container['mailer']       = $this->originalMailer;
		$this->container['queueFactory'] = $this->originalQueueFactory;
		$this->container->appConfig->set('immediate_email', $this->originalImmediateEmail);
		$this->container->appConfig->set('superuser_site_emails', $this->originalSuperuserSiteEmails);

		parent::tearDown();
	}

	public static function groupIdStorageProvider(): array
	{
		return [
			'IDs stored as integers' => [false],
			'IDs stored as strings'  => [true],
		];
	}

	public function testSuperUserReceivesReportForSiteWithoutGroups(): void
	{
		$super = $this->makeAccessUser('super');
		$site  = $this->makeAccessSite(null);

		$recipients = $this->sendSiteReport((int) $site->getId());

		$this->assertContains($super->getEmail(), $recipients, $this->dumpLog());
	}

	public function testSuperUserDoesNotReceiveSiteEmailsWhenSwitchedOff(): void
	{
		$super   = $this->makeAccessUser('super');
		$group   = $this->makeGroup('manager');
		$manager = $this->makeAccessUser('plain', [$group]);
		$site    = $this->makeAccessSite(null, [$group]);

		$this->container->appConfig->set('superuser_site_emails', false);

		$recipients = $this->sendSiteReport((int) $site->getId());

		$this->assertNotContains($super->getEmail(), $recipients, 'Super User' . $this->dumpLog());
		$this->assertContains($manager->getEmail(), $recipients, 'Manager' . $this->dumpLog());
	}

	/**
	 * @dataProvider groupIdStorageProvider
	 */
	public function testReportForGroupedSiteReachesSuperUsersAndManagers(bool $asString): void
	{
		$adminGroup = $this->makeGroup('manager');
		$viewGroup  = $this->makeGroup('viewer');
		$cast       = fn(int $id) => $asString ? (string) $id : $id;

		$super  = $this->makeAccessUser('super');
		$admin  = $this->makeAccessUser('plain', [$cast($adminGroup)]);
		$viewer = $this->makeAccessUser('plain', [$cast($viewGroup)]);
		$site   = $this->makeAccessSite(null, [$cast($adminGroup), $cast($viewGroup)]);

		$recipients = $this->sendSiteReport((int) $site->getId());

		$this->assertContains($super->getEmail(), $recipients, 'Super User' . $this->dumpLog());
		$this->assertContains($admin->getEmail(), $recipients, 'Manager group member' . $this->dumpLog());
		$this->assertNotContains($viewer->getEmail(), $recipients, 'Viewer group member' . $this->dumpLog());
	}

	/**
	 * @dataProvider groupIdStorageProvider
	 */
	public function testUpdateSummaryForGroupedSiteReachesSuperUsersAndManagers(bool $asString): void
	{
		$adminGroup = $this->makeGroup('manager');
		$viewGroup  = $this->makeGroup('viewer');
		$cast       = fn(int $id) => $asString ? (string) $id : $id;

		$super  = $this->makeAccessUser('super');
		$admin  = $this->makeAccessUser('plain', [$cast($adminGroup)]);
		$viewer = $this->makeAccessUser('plain', [$cast($viewGroup)]);
		$site   = $this->makeAccessSite(
			null,
			[$cast($adminGroup), $cast($viewGroup)],
			['core' => ['canUpgrade' => true, 'current' => ['version' => '5.0.0'], 'latest' => ['version' => '5.0.1']]]
		);

		$recipients = $this->runTaskAndSendMail(
			UpdateSummaryEmail::class, (int) $site->getId(), new Registry()
		);

		$this->assertContains($super->getEmail(), $recipients, 'Super User' . $this->dumpLog());
		$this->assertContains($admin->getEmail(), $recipients, 'Manager group member' . $this->dumpLog());
		$this->assertNotContains($viewer->getEmail(), $recipients, 'Viewer group member' . $this->dumpLog());
	}

	public function testUpdateSummaryReachesTheSitesCcAddresses(): void
	{
		$super = $this->makeAccessUser('super');
		$site  = $this->makeAccessSite(
			null,
			[],
			[
				'config' => ['core_update' => ['email' => ['cc' => 'John Doe <john@example.test>']]],
				'core'   => ['canUpgrade' => true, 'current' => ['version' => '5.0.0'], 'latest' => ['version' => '5.0.1']],
			]
		);

		$recipients = $this->runTaskAndSendMail(
			UpdateSummaryEmail::class, (int) $site->getId(), new Registry()
		);

		$this->assertContains($super->getEmail(), $recipients, 'Super User' . $this->dumpLog());
		$this->assertContains('john@example.test', $recipients, 'CC address' . $this->dumpLog());
	}

	public function testReportWithEmailGroupsReachesMembersWithStringGroupIds(): void
	{
		$groupId = $this->makeGroup('none');

		$super  = $this->makeAccessUser('super');
		$member = $this->makeAccessUser('plain', [(string) $groupId]);
		$site   = $this->makeAccessSite(null, [$groupId]);

		$recipients = $this->sendSiteReport((int) $site->getId(), ['email_groups' => [$groupId]]);

		$this->assertContains($member->getEmail(), $recipients, 'Group member' . $this->dumpLog());
		$this->assertNotContains($super->getEmail(), $recipients, 'Super User outside the group' . $this->dumpLog());
	}

	public static function summaryTaskProvider(): array
	{
		return ['actions' => [ActionSummaryEmail::class], 'updates' => [UpdateSummaryEmail::class]];
	}

	/**
	 * Otherwise anyone managing a site's reports could have Panopticon email any group of users. A report whose groups
	 * are all foreign goes to the usual recipients.
	 *
	 * @dataProvider summaryTaskProvider
	 */
	public function testReportsOnlyGoToGroupsOfTheSite(string $taskClass): void
	{
		$foreign = $this->makeGroup('manager');

		$super    = $this->makeAccessUser('super');
		$outsider = $this->makeAccessUser('plain', [$foreign]);
		$site     = $this->makeAccessSite(
			null,
			[],
			['core' => ['canUpgrade' => true, 'current' => ['version' => '5.0.0'], 'latest' => ['version' => '5.0.1']]]
		);

		$recipients = $this->runTaskAndSendMail(
			$taskClass, (int) $site->getId(), new Registry(['period' => 'daily', 'email_groups' => [$foreign]])
		);

		$this->assertNotContains($outsider->getEmail(), $recipients, 'Foreign group' . $this->dumpLog());
		$this->assertContains($super->getEmail(), $recipients, 'Usual recipients' . $this->dumpLog());
	}

	public static function notificationProvider(): array
	{
		return [
			'site down'               => [UptimeMonitor::class, 'site_down'],
			'Joomla! update found'    => [JoomlaUpdateDirector::class, 'joomlaupdate_found'],
			'WordPress update found'  => [WordPressUpdateDirector::class, 'wordpressupdate_found'],
		];
	}

	/**
	 * @dataProvider notificationProvider
	 */
	public function testNotificationReachesTheSiteAudience(string $senderClass, string $template): void
	{
		$managerGroup = $this->makeGroup('manager');
		$viewerGroup  = $this->makeGroup('viewer');
		$viewerMails  = $this->makeGroup('viewer', false, true);

		$super      = $this->makeAccessUser('super');
		$manager    = $this->makeAccessUser('plain', [$managerGroup]);
		$viewer     = $this->makeAccessUser('plain', [$viewerGroup]);
		$viewerMail = $this->makeAccessUser('plain', [$viewerMails]);
		$owner      = $this->makeAccessUser('selfserve');
		$bystander  = $this->makeAccessUser('selfserve');
		$unrelated  = $this->makeAccessUser('plain', [$this->makeGroup('manager')]);
		$siteId     = (int) $this->makeAccessSite(
			(int) $owner->getId(), [$managerGroup, $viewerGroup, $viewerMails]
		)->getId();

		$this->loginAs(0);

		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->findOrFail($siteId);

		$method = new \ReflectionMethod($senderClass, 'sendEmail');
		$method->setAccessible(true);
		$method->invoke(new $senderClass($this->container), $template, $site);

		(new SendMail($this->container))((object) [], new Registry());

		$recipients = $this->sentAddresses();

		$this->assertContains($super->getEmail(), $recipients, 'Super User');
		$this->assertContains($manager->getEmail(), $recipients, 'Manager group member');
		$this->assertContains($viewerMail->getEmail(), $recipients, 'Viewer group member who receives site emails');
		$this->assertContains($owner->getEmail(), $recipients, 'Self-serve owner');
		$this->assertNotContains($viewer->getEmail(), $recipients, 'Viewer group member');
		$this->assertNotContains($bystander->getEmail(), $recipients, 'Self-serve user on a site of someone else');
		$this->assertNotContains($unrelated->getEmail(), $recipients, 'Manager of an unrelated group');
	}

	/**
	 * Run the report task and then the mail sender; return every address which was sent an email.
	 */
	private function sendSiteReport(int $siteId, array $params = []): array
	{
		return $this->runTaskAndSendMail(
			ActionSummaryEmail::class, $siteId, new Registry(array_merge(['period' => 'daily'], $params))
		);
	}

	/**
	 * Run a site email task and then the mail sender; return every address which was sent an email.
	 *
	 * @param   class-string  $taskClass
	 */
	private function runTaskAndSendMail(string $taskClass, int $siteId, Registry $params): array
	{
		$this->loginAs(0);

		$logger = new class($this->taskLog) extends AbstractLogger {
			public function __construct(private readonly ArrayObject $log) {}

			public function log($level, string|\Stringable $message, array $context = []): void
			{
				$this->log[] = strtoupper((string) $level) . ' ' . $message;
			}
		};

		$task = new $taskClass($this->container);
		$task->setLogger($logger);
		$task((object) ['site_id' => $siteId, 'params' => $params], new Registry());

		$sender = new SendMail($this->container);
		$sender->setLogger($logger);
		$sender((object) [], new Registry());

		return $this->sentAddresses();
	}

	private function sentAddresses(): array
	{
		return array_merge([], ...$this->mailLog->getArrayCopy());
	}

	private function dumpLog(): string
	{
		return "\n" . implode("\n", $this->taskLog->getArrayCopy());
	}

	private function makeSpyMailer(ArrayObject $log): object
	{
		return new class($log) {
			public string $Body = '';

			public bool $SMTPKeepAlive = false;

			private array $recipients = [];

			public function __construct(public ArrayObject $log) {}

			public function initialiseWithTemplate(string $type, string $language = 'en-GB', array $replacements = []): void
			{
				$this->Body       = 'Rendered body for ' . $type;
				$this->recipients = [];
			}

			public function clearAllRecipients(): void
			{
				$this->recipients = [];
			}

			public function smtpClose(): void
			{
			}

			public function addRecipient($recipient, $name = ''): void
			{
				$this->recipients[] = $recipient;
			}

			public function addBCC($bcc, $name = ''): void
			{
				$this->recipients[] = $bcc;
			}

			public function Send(): bool
			{
				$this->log[] = $this->recipients;

				return true;
			}
		};
	}

	/**
	 * One in-memory queue per identifier. The real MySQLQueue commits, which would defeat the test's rollback.
	 */
	private function makeInMemoryQueueFactory(): object
	{
		return new class {
			private array $queues = [];

			public function makeQueue(string $queueIdentifier): QueueInterface
			{
				return $this->queues[strtolower($queueIdentifier)] ??= new class implements QueueInterface {
					private array $items = [];

					public function push(QueueItem $item, \DateTime|int|string|null $time = null): void
					{
						$this->items[] = $item;
					}

					public function pop(): ?QueueItem
					{
						return array_shift($this->items);
					}

					public function clear(array $conditions = []): void
					{
						$this->items = [];
					}

					public function countByCondition(array $conditions = []): int
					{
						return count($this->items);
					}

					public function count(): int
					{
						return count($this->items);
					}
				};
			}
		};
	}
}
