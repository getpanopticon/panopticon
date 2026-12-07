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
use Awf\Utils\ArrayHelper;
use Exception;

/**
 * Handles the monitoring of SSL/TLS certificate expiration and sends notifications to site owners.
 *
 * @since   1.1.0
 */
#[AsTask(
	name: 'ssltlsexpiration',
	description: 'PANOPTICON_TASKTYPE_SSLTLSEXPIRATION'
)]
class SSLTLSExpiration extends AbstractCallback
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
			$this->logger->info('No sites to process SSL/TLS expiration for');

			return Status::OK->value;
		}

		$this->logger->info(
			sprintf(
				'Found a further %d site(s) to notify about SSL/TLS certificate expiration.',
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
					'Sending email for site #%s (%s) - certificate expiring on %s',
					$site->getId(),
					$site->name,
					$site->getConfig()->get('ssl.validTo') ?? '(unknown)'
				)
			);

			/**
			 * The "already emailed" marker (auto_email.ssl.serial) must only be saved AFTER the email was sent
			 * successfully. Saving it first means a failed send loses the warning for good: the site is never selected
			 * again for this certificate. The catch makes sure that a send which throws (today, or after a future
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
						'Error sending the SSL/TLS expiration warning email for site #%d (%s); will retry on the next run: %s',
						$site->id, $site->name, $e->getMessage()
					)
				);

				$skipped++;

				continue;
			}

			$config       = $site->getConfig();
			$site->config = $config->set(
				'auto_email.ssl.serial',
				$config->get('ssl.serialHex')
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
								'Error saving the information for site #%d (%s) after sending SSL/TLS expiration warning email: %s',
								$site->id, $site->name, $e->getMessage()
							)
						);

						$skipped++;

						break;
					}

					$this->logger->warning(
						sprintf(
							'Failed saving the information for site #%d (%s) after sending SSL/TLS expiration warning email (will retry): %s',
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
	 * Retrieves an array of IDs of sites with expiring certificates.
	 *
	 * @param   int       $limitStart  The starting position of the result set. Should be 0.
	 * @param   int       $limit       The maximum number of results to retrieve.
	 * @param   bool      $force       Return sites even if we've already sent an email for the current certificate.
	 * @param   mixed     $filterIDs   Limit results within these site IDs.
	 * @param   int|null  $warnDays    An optional number of days to check against the SSL expiration date. If null, a default value of 7 will be used.
	 *
	 * @return  array  An array containing the retrieved site IDs.
	 * @since   1.1.0
	 */
	private function getSiteIDs(int $limitStart, int $limit, bool $force, mixed $filterIDs, ?int $warnDays): array
	{
		$db = $this->getContainer()->db;

		/**
		 * SELECT `id`
		 * FROM #__sites
		 * WHERE
		 * `enabled` = 1
		 * AND JSON_EXTRACT(config, '$.ssl.validTo') IS NOT NULL
		 * AND DATE_SUB(
		 *   CAST(JSON_UNQUOTE(JSON_EXTRACT(config, '$.ssl.validTo')) AS DATETIME),
		 *   INTERVAL CAST(IFNULL(JSON_UNQUOTE(JSON_EXTRACT(config, '$.config.ssl.warning')), 7) AS FLOAT) DAY
		 * ) <= NOW()
		 *
		 * The JSON_UNQUOTE() calls are required. On MariaDB, casting a raw JSON_EXTRACT() string result keeps the JSON
		 * quotes, so the DATETIME cast is NULL. On both MariaDB and MySQL, the FLOAT cast of a quoted JSON string (which
		 * is how the site form saves the warning period) is not the number it contains.
		 */
		$query = $db->getQuery(true)
			->select($db->quoteName('id'))
			->from($db->quoteName('#__sites'))
			->where($db->quoteName('enabled') . ' = 1');

		$query->where(
			$query->jsonExtract('config', '$.ssl.validTo') . ' IS NOT NULL'
		);

		if (is_int($warnDays))
		{
			$query->where(
				'DATE_SUB(CAST(JSON_UNQUOTE(' . $query->jsonExtract('config', '$.ssl.validTo') . ') AS DATETIME), INTERVAL '
				. $warnDays . ' DAY) <= NOW()'
			);
		}
		else
		{
			$query->where(
				'DATE_SUB(CAST(JSON_UNQUOTE(' . $query->jsonExtract('config', '$.ssl.validTo') . ') AS DATETIME), INTERVAL '
				. 'CAST(IFNULL(JSON_UNQUOTE(' . $query->jsonExtract('config', '$.config.ssl.warning') . '), 7) AS FLOAT) DAY)'
				. ' <= NOW()'
			);
		}

		if (!$force)
		{
			$query->extendWhere(
				'AND', [
				$query->jsonExtract('config', '$.auto_email.ssl.serial') . ' IS NULL',
				'JSON_UNQUOTE(' . $query->jsonExtract('config', '$.auto_email.ssl.serial') . ') != JSON_UNQUOTE('
				. $query->jsonExtract('config', '$.ssl.serialHex') . ')',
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
		$validTo              = $siteConfig->get('ssl.validTo');
		$validFrom            = $siteConfig->get('ssl.validFrom');

		foreach ($this->getAllKnownLanguages() as $lang)
		{
			$langObject = $this->getContainer()->languageFactory($lang);

			$perLanguageVariables[$lang] = [
				'DATE'          => $validTo ? $basicHtmlHelper->date(
					$validTo,
					$langObject->text('DATE_FORMAT_LC7')
				) : '',
				'DATE_FROM'     => $validFrom ? $basicHtmlHelper->date(
					$validFrom,
					$langObject->text('DATE_FORMAT_LC7')
				) : '',
				'CERT_VERIFIED' => $langObject->text($siteConfig->get('ssl.verified') ? 'AWF_YES' : 'AWF_NO'),
			];
		}

		$data = new Registry();
		$data->set('template', 'ssl_tls_expiring');
		$data->set(
			'email_variables', [
				// Necessary for the default language
				'DATE'          => $validTo ? $basicHtmlHelper->date(
					$validTo,
					$this->getLanguage()->text('DATE_FORMAT_LC7')
				) : '',
				'DATE_FROM'     => $validFrom ? $basicHtmlHelper->date(
					$validFrom,
					$this->getLanguage()->text('DATE_FORMAT_LC7')
				) : '',
				'CERT_VERIFIED' => $this->getLanguage()->text($siteConfig->get('ssl.verified') ? 'AWF_YES' : 'AWF_NO'),
				// Untranslated
				'SITE_NAME'       => $site->name,
				'SITE_URL'        => $site->getBaseUrl(),
				'CERT_HASH'       => $siteConfig->get('ssl.hash'),
				'CERT_SERIAL'     => $siteConfig->get('ssl.serialHex'),
				'CERT_TYPE'       => $siteConfig->get('ssl.type'),
				'CERT_VALID_FROM' => $siteConfig->get('ssl.validFrom'),
				'CERT_VALID_TO'   => $siteConfig->get('ssl.validTo'),
				'CERT_CN'         => implode(', ', $siteConfig->get('ssl.commonName', [])),
				'CERT_ISSUER_CN'  => $siteConfig->get('ssl.issuerCommonName'),
				'CERT_ISSUER_ORG' => $siteConfig->get('ssl.issuerOrganisation'),
			]
		);
		$data->set('email_variables_by_lang', $perLanguageVariables);
		$data->set('audience', 'site');
		$data->set('email_cc', $this->getSiteNotificationEmails($siteConfig->toObject()));

		$this->logger->debug("Sending email ssl_tls_expiring (SSL/TLS certificate expiration warning)", $data->toArray());

		$this->enqueueEmail($data, $site->id, 'now');
	}


}