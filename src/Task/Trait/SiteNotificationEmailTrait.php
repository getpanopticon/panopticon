<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Task\Trait;

use Awf\Utils\ArrayHelper;
use Akeeba\Panopticon\Model\Site;
use Awf\Registry\Registry;

defined('AKEEBA') || die;

trait SiteNotificationEmailTrait
{
	/**
	 * Of the user groups chosen to receive a site's report, keep those which are groups of the site.
	 *
	 * Task parameters are written by whoever manages the site's reports. Without this they could have Panopticon email
	 * any group of users. An empty result means the report goes to the usual recipients.
	 *
	 * @param   int[]  $groups  The group IDs in the task parameters
	 * @param   Site   $site    The site the report is about
	 *
	 * @return  int[]
	 * @since   __DEPLOY_VERSION__
	 */
	protected function limitToSiteGroups(array $groups, Site $site): array
	{
		$siteGroups = ArrayHelper::toInteger((array) ($site->getConfig()->get('config.groups', []) ?: []));

		return array_values(array_intersect($groups, $siteGroups));
	}

	protected function getSiteNotificationEmails(?object $siteConfig): array
	{
		// Site::getConfig() returns a Registry, which has no `config` property to read
		if ($siteConfig instanceof Registry)
		{
			$siteConfig = $siteConfig->toObject();
		}

		$addresses = array_map(
			function (string $item)
			{
				$item = trim($item);

				if (!str_contains($item, '<'))
				{
					return [$item, ''];
				}

				[$name, $email] = explode('<', $item, 2);
				$name  = trim($name);
				$email = trim(
					str_contains($email, '>')
						? substr($email, 0, strrpos($email, '>'))
						: $email
				);

				return [$email, $name];
			},
			explode(',', $siteConfig?->config?->core_update?->email?->cc ?? "")
		);

		// An unset or sloppily written list yields entries without an address
		return array_values(array_filter($addresses, fn(array $address) => $address[0] !== ''));
	}
}