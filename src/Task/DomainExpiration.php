<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Helper\LanguageListTrait;
use Akeeba\Panopticon\Library\Task\AbstractCallback;
use Akeeba\Panopticon\Library\Task\Attribute\AsTask;
use Akeeba\Panopticon\Library\Task\Status;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Task\Trait\EmailSendingTrait;
use Akeeba\Panopticon\Task\Trait\SiteNotificationEmailTrait;
use Awf\Registry\Registry;
use Awf\Uri\Uri;
use Awf\Utils\ArrayHelper;
use Exception;

/**
 * Handles the monitoring of domain expiration and sends notifications to site owners.
 *
 * @since   1.2.3
 */
#[AsTask(
	name: 'domainexpiration',
	description: 'PANOPTICON_TASKTYPE_DOMAINEXPIRATION'
)]
class DomainExpiration extends AbstractCallback
{
	use LanguageListTrait;
	use SiteNotificationEmailTrait;
	use EmailSendingTrait;

	/** @inheritDoc */
	public function __invoke(object $task, Registry $storage): int
	{
		$task->params ??= new Registry();
		$params       = ($task->params instanceof Registry) ? $task->params : new Registry($task->params);

		$limitStart = (int) $storage->get('limitStart', 0);
		$limit      = (int) $storage->get('limit', $params->get('limit', 100));
		$force      = (bool) $storage->get('force', $params->get('force', false));
		$filterIDs  = $storage->get('filter.ids', $params->get('ids', []));
		$warnDays   = $storage->get('warnDays', $params->get('warnDays', null));

		$siteIDs = $this->getSiteIDs($limitStart, $limit, $force, $filterIDs, $warnDays);

		if (empty($siteIDs))
		{
			$this->logger->info('No sites to process domain expiration for');

			return Status::OK->value;
		}

		$this->logger->info(
			sprintf(
				'Found a further %d site(s) to notify about domain expiration.',
				count($siteIDs)
			)
		);

		$siteIDs = ArrayHelper::toInteger($siteIDs, []);

		// Sites which are still not marked as emailed after this batch (failed send or failed marker save).
		$skipped = 0;

		foreach ($siteIDs as $site_id)
		{
			// Get the site object
			/** @var Site $site */
			$site = $this->container->mvcFactory->makeTempModel('Site');

			try
			{
				$site->findOrFail($site_id);
			}
			catch (Exception)
			{
				continue;
			}

			$this->logger->info(
				sprintf(
					'Sending email for site #%s (%s) - domain expiring on %s',
					$site->getId(),
					$site->name,
					$site->getConfig()->get('whois.expiration') ?? '(unknown)'
				)
			);

			/**
			 * The "already emailed" marker (auto_email.whois.expiration) must only be saved AFTER the email was sent
			 * successfully. Saving it first means a failed send loses the warning for good: the site is never selected
			 * again for this expiration date. The catch makes sure that a send which throws (today, or after a future
			 * change) neither aborts the rest of the batch nor marks the site as emailed.
			 */
			try
			{
				$this->sendExpirationNotification($site);
			}
			catch (\Throwable $e)
			{
				$this->logger->error(
					sprintf(
						'Error sending the domain expiration warning email for site #%d (%s); will retry on the next run: %s',
						$site->id, $site->name, $e->getMessage()
					)
				);

				$skipped++;

				continue;
			}

			$config       = $site->getConfig();
			$site->config = $config->set(
				'auto_email.whois.expiration',
				$config->get('whois.expiration')
			);

			// Save the configuration (three tries)
			$retry = -1;

			do
			{
				try
				{
					$retry++;

					$site->save(
						[
							'config' => $config->toString(),
						]
					);

					break;
				}
				catch (Exception $e)
				{
					if ($retry >= 3)
					{
						$this->logger->error(
							sprintf(
								'Error saving the information for site #%d (%s) after sending domain expiration warning email: %s',
								$site->id, $site->name, $e->getMessage()
							)
						);

						$skipped++;

						break;
					}

					$this->logger->warning(
						sprintf(
							'Failed saving the information for site #%d (%s) after sending domain expiration warning email (will retry): %s',
							$site->id, $site->name, $e->getMessage()
						)
					);

					sleep($retry);
				}
			} while ($retry < 3);
		}

		/**
		 * Without force, the marker is what stops a site from being selected again, so limitStart normally stays put.
		 * Sites left unmarked (failed send or marker save) would be selected again on the next resume and, if they keep
		 * failing, fill the batch forever. Skip past them: getSiteIDs() orders by ID, so they come before every site not
		 * yet processed. The task storage is reset once the task returns Status::OK, so they are retried on the next
		 * scheduled run.
		 */
		$storage->set('limitStart', $limitStart + ($force ? count($siteIDs) : $skipped));

		return Status::WILL_RESUME->value;
	}

	/**
	 * Retrieves an array of IDs of sites with expiring domain names.
	 *
	 * @param   int       $limitStart  The starting position of the result set. Should be 0.
	 * @param   int       $limit       The maximum number of results to retrieve.
	 * @param   bool      $force       Return sites even if we've already sent an email for the current expiration date.
	 * @param   mixed     $filterIDs   Limit results within these site IDs.
	 * @param   int|null  $warnDays    An optional number of days to check against the domain expiration date. If null, the per-site warning period is used (default: 180).
	 *
	 * @return  array  An array containing the retrieved site IDs.
	 * @since   1.1.0
	 */
	private function getSiteIDs(int $limitStart, int $limit, bool $force, mixed $filterIDs, ?int $warnDays): array
	{
		$db = $this->getContainer()->db;

		/**
		 * This is the kind of query we're building:
		 *
		 * SELECT `id`
		 * FROM #__sites
		 * WHERE
		 * `enabled` = 1
		 * AND JSON_EXTRACT(config, '$.whois.expiration') IS NOT NULL
		 * AND CAST(JSON_UNQUOTE(JSON_EXTRACT(config, '$.whois.expiration')) AS UNSIGNED) > 0
		 * AND DATE_SUB(
		 *   FROM_UNIXTIME(CAST(JSON_UNQUOTE(JSON_EXTRACT(config, '$.whois.expiration')) AS UNSIGNED)),
		 *   INTERVAL CAST(IFNULL(JSON_UNQUOTE(JSON_EXTRACT(config, '$.config.domain.warning')), 180) AS FLOAT) DAY
		 * ) <= NOW()
		 *
		 * The WHOIS expiration date is stored as a UNIX timestamp. An empty string or 0 means it is unknown; these sites
		 * are skipped. The JSON_UNQUOTE() calls are required: the site form saves the warning period as a JSON string,
		 * and casting a quoted JSON string does not reliably give the number it contains.
		 */
		$query = $db->getQuery(true)
			->select($db->quoteName('id'))
			->from($db->quoteName('#__sites'))
			->where($db->quoteName('enabled') . ' = 1');

		$expiration = 'CAST(JSON_UNQUOTE(' . $query->jsonExtract('config', '$.whois.expiration') . ') AS UNSIGNED)';

		$query->where(
			$query->jsonExtract('config', '$.whois.expiration') . ' IS NOT NULL'
		);
		$query->where($expiration . ' > 0');

		if (is_int($warnDays))
		{
			$query->where(
				'DATE_SUB(FROM_UNIXTIME(' . $expiration . '), INTERVAL ' . $warnDays . ' DAY) <= NOW()'
			);
		}
		else
		{
			$query->where(
				'DATE_SUB(FROM_UNIXTIME(' . $expiration . '), INTERVAL '
				. 'CAST(IFNULL(JSON_UNQUOTE(' . $query->jsonExtract('config', '$.config.domain.warning') . '), 180) AS FLOAT) DAY)'
				. ' <= NOW()'
			);
		}

		if (!$force)
		{
			$query->extendWhere(
				'AND', [
				$query->jsonExtract('config', '$.auto_email.whois.expiration') . ' IS NULL',
				'JSON_UNQUOTE(' . $query->jsonExtract('config', '$.auto_email.whois.expiration') . ') != JSON_UNQUOTE('
				. $query->jsonExtract('config', '$.whois.expiration') . ')',
			], 'OR'
			);
		}

		$filterIDs = ArrayHelper::toInteger($filterIDs, []);

		if (!empty($filterIDs))
		{
			$query->andWhere(
				$db->quoteName('id') . ' IN (' . implode(',', $filterIDs) . ')'
			);
		}

		// A stable order is required: __invoke() pages through the results with limitStart.
		$query->order($db->quoteName('id') . ' ASC');

		$siteIDs = $db->setQuery($query, $limitStart, $limit)->loadColumn() ?: [];

		return array_filter(ArrayHelper::toInteger($siteIDs, []));
	}

	/**
	 * Sends expiration notification email for a given site.
	 *
	 * @param   Site  $site  The site to send the notification for.
	 *
	 * @return  void
	 * @since   1.1.0
	 */
	protected function sendExpirationNotification(Site $site): void
	{
		// Ensure there are not stray transactions
		try
		{
			$this->container->db->transactionCommit();
		}
		catch (Exception)
		{
			// Okay...
		}

		$perLanguageVariables = [];
		$basicHtmlHelper      = $this->container->html->basic;
		$siteConfig           = $site->getConfig();
		// UNIX timestamps (or empty when unknown); the date helper needs the '@' prefix to read them as such.
		$created              = $siteConfig->get('whois.created');
		$expires              = $siteConfig->get('whois.expiration');

		foreach ($this->getAllKnownLanguages() as $lang)
		{
			$langObject = $this->getContainer()->languageFactory($lang);

			$perLanguageVariables[$lang] = [
				'CREATED'          => $created ? $basicHtmlHelper->date(
					'@' . $created,
					$langObject->text('DATE_FORMAT_LC7')
				) : '',
				'EXPIRATION'     => $expires ? $basicHtmlHelper->date(
					'@' . $expires,
					$langObject->text('DATE_FORMAT_LC7')
				) : ''
			];
		}

		$data = new Registry();
		$data->set('template', 'domain_expiring');
		$data->set(
			'email_variables', [
				// Necessary for the default language
				'DOMAIN'           => $siteConfig->get('whois.domain')
					?: Uri::getInstance($site->getBaseUrl())
						->getHost(),
				'CREATED'          => $created ? $basicHtmlHelper->date(
					'@' . $created,
					$this->getLanguage()->text('DATE_FORMAT_LC7')
				) : '',
				'EXPIRATION'       => $expires ? $basicHtmlHelper->date(
					'@' . $expires,
					$this->getLanguage()->text('DATE_FORMAT_LC7')
				) : '',
				'NAMESERVERS_HTML' => (function (Registry $siteConfig) {
					$nameServers = $siteConfig->get('whois.nameservers');

					if (empty($nameServers))
					{
						return '&ndash;';
					}

					$ret = "<ul>\n";

					foreach ($nameServers as $ns)
					{
						$ret .= sprintf("<li>%s</li>\n", htmlentities($ns));
					}

					return $ret . "</ul>";
				})(
					$siteConfig
				),
				'NAMESERVERS_TEXT' => (function (Registry $siteConfig) {
					$nameServers = $siteConfig->get('whois.nameservers');

					if (empty($nameServers))
					{
						return '–';
					}

					$ret = "";

					foreach ($nameServers as $ns)
					{
						$ret .= "- {$ns}\n";
					}

					return $ret;
				})(
					$siteConfig
				),
				// Untranslated
				'SITE_NAME'        => $site->name,
				'SITE_URL'         => $site->getBaseUrl(),
				'REGISTRAR'        => $siteConfig->get('whois.registrar'),
			]
		);
		$data->set('email_variables_by_lang', $perLanguageVariables);
		$data->set('audience', 'site');
		$data->set('email_cc', $this->getSiteNotificationEmails($siteConfig->toObject()));

		$this->logger->debug("Sending email domain_expiring (domain expiration warning)", $data->toArray());

		$this->enqueueEmail($data, $site->id, 'now');
	}


}