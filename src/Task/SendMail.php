<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Library\Notification\RecipientResolver;
use Akeeba\Panopticon\Library\Queue\QueueTypeEnum;
use Akeeba\Panopticon\Library\Task\AbstractCallback;
use Akeeba\Panopticon\Library\Task\Attribute\AsTask;
use Akeeba\Panopticon\Library\Task\Status;
use Akeeba\Panopticon\Model\Site;
use Awf\Registry\Registry;
use Awf\Timer\Timer;
use Awf\Utils\ArrayHelper;

#[AsTask(
	name: 'sendmail',
	description: 'PANOPTICON_TASKTYPE_SENDMAIL'
)]
class SendMail extends AbstractCallback
{
	public function __invoke(object $task, Registry $storage): int
	{
		$task->params ??= new Registry();
		$params       = ($task->params instanceof Registry) ? $task->params : new Registry($task->params);
		$timeLimit    = $params->get('timelimit', 60);
		$bias         = $params->get('bias', 75);

		$mailQueue = $this->container->queueFactory->makeQueue(QueueTypeEnum::MAIL->name);
		$timer     = new Timer($timeLimit, $bias);

		while ($queueItem = $mailQueue->pop())
		{
			// Get the parameters for sending an email
			$sendingParams    = new Registry($queueItem->getData() ?? '{}');
			$template         = $sendingParams->get('template');
			$fallbackLanguage = $sendingParams->get('language', 'en-GB');
			$variables        = $sendingParams->get('email_variables', []);
			$variablesByLang  = (array) $sendingParams->get('email_variables_by_lang', []);
			$permissions      = $sendingParams->get('permissions', []) ?? [];
			$permissions      = is_array($permissions) ? $permissions : [];
			$recipientId      = $sendingParams->get('recipient_id', null);
			$cc               = $sendingParams->get('email_cc');
			$cc               = is_array($cc) ? $cc : explode(',', (string) $cc);
			$cc               = $this->removeEmptyAddresses(
				array_map(fn($x) => is_array($x) ? $x : [trim((string) $x), ''], $cc)
			);
			$mailGroups       = $sendingParams->get('email_groups', null);
			$mailGroups       = empty($mailGroups) ? null : array_filter(ArrayHelper::toInteger($mailGroups));
			$onlyMailGroups   = (bool) $sendingParams->get('only_email_groups', false);

			// Attachment support: path to a file to attach, and optional group filter
			$attachment       = $sendingParams->get('email_attachment', null);
			$attachmentGroups = $sendingParams->get('email_attachment_groups', null);

			if (!empty($attachment) && !is_file($attachment))
			{
				$attachment = null;
			}

			$attachmentGroups = ($attachment !== null && $attachmentGroups !== null)
				? array_values(array_filter(ArrayHelper::toInteger((array) $attachmentGroups)))
				: null;

			if (empty($template))
			{
				$this->logger->error(
					sprintf(
						'Cannot send email template %s for site %d; mail template not found',
						$template, $queueItem->getSiteId()
					)
				);

				continue;
			}

			$this->logger->info(
				sprintf(
					'Sending email template %s for site %d',
					$template, $queueItem->getSiteId()
				)
			);

			// Get the site object
			/** @var Site $site */
			$site = $this->container->mvcFactory->makeTempModel('Site');

			try
			{
				$site->findOrFail($queueItem->getSiteId());
			}
			catch (\Exception $e)
			{
				$site = null;
			}

			if ($recipientId)
			{
				$user = Factory::getContainer()->userManager->getUser($recipientId);

				if ($user?->getId() != $recipientId)
				{
					continue;
				}

				$recipients = [
					[$user->getEmail(), $user->getName(), $user->getParameters()->toString()]
				];
			}
			else
			{
				$recipients = array_map(
					fn(object $o) => [$o->email, $o->name, $o->parameters],
					(new RecipientResolver($this->container))->findUsers(
						$onlyMailGroups ? [] : $permissions,
						$onlyMailGroups ? null : $site,
						$mailGroups,
						['name', 'email', 'parameters']
					)
				);
			}

			// An empty address must not count towards the number of recipients
			$recipients = $this->removeEmptyAddresses($recipients);

			if (empty($recipients) && empty($cc))
			{
				$this->logger->debug(
					sprintf(
						'Not sending email template %s for site %d; no recipients',
						$template, $queueItem->getSiteId()
					)
				);

				continue;
			}

			// Distribute recipients by language; when group-filtered attachments are in play, split
			// into two maps — one for recipients who receive the attachment and one who do not.
			$defaultLanguage      = $fallbackLanguage
				?: $this->getContainer()->appConfig->get('language', 'en-GB')
					?: 'en-GB';

			if ($attachment !== null && $attachmentGroups !== null)
			{
				// Attachment restricted to specific groups: split into two per-language maps.
				// CC recipients go into the no-attachment bucket (they are not Panopticon users).
				$recipientsWithAttach    = [];
				$recipientsWithoutAttach = ['en-GB' => $cc];

				foreach ($recipients as $recipient)
				{
					[$email, $name, $paramsJson] = $recipient;

					try
					{
						$uparams = json_decode($paramsJson ?? '{}', flags: JSON_THROW_ON_ERROR);
					}
					catch (\JsonException)
					{
						continue;
					}

					$language   = $uparams?->language ?? $defaultLanguage;
					$userGroups = array_values(
						array_filter(ArrayHelper::toInteger((array) ($uparams?->usergroups ?? [])))
					);

					if (!empty(array_intersect($userGroups, $attachmentGroups)))
					{
						$recipientsWithAttach[$language]   ??= [];
						$recipientsWithAttach[$language][] = [$email, $name];
					}
					else
					{
						$recipientsWithoutAttach[$language]   ??= [];
						$recipientsWithoutAttach[$language][] = [$email, $name];
					}
				}

				$this->sendLanguageBatches(
					$recipientsWithAttach, $template, $defaultLanguage,
					$variables, $variablesByLang, $attachment, $queueItem->getSiteId()
				);
				$this->sendLanguageBatches(
					$recipientsWithoutAttach, $template, $defaultLanguage,
					$variables, $variablesByLang, null, $queueItem->getSiteId()
				);
			}
			else
			{
				// No group filter: all recipients in one map; attach to all (or none if no attachment).
				$recipientsByLanguage = ['en-GB' => $cc];

				foreach ($recipients as $recipient)
				{
					[$email, $name, $paramsJson] = $recipient;

					try
					{
						$params = json_decode($paramsJson ?? '{}', flags: JSON_THROW_ON_ERROR);
					}
					catch (\JsonException)
					{
						continue;
					}

					$language                          = $params?->language ?? $defaultLanguage;
					$recipientsByLanguage[$language]   ??= [];
					$recipientsByLanguage[$language][] = [$email, $name];
				}

				$this->sendLanguageBatches(
					$recipientsByLanguage, $template, $defaultLanguage,
					$variables, $variablesByLang, $attachment, $queueItem->getSiteId()
				);
			}

			// Check for timeout
			if ($timer->getTimeLeft() <= 0)
			{
				break;
			}
		}

		return Status::OK->value;
	}

	/**
	 * Remove the entries without an email address.
	 *
	 * @param   array  $recipients  [[email, ...], ...]
	 */
	private function removeEmptyAddresses(array $recipients): array
	{
		return array_values(
			array_filter($recipients, fn(array $recipient) => trim((string) ($recipient[0] ?? '')) !== '')
		);
	}

	/**
	 * Send one email batch per language from the given recipients map.
	 *
	 * @param   array       $recipientsByLanguage  [lang => [[email, name], ...]]
	 * @param   string      $template              Mail template key
	 * @param   string      $defaultLanguage       Fallback language code
	 * @param   mixed       $variables             Global template variables
	 * @param   array       $variablesByLang       Per-language template variable overrides
	 * @param   string|null $attachment            Absolute path to attach, or null
	 * @param   int|null    $siteId                Site ID for log messages (null for system-level emails)
	 */
	private function sendLanguageBatches(
		array $recipientsByLanguage,
		string $template,
		string $defaultLanguage,
		mixed $variables,
		array $variablesByLang,
		?string $attachment,
		?int $siteId
	): void
	{
		$hasMultipleLanguages = count($recipientsByLanguage) > 1;

		foreach ($recipientsByLanguage as $language => $recipients)
		{
			if (empty($recipients))
			{
				continue;
			}

			if ($hasMultipleLanguages)
			{
				if (empty($language))
				{
					$language = $defaultLanguage;

					$this->logger->info(
						sprintf(
							'Sending email template %s for site %d and default language (%s)',
							$template, $siteId, $defaultLanguage
						)
					);
				}
				else
				{
					$this->logger->info(
						sprintf(
							'Sending email template %s for site %d and language %s',
							$template, $siteId, $language
						)
					);
				}
			}

			$varsForThisLang = (array) ($variablesByLang[$language] ?? []);
			$mailer          = clone $this->container->mailer;
			$mailer->initialiseWithTemplate(
				$template, $language, array_merge((array) $variables, $varsForThisLang)
			);

			if (empty($mailer->Body) && $language != 'en-GB' && $language != $defaultLanguage)
			{
				$this->logger->notice(
					sprintf(
						'Email template %s does not exist for language %s; I will retry using the default language (%s).',
						$template, $language, $defaultLanguage
					)
				);

				$language        = $defaultLanguage;
				$varsForThisLang = (array) ($variablesByLang[$language] ?? []);
				$mailer          = clone $this->container->mailer;
				$mailer->initialiseWithTemplate(
					$template, $language, array_merge((array) $variables, $varsForThisLang)
				);
			}

			if (empty($mailer->Body) && $language != 'en-GB' && $language == $defaultLanguage)
			{
				$this->logger->notice(
					sprintf(
						'Email template %s does not exist for the default language %s; I will retry using en-GB.',
						$template, $language
					)
				);

				$language        = 'en-GB';
				$varsForThisLang = (array) ($variablesByLang[$language] ?? []);
				$mailer          = clone $this->container->mailer;
				$mailer->initialiseWithTemplate(
					$template, $language, array_merge((array) $variables, $varsForThisLang)
				);
			}

			if (empty($mailer->Body))
			{
				$this->logger->debug(
					sprintf(
						'Not sending email template %s for site %d; mail template empty',
						$template, $siteId
					)
				);

				continue;
			}

			if (!empty($attachment) && is_file($attachment))
			{
				$mailer->addAttachment($attachment, basename($attachment), 'base64', 'text/plain');
			}

			$this->sendToRecipients($mailer, $recipients, $template, $siteId);
		}
	}

	/**
	 * Send a prepared message without showing any recipient the address of another.
	 *
	 * A lone recipient is addressed directly. Several of them either all get blind copies of one message, which PHPMailer
	 * then addresses to "undisclosed-recipients:;", or one message each, depending on the mail_multi_recipient option.
	 *
	 * @param   object    $mailer      The mailer, with its subject, body and attachments already set up
	 * @param   array     $recipients  [[email, name], ...]
	 * @param   string    $template    Mail template key, for log messages
	 * @param   int|null  $siteId      Site ID for log messages (null for system-level emails)
	 */
	private function sendToRecipients(object $mailer, array $recipients, string $template, ?int $siteId): void
	{
		// PHPMailer ignores repeated addresses within a message, not across messages
		$unique = [];

		foreach ($recipients as $recipient)
		{
			$unique[strtolower(trim((string) $recipient[0]))] ??= $recipient;
		}

		$individually = $this->getContainer()->appConfig->get('mail_multi_recipient', 'undisclosed') === 'individual';
		$messages     = $individually ? array_chunk($unique, 1) : [array_values($unique)];

		// All messages of this batch go over the same SMTP connection
		$mailer->SMTPKeepAlive = count($messages) > 1;

		foreach ($messages as $message)
		{
			$mailer->clearAllRecipients();

			$method = count($message) === 1 ? 'addRecipient' : 'addBCC';

			foreach ($message as [$email, $name])
			{
				$mailer->{$method}($email, $name);
			}

			try
			{
				$mailer->Send();

				$this->logger->debug(
					sprintf(
						'Sent email template %s for site %d',
						$template, $siteId
					)
				);
			}
			catch (\Throwable $e)
			{
				$this->logger->error(
					sprintf(
						'Not sent email template %s for site %d: %s',
						$template, $siteId, $e->getMessage()
					)
				);
			}
		}

		$mailer->smtpClose();
	}
}