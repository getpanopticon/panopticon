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
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use ArrayObject;
use Awf\Registry\Registry;
use Awf\User\User;

/**
 * Tests for the SendMail task — the consumer end of the email stack.
 *
 * Regression coverage for gh-1009: a NULL siteId is the legitimate marker for a system-level
 * (siteless) email (extension-install summary, self-update finder, account emails). The private
 * helper SendMail::sendLanguageBatches() had typed its $siteId parameter as a non-nullable int,
 * so every siteless email threw a TypeError instead of being sent. These tests exercise the full
 * SendMail::__invoke() flow and the helper directly with BOTH an integer and a null siteId.
 *
 * The two external effects are neutralised so the tests are deterministic and send no real email:
 *   - the mailer service is replaced with a spy that records sends instead of dispatching them;
 *   - the queue factory is replaced with an in-memory queue (the real MySQLQueue issues its own
 *     COMMIT, which would break the test's enclosing rollback transaction).
 * The Site model lookup is side-stepped by driving the recipient_id code path.
 *
 * @since 1.4.0
 */
class SendMailTest extends AbstractIntegrationTestCase
{
	private mixed $originalMailer = null;

	private mixed $originalQueueFactory = null;

	private mixed $originalMultiRecipient = null;

	private ArrayObject $mailLog;

	private ArrayObject $closedConnections;

	protected function setUp(): void
	{
		parent::setUp();

		$this->mailLog = new ArrayObject();

		// Never dispatch real email: swap the mailer for a recording spy. The service may already be
		// resolved (frozen) on the shared container, so unset it before overriding.
		$this->originalMailer = $this->container->mailer;
		unset($this->container['mailer']);
		$this->container['mailer'] = $this->makeSpyMailer($this->mailLog);

		$this->originalMultiRecipient = $this->container->appConfig->get('mail_multi_recipient', 'undisclosed');
		$this->container->appConfig->set('mail_multi_recipient', 'undisclosed');
	}

	protected function tearDown(): void
	{
		$this->container->appConfig->set('mail_multi_recipient', $this->originalMultiRecipient);

		// Restore the real services on the shared container singleton.
		if ($this->originalMailer !== null)
		{
			unset($this->container['mailer']);
			$this->container['mailer'] = $this->originalMailer;
			$this->originalMailer      = null;
		}

		if ($this->originalQueueFactory !== null)
		{
			unset($this->container['queueFactory']);
			$this->container['queueFactory'] = $this->originalQueueFactory;
			$this->originalQueueFactory      = null;
		}

		parent::tearDown();
	}

	public function testInvokeSendsSystemLevelEmailWithNullSiteId(): void
	{
		$user = $this->createUser();

		$this->seedMailQueue([[$this->makeMailItemData($user), null]]);

		$task = new SendMail($this->container);

		// Before the fix this throws:
		// "sendLanguageBatches(): Argument #7 ($siteId) must be of type int, null given".
		$task->__invoke((object) [], new Registry());

		$this->assertCount(1, $this->mailLog, 'The system-level (null siteId) email must be sent.');
		$this->assertSame([$user->getEmail()], $this->mailLog[0]['to']);
	}

	public function testInvokeSendsSiteScopedEmailWithIntegerSiteId(): void
	{
		$user = $this->createUser();

		$this->seedMailQueue([[$this->makeMailItemData($user), 4242]]);

		$task = new SendMail($this->container);

		$task->__invoke((object) [], new Registry());

		$this->assertCount(1, $this->mailLog, 'The site-scoped (integer siteId) email must be sent.');
		$this->assertSame([$user->getEmail()], $this->mailLog[0]['to']);
	}

	/**
	 * Pin the specific method whose signature regressed: it must accept a null siteId and render
	 * it as "site 0" in its log messages, exactly as the pre-refactor inline code did.
	 */
	public function testSendLanguageBatchesAcceptsNullSiteId(): void
	{
		$task       = new SendMail($this->container);
		$recipients = ['en-GB' => [['recipient@example.test', 'Recipient']]];

		$this->invokeSendLanguageBatches($task, $recipients, null);

		$this->assertCount(1, $this->mailLog);
	}

	public function testSendLanguageBatchesAcceptsIntegerSiteId(): void
	{
		$task       = new SendMail($this->container);
		$recipients = ['en-GB' => [['recipient@example.test', 'Recipient']]];

		$this->invokeSendLanguageBatches($task, $recipients, 123);

		$this->assertCount(1, $this->mailLog);
	}

	public static function addressProvider(): array
	{
		return [
			'empty CC placeholder'  => [true, [['', '']], ['USER']],
			'empty CC string'       => [true, '', ['USER']],
			'blanks among the CC'   => [true, [[' ', ''], ['cc@example.test', '']], ['cc@example.test', 'USER']],
			'CC given as a string'  => [false, 'a@example.test, ,b@example.test', ['a@example.test', 'b@example.test']],
			'only CC, no users'     => [false, [['', ''], ['cc@example.test', '']], ['cc@example.test']],
		];
	}

	/**
	 * Empty addresses are dropped. A lone address is the recipient; several of them are all BCC.
	 *
	 * @dataProvider addressProvider
	 */
	public function testEmptyAddressesAreNeverUsed(bool $hasUser, array|string $cc, array $expected): void
	{
		$user     = $this->createUser();
		$data     = ['template' => 'test_template', 'email_cc' => $cc] + ($hasUser ? ['recipient_id' => $user->getId()] : []);
		$expected = array_map(fn(string $x) => $x === 'USER' ? $user->getEmail() : $x, $expected);

		$this->seedMailQueue([[json_encode($data), null]]);

		(new SendMail($this->container))((object) [], new Registry());

		$this->assertCount(1, $this->mailLog);
		$this->assertSame(count($expected) === 1 ? $expected : [], $this->mailLog[0]['to']);
		$this->assertSame(count($expected) === 1 ? [] : $expected, $this->mailLog[0]['bcc']);
	}

	/**
	 * gh-1132: nobody's address may be visible to the other recipients.
	 */
	public function testSeveralRecipientsAreAllBlindCopies(): void
	{
		$this->invokeSendLanguageBatches(new SendMail($this->container), $this->threeRecipients(), null);

		$this->assertCount(1, $this->mailLog);
		$this->assertSame([], $this->mailLog[0]['to']);
		$this->assertSame(['a@example.test', 'b@example.test', 'c@example.test'], $this->mailLog[0]['bcc']);
	}

	public function testIndividualModeSendsOneEmailPerRecipientOverOneConnection(): void
	{
		$this->container->appConfig->set('mail_multi_recipient', 'individual');

		$this->invokeSendLanguageBatches(new SendMail($this->container), $this->threeRecipients(), null);

		$this->assertSame(
			[['a@example.test'], ['b@example.test'], ['c@example.test']],
			array_column($this->mailLog->getArrayCopy(), 'to')
		);
		$this->assertSame([[], [], []], array_column($this->mailLog->getArrayCopy(), 'bcc'));
		$this->assertSame([true, true, true], array_column($this->mailLog->getArrayCopy(), 'keepAlive'));
		$this->assertSame(1, $this->closedConnections->count());
	}

	public function testIndividualModeCarriesOnAfterAFailedRecipient(): void
	{
		$this->container->appConfig->set('mail_multi_recipient', 'individual');

		$recipients = ['en-GB' => [['a@example.test', ''], ['fail@example.test', ''], ['c@example.test', '']]];

		$this->invokeSendLanguageBatches(new SendMail($this->container), $recipients, null);

		$this->assertSame(
			[['a@example.test'], ['c@example.test']], array_column($this->mailLog->getArrayCopy(), 'to')
		);
		$this->assertSame(1, $this->closedConnections->count());
	}

	public static function modeProvider(): array
	{
		return ['undisclosed' => ['undisclosed'], 'individual' => ['individual']];
	}

	/**
	 * The same address given twice is one recipient, who must get one email addressed to them.
	 *
	 * @dataProvider modeProvider
	 */
	public function testRepeatedAddressGetsOneEmail(string $mode): void
	{
		$this->container->appConfig->set('mail_multi_recipient', $mode);

		$recipients = ['en-GB' => [['a@example.test', ''], ['A@Example.test', 'Again']]];

		$this->invokeSendLanguageBatches(new SendMail($this->container), $recipients, null);

		$this->assertCount(1, $this->mailLog);
		$this->assertSame(['a@example.test'], $this->mailLog[0]['to']);
		$this->assertSame([], $this->mailLog[0]['bcc']);
	}

	public function testNoEmailIsSentWithoutAnyAddress(): void
	{
		$data = ['template' => 'test_template', 'email_cc' => [['', ''], [' ', 'Nobody']]];

		$this->seedMailQueue([[json_encode($data), null]]);

		(new SendMail($this->container))((object) [], new Registry());

		$this->assertCount(0, $this->mailLog);
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	private function threeRecipients(): array
	{
		return ['en-GB' => [['a@example.test', 'A'], ['b@example.test', 'B'], ['c@example.test', 'C']]];
	}

	/**
	 * Build the JSON data for a mail-queue item addressed to a specific user (recipient_id path),
	 * which keeps recipient resolution deterministic and independent of the Site model.
	 */
	private function makeMailItemData(User $user): string
	{
		$data = new Registry();
		$data->set('template', 'test_template');
		$data->set('language', 'en-GB');
		$data->set('recipient_id', $user->getId());
		$data->set('email_variables', ['FOO' => 'bar']);

		return $data->toString();
	}

	/**
	 * Replace the container's queue factory with an in-memory one seeded with mail items.
	 *
	 * @param   array<array{0: string, 1: int|null}>  $items  [ [itemDataJson, siteId], ... ]
	 */
	private function seedMailQueue(array $items): void
	{
		$queue = $this->makeInMemoryQueue();

		foreach ($items as [$itemData, $siteId])
		{
			$queue->push(new QueueItem($itemData, QueueTypeEnum::MAIL->value, $siteId));
		}

		$this->originalQueueFactory = $this->container->queueFactory;
		unset($this->container['queueFactory']);
		$this->container['queueFactory'] = new class($queue) {
			public function __construct(private readonly QueueInterface $queue) {}

			public function makeQueue(string $queueIdentifier): QueueInterface
			{
				return $this->queue;
			}
		};
	}

	/**
	 * Call the private SendMail::sendLanguageBatches() with the minimum arguments, varying siteId.
	 */
	private function invokeSendLanguageBatches(SendMail $task, array $recipients, ?int $siteId): void
	{
		$method = new \ReflectionMethod($task, 'sendLanguageBatches');
		$method->setAccessible(true);
		$method->invoke($task, $recipients, 'test_template', 'en-GB', [], [], null, $siteId);
	}

	/**
	 * A spy mailer: duck-typed against the methods SendMail uses. It records each Send() into the
	 * shared log instead of dispatching, and stays clone-safe (SendMail clones the mailer per
	 * language batch) because the logs are shared ArrayObjects. Sending to fail@example.test throws.
	 */
	private function makeSpyMailer(ArrayObject $log): object
	{
		$this->closedConnections = new ArrayObject();

		return new class($log, $this->closedConnections) {
			public string $Body = '';

			public bool $SMTPKeepAlive = false;

			private array $to = [];

			private array $bcc = [];

			public function __construct(public ArrayObject $log, public ArrayObject $closed) {}

			public function initialiseWithTemplate(string $type, string $language = 'en-GB', array $replacements = []): void
			{
				// Pretend the template exists so a send actually happens.
				$this->Body = 'Rendered body for ' . $type . ' (' . $language . ')';
				$this->clearAllRecipients();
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

			public function addAttachment(
				$attachment, $name = '', $encoding = 'base64', $type = 'application/octet-stream', $disposition = 'attachment'
			): void
			{
				// no-op
			}

			public function Send(): bool
			{
				if (in_array('fail@example.test', $this->to))
				{
					throw new \RuntimeException('Recipient refused');
				}

				$this->log[] = [
					'to'        => $this->to,
					'bcc'       => $this->bcc,
					'keepAlive' => $this->SMTPKeepAlive,
					'body'      => $this->Body,
				];

				return true;
			}

			public function smtpClose(): void
			{
				$this->closed[] = true;
			}
		};
	}

	/**
	 * A minimal in-memory queue implementing QueueInterface. Avoids the real MySQLQueue, whose
	 * push()/pop() open their own DB transactions and would break the test's rollback isolation.
	 */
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
