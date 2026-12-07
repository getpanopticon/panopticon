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
use Akeeba\Panopticon\Library\Queue\QueueTypeEnum;
use Akeeba\Panopticon\Task\SendMail;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use ArrayObject;
use Awf\Registry\Registry;

/**
 * A task log attached to an email may hold sensitive details. Only recipients who can manage the site get it, whether
 * or not attachment groups are configured. Viewers who receive the site's emails get the email without the log.
 */
class SendMailLogAttachmentTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	private mixed $originalMailer = null;

	private mixed $originalQueueFactory = null;

	private mixed $originalSuperuserSiteEmails = null;

	private ArrayObject $mailLog;

	private string $logFile;

	protected function setUp(): void
	{
		parent::setUp();

		$this->mailLog = new ArrayObject();
		$this->logFile = tempnam(sys_get_temp_dir(), 'pnpt');
		file_put_contents($this->logFile, 'log');

		$this->originalMailer       = $this->container->mailer;
		$this->originalQueueFactory = $this->container->queueFactory;
		unset($this->container['mailer'], $this->container['queueFactory']);
		$this->container['mailer']       = $this->makeSpyMailer($this->mailLog);

		$this->originalSuperuserSiteEmails = $this->container->appConfig->get('superuser_site_emails', true);
		$this->container->appConfig->set('superuser_site_emails', true);
	}

	protected function tearDown(): void
	{
		@unlink($this->logFile);

		unset($this->container['mailer'], $this->container['queueFactory']);
		$this->container['mailer']       = $this->originalMailer;
		$this->container['queueFactory'] = $this->originalQueueFactory;
		$this->container->appConfig->set('superuser_site_emails', $this->originalSuperuserSiteEmails);

		parent::tearDown();
	}

	public function testWithoutAttachmentGroupsOnlyThoseWhoManageTheSiteGetTheLog(): void
	{
		$managerGroup = $this->makeGroup('manager');
		$viewerGroup  = $this->makeGroup('viewer', false, true);
		$super        = $this->makeAccessUser('super');
		$manager      = $this->makeAccessUser('plain', [$managerGroup]);
		$viewer       = $this->makeAccessUser('plain', [$viewerGroup]);
		$owner        = $this->makeAccessUser('selfserve');
		$site         = $this->makeAccessSite((int) $owner->getId(), [$managerGroup, $viewerGroup]);

		$attached = $this->send((int) $site->getId(), []);

		$this->assertSame(true, $attached[$super->getEmail()] ?? null, 'Superuser');
		$this->assertSame(true, $attached[$manager->getEmail()] ?? null, 'Manager');
		$this->assertSame(true, $attached[$owner->getEmail()] ?? null, 'Self-serve owner');
		$this->assertArrayHasKey($viewer->getEmail(), $attached, 'The Viewer must still get the email');
		$this->assertSame(false, $attached[$viewer->getEmail()], 'Viewer must not get the log');
	}

	public function testAttachmentGroupsCannotGiveTheLogToViewers(): void
	{
		$managerGroup = $this->makeGroup('manager');
		$viewerGroup  = $this->makeGroup('viewer', false, true);
		$manager      = $this->makeAccessUser('plain', [$managerGroup]);
		$otherManager = $this->makeAccessUser('plain', [$managerGroup]);
		$viewer       = $this->makeAccessUser('plain', [$viewerGroup]);
		$site         = $this->makeAccessSite(null, [$managerGroup, $viewerGroup]);

		// The attachment groups name the viewer group only
		$attached = $this->send((int) $site->getId(), [$viewerGroup]);

		$this->assertSame(false, $attached[$viewer->getEmail()] ?? null, 'Viewer in the attachment group');
		$this->assertSame(false, $attached[$manager->getEmail()] ?? null, 'Manager outside the attachment group');

		// The attachment groups name the manager group
		$this->mailLog->exchangeArray([]);
		$attached = $this->send((int) $site->getId(), [$managerGroup]);

		$this->assertSame(true, $attached[$manager->getEmail()] ?? null, 'Manager in the attachment group');
		$this->assertSame(true, $attached[$otherManager->getEmail()] ?? null, 'Manager in the attachment group');
		$this->assertSame(false, $attached[$viewer->getEmail()] ?? null, 'Viewer outside the attachment group');
	}

	public function testViewerWhoIsAlsoInAnAttachmentGroupThroughAManagerGroupOfAnotherSiteGetsNoLog(): void
	{
		$viewerGroup = $this->makeGroup('viewer', false, true);
		$otherGroup  = $this->makeGroup('manager');
		$viewer      = $this->makeAccessUser('plain', [$viewerGroup, $otherGroup]);
		$site        = $this->makeAccessSite(null, [$viewerGroup]);

		$attached = $this->send((int) $site->getId(), [$otherGroup]);

		$this->assertSame(false, $attached[$viewer->getEmail()] ?? null);
	}

	public function testCcAddressesGetTheLogWhenNoAttachmentGroupsAreSet(): void
	{
		$viewerGroup = $this->makeGroup('viewer', false, true);
		$viewer      = $this->makeAccessUser('plain', [$viewerGroup]);
		$site        = $this->makeAccessSite(null, [$viewerGroup]);

		$attached = $this->send((int) $site->getId(), [], 'cc@example.com');

		$this->assertSame(true, $attached['cc@example.com'] ?? null, 'CC address, no attachment groups (as in 2.5.0)');
		$this->assertSame(false, $attached[$viewer->getEmail()] ?? null, 'A Viewer still never gets the log');
	}

	public function testCcAddressesGetNoLogWhenAttachmentGroupsAreSet(): void
	{
		$managerGroup = $this->makeGroup('manager');
		$manager      = $this->makeAccessUser('plain', [$managerGroup]);
		$site         = $this->makeAccessSite(null, [$managerGroup]);

		$attached = $this->send((int) $site->getId(), [$managerGroup], 'cc@example.com');

		$this->assertSame(false, $attached['cc@example.com'] ?? null, 'CC address, attachment groups set (as in 2.5.0)');
		$this->assertSame(true, $attached[$manager->getEmail()] ?? null, 'Manager in the attachment group');
	}

	/**
	 * Queue a site email with a log attached, run the sender, and return [address => got the attachment?].
	 *
	 * @param   int[]  $attachmentGroups  The attachment groups to put in the mail data; empty: none given
	 */
	private function send(int $siteId, array $attachmentGroups, string $cc = ''): array
	{
		$data = new Registry();
		$data->set('template', 'test_template');
		$data->set('language', 'en-GB');
		$data->set('audience', 'site');
		$data->set('email_attachment', $this->logFile);

		if ($cc !== '')
		{
			$data->set('email_cc', $cc);
		}

		if (!empty($attachmentGroups))
		{
			$data->set('email_attachment_groups', $attachmentGroups);
		}

		$queue = $this->makeInMemoryQueue();
		$queue->push(new QueueItem($data->toString(), QueueTypeEnum::MAIL->value, $siteId));

		unset($this->container['queueFactory']);
		$this->container['queueFactory'] = new class($queue) {
			public function __construct(private readonly QueueInterface $queue) {}

			public function makeQueue(string $queueIdentifier): QueueInterface
			{
				return $this->queue;
			}
		};

		$this->loginAs(0);
		(new SendMail($this->container))((object) [], new Registry());

		$result = [];

		foreach ($this->mailLog as $mail)
		{
			foreach (array_merge($mail['to'], $mail['bcc']) as $address)
			{
				$result[$address] = $mail['attached'];
			}
		}

		return $result;
	}

	private function makeSpyMailer(ArrayObject $log): object
	{
		return new class($log) {
			public string $Body = '';

			public bool $SMTPKeepAlive = false;

			private array $to = [];

			private array $bcc = [];

			private bool $attached = false;

			public function __construct(public ArrayObject $log) {}

			public function initialiseWithTemplate(string $type, string $language = 'en-GB', array $replacements = []): void
			{
				$this->Body = 'Rendered body for ' . $type;
				$this->clearAllRecipients();
				$this->attached = false;
			}

			public function clearAllRecipients(): void
			{
				$this->to  = [];
				$this->bcc = [];
			}

			public function addRecipient($recipient, $name = ''): void
			{
				$this->to[] = $recipient;
			}

			public function addBCC($bcc, $name = ''): void
			{
				$this->bcc[] = $bcc;
			}

			public function addAttachment($attachment, $name = '', $encoding = 'base64', $type = 'application/octet-stream', $disposition = 'attachment'): void
			{
				$this->attached = true;
			}

			public function Send(): bool
			{
				$this->log[] = ['to' => $this->to, 'bcc' => $this->bcc, 'attached' => $this->attached];

				return true;
			}

			public function smtpClose(): void
			{
			}
		};
	}

	private function makeInMemoryQueue(): QueueInterface
	{
		return new class implements QueueInterface {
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
}
