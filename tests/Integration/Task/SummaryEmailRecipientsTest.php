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
use Akeeba\Panopticon\Task\ActionSummaryEmail;
use Akeeba\Panopticon\Task\SendMail;
use Akeeba\Panopticon\Task\UpdateSummaryEmail;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use ArrayObject;
use Awf\Registry\Registry;
use Psr\Log\AbstractLogger;

/**
 * Who receives a scheduled Site Report or Update Summary, with and without email groups in the task (gh-1130).
 *
 * Runs the real actionsummaryemail / updatesummaryemail and sendmail tasks as a guest, the way CRON does. The queue and the mailer are
 * replaced with in-memory spies: nothing is committed and no email leaves the machine.
 */
class SummaryEmailRecipientsTest extends AbstractControllerIntegrationTestCase
{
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

		/**
		 * Immediate sending gets sendmail from the task registry, which earlier tests may leave without it. The test
		 * runs the task itself.
		 */
		$this->originalImmediateEmail = $this->container->appConfig->get('immediate_email', 1);
		$this->container->appConfig->set('immediate_email', 0);
	}

	protected function tearDown(): void
	{
		unset($this->container['mailer'], $this->container['queueFactory']);
		$this->container['mailer']       = $this->originalMailer;
		$this->container['queueFactory'] = $this->originalQueueFactory;
		$this->container->appConfig->set('immediate_email', $this->originalImmediateEmail);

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
		$super = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$site  = $this->createSite(['config' => json_encode(['config' => ['groups' => []]])]);

		$recipients = $this->sendSiteReport((int) $site->getId());

		$this->assertContains($super->getEmail(), $recipients, $this->dumpLog());
	}

	/**
	 * @dataProvider groupIdStorageProvider
	 */
	public function testReportForGroupedSiteReachesSuperUsersAndGroupAdministrators(bool $asString): void
	{
		$adminGroup = $this->createGroup(['panopticon.view', 'panopticon.admin']);
		$viewGroup  = $this->createGroup(['panopticon.view']);
		$cast       = fn(int $id) => $asString ? (string) $id : $id;

		$super  = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$admin  = $this->createUser(['parameters' => ['usergroups' => [$cast($adminGroup)]]]);
		$viewer = $this->createUser(['parameters' => ['usergroups' => [$cast($viewGroup)]]]);
		$site   = $this->createSite(
			['config' => json_encode(['config' => ['groups' => [$cast($adminGroup), $cast($viewGroup)]]])]
		);

		$recipients = $this->sendSiteReport((int) $site->getId());

		$this->assertContains($super->getEmail(), $recipients, 'Super User' . $this->dumpLog());
		$this->assertContains($admin->getEmail(), $recipients, 'Group administrator' . $this->dumpLog());
		$this->assertNotContains($viewer->getEmail(), $recipients, 'View-only member' . $this->dumpLog());
	}

	/**
	 * @dataProvider groupIdStorageProvider
	 */
	public function testUpdateSummaryForGroupedSiteReachesSuperUsersAndGroupAdministrators(bool $asString): void
	{
		$adminGroup = $this->createGroup(['panopticon.view', 'panopticon.admin']);
		$viewGroup  = $this->createGroup(['panopticon.view']);
		$cast       = fn(int $id) => $asString ? (string) $id : $id;

		$super  = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$admin  = $this->createUser(['parameters' => ['usergroups' => [$cast($adminGroup)]]]);
		$viewer = $this->createUser(['parameters' => ['usergroups' => [$cast($viewGroup)]]]);
		$site   = $this->createSite(
			[
				'config' => json_encode(
					[
						'config' => ['groups' => [$cast($adminGroup), $cast($viewGroup)]],
						'core'   => [
							'canUpgrade' => true,
							'current'    => ['version' => '5.0.0'],
							'latest'     => ['version' => '5.0.1'],
						],
					]
				),
			]
		);

		$recipients = $this->runTaskAndSendMail(
			UpdateSummaryEmail::class, (int) $site->getId(), new Registry()
		);

		$this->assertContains($super->getEmail(), $recipients, 'Super User' . $this->dumpLog());
		$this->assertContains($admin->getEmail(), $recipients, 'Group administrator' . $this->dumpLog());
		$this->assertNotContains($viewer->getEmail(), $recipients, 'View-only member' . $this->dumpLog());
	}

	public function testReportWithEmailGroupsReachesMembersWithStringGroupIds(): void
	{
		$groupId = $this->createGroup(['panopticon.view']);

		$super  = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$member = $this->createUser(['parameters' => ['usergroups' => [(string) $groupId]]]);
		$site   = $this->createSite(['config' => json_encode(['config' => ['groups' => []]])]);

		$recipients = $this->sendSiteReport((int) $site->getId(), ['email_groups' => [$groupId]]);

		$this->assertContains($member->getEmail(), $recipients, 'Group member' . $this->dumpLog());
		$this->assertNotContains($super->getEmail(), $recipients, 'Super User outside the group' . $this->dumpLog());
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

		$addresses = [];

		foreach ($this->mailLog as $mail)
		{
			$addresses = array_merge($addresses, $mail);
		}

		return $addresses;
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

	private function dumpLog(): string
	{
		return "\n" . implode("\n", $this->taskLog->getArrayCopy());
	}

	private function makeSpyMailer(ArrayObject $log): object
	{
		return new class($log) {
			public string $Body = '';

			private array $recipients = [];

			public function __construct(public ArrayObject $log) {}

			public function initialiseWithTemplate(string $type, string $language = 'en-GB', array $replacements = []): void
			{
				$this->Body       = 'Rendered body for ' . $type;
				$this->recipients = [];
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
