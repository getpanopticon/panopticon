<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Notification;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Model\Site;
use Awf\Container\Container;
use Awf\Database\Query;
use Awf\Registry\Registry;
use Awf\Utils\ArrayHelper;

/**
 * Resolves the recipient user IDs for an outgoing notification (email, Web Push, or any
 * notification-channel plugin listening to onNotificationSend).
 *
 * @since  __DEPLOY_VERSION__
 */
class RecipientResolver
{
	public const AUDIENCE_SITE = 'site';

	public const AUDIENCE_SUPERUSERS = 'superusers';

	private Container $container;

	public function __construct(?Container $container = null)
	{
		$this->container = $container ?? Factory::getContainer();
	}

	/**
	 * Resolve the recipient user IDs for a notification, given the same data Registry used by
	 * EmailSendingTrait::enqueueEmail().
	 *
	 * @param   Registry  $data    The mail data registry (recipient_id, audience, email_groups, ...)
	 * @param   int|null  $siteId  The site ID this notification refers to
	 *
	 * @return  int[]
	 * @since   __DEPLOY_VERSION__
	 */
	public function resolveUserIds(Registry $data, ?int $siteId): array
	{
		$recipientId = $data->get('recipient_id', null);

		if ($recipientId)
		{
			return [(int) $recipientId];
		}

		$mailGroups     = $data->get('email_groups', null);
		$mailGroups     = empty($mailGroups) ? null : array_filter(ArrayHelper::toInteger($mailGroups));
		$onlyMailGroups = (bool) $data->get('only_email_groups', false);

		return $onlyMailGroups
			? $this->getRecipientUserIds(null, null, $mailGroups)
			: $this->getRecipientUserIds($this->getAudience($data, $siteId), $siteId, $mailGroups);
	}

	/**
	 * Which audience does this mail data ask for?
	 *
	 * Mail queued by 2.5.x carries a `permissions` list instead of `audience`. Those items survive the upgrade, so they
	 * are mapped here: a non-empty list with no site means the notification is about Panopticon itself (Superusers);
	 * with a site it is a site notification. In 2.5.x an empty or missing list matched nobody (only the mail groups),
	 * so it still does: such an item must never reach more people than it did before the upgrade.
	 *
	 * @param   Registry  $data    The mail data
	 * @param   int|null  $siteId  The site ID
	 *
	 * @return  string|null  'site', 'superusers', or NULL for no audience (only the mail groups)
	 * @since   __DEPLOY_VERSION__
	 */
	public function getAudience(Registry $data, ?int $siteId): ?string
	{
		$audience = $data->get('audience', null);

		if ($audience === self::AUDIENCE_SITE || $audience === self::AUDIENCE_SUPERUSERS)
		{
			return $audience;
		}

		if ($audience !== null)
		{
			return null;
		}

		// Legacy item (a `permissions` list)
		$permissions = $data->get('permissions', null);

		if (!is_array($permissions) || empty($permissions))
		{
			return null;
		}

		return empty($siteId) ? self::AUDIENCE_SUPERUSERS : self::AUDIENCE_SITE;
	}

	/**
	 * Find the users of the audience, plus the members of the mail groups.
	 *
	 * @param   string|null  $audience    'site', 'superusers', or NULL for none (only the mail groups)
	 * @param   Site|null    $site        The site, for the 'site' audience
	 * @param   array|null   $mailGroups  Groups whose members are always included
	 * @param   string[]     $columns     The #__users columns to return
	 *
	 * @return  object[]
	 * @since   __DEPLOY_VERSION__
	 */
	public function findUsers(?string $audience, ?Site $site, ?array $mailGroups, array $columns): array
	{
		$db     = $this->container->db;
		$policy = $this->container->accessPolicy;
		$userIds = match ($audience)
		{
			self::AUDIENCE_SITE => $policy->siteAudienceUserIds(
				$site, (bool) $this->container->appConfig->get('superuser_site_emails', true)
			),
			self::AUDIENCE_SUPERUSERS => $policy->superuserIds(),
			default => [],
		};
		$groupIDs = array_values(array_unique($mailGroups ?? []));

		// Nothing to match. A query without any condition would return every user.
		if (empty($userIds) && empty($groupIDs))
		{
			return [];
		}

		$query = $db->getQuery(true)
			->select(array_map($db->quoteName(...), $columns))
			->from($db->quoteName('#__users'));

		if (!empty($userIds))
		{
			$query->where($db->quoteName('id') . ' IN(' . implode(',', array_map('intval', $userIds)) . ')', 'OR');
		}

		foreach ($this->isMemberOfAny($query, $groupIDs) as $condition)
		{
			$query->where($condition, 'OR');
		}

		return $db->setQuery($query)->loadObjectList() ?: [];
	}

	/**
	 * SQL conditions, to be joined with OR: the user belongs to any of these groups.
	 *
	 * Group IDs may be stored as numbers or as strings.
	 *
	 * @return  string[]
	 */
	private function isMemberOfAny(Query $query, array $groupIDs): array
	{
		$db         = $this->container->db;
		$conditions = [];

		foreach ($groupIDs as $groupID)
		{
			foreach ([(string) (int) $groupID, '"' . (int) $groupID . '"'] as $candidate)
			{
				$conditions[] = $query->jsonContains(
					$db->quoteName('parameters'), $db->quote($candidate), $db->quote('$.usergroups')
				);
			}
		}

		return $conditions;
	}

	/**
	 * Get the user IDs of the audience and the mail groups.
	 *
	 * @param   string|null  $audience    The audience, or NULL for none
	 * @param   int|null     $siteId      The site ID for the site audience
	 * @param   array|null   $mailGroups  Additional mail groups
	 *
	 * @return  int[]  Array of user IDs
	 * @since   __DEPLOY_VERSION__
	 */
	private function getRecipientUserIds(?string $audience, ?int $siteId = null, ?array $mailGroups = null): array
	{
		$site = null;

		if ($siteId !== null && $audience === self::AUDIENCE_SITE)
		{
			try
			{
				/** @var Site $site */
				$site = $this->container->mvcFactory->makeTempModel('Site');
				$site->findOrFail($siteId);
			}
			catch (\Exception)
			{
				// Site not found; only the Superusers can be part of the audience
				$site = null;
			}
		}

		return array_map(
			fn(object $user) => (int) $user->id,
			$this->findUsers($audience, $site, $mailGroups, ['id'])
		);
	}
}
