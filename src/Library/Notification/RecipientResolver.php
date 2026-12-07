<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Notification;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Model\Groups;
use Akeeba\Panopticon\Model\Site;
use Awf\Container\Container;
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
	private Container $container;

	public function __construct(?Container $container = null)
	{
		$this->container = $container ?? Factory::getContainer();
	}

	/**
	 * Resolve the recipient user IDs for a notification, given the same data Registry used by
	 * EmailSendingTrait::enqueueEmail().
	 *
	 * @param   Registry  $data    The mail data registry (recipient_id, permissions, email_groups, ...)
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

		$permissions    = $data->get('permissions', []) ?? [];
		$permissions    = is_array($permissions) ? $permissions : [];
		$mailGroups     = $data->get('email_groups', null);
		$mailGroups     = empty($mailGroups) ? null : array_filter(ArrayHelper::toInteger($mailGroups));
		$onlyMailGroups = (bool) $data->get('only_email_groups', false);

		return $onlyMailGroups
			? $this->getRecipientUserIds([], null, $mailGroups)
			: $this->getRecipientUserIds($permissions, $siteId, $mailGroups);
	}

	/**
	 * Find the users who match the given permissions, or belong to one of the groups.
	 *
	 * A user matches when they hold any of the permissions globally, belong to a group of the site which grants any of
	 * the permissions, or belong to one of the mail groups.
	 *
	 * @param   string[]    $permissions  The permissions to check
	 * @param   Site|null   $site         The site for per-site (group) permissions
	 * @param   array|null  $mailGroups   Groups whose members are always included
	 * @param   string[]    $columns      The #__users columns to return
	 *
	 * @return  object[]
	 * @since   __DEPLOY_VERSION__
	 */
	public function findUsers(array $permissions, ?Site $site, ?array $mailGroups, array $columns): array
	{
		$db = $this->container->db;

		// If we have a site we need to find which groups it belongs to
		$groupIDs = [];

		if ($site !== null)
		{
			$groupIDs = $site->getConfig()->get('config.groups', []);
			$groupIDs = is_array($groupIDs) ? $groupIDs : [];
			$groupIDs = array_filter(ArrayHelper::toInteger($groupIDs));
		}

		/**
		 * If we have groups, find which of them grant any of the requested permissions.
		 *
		 * This is done in PHP, not SQL: JSON_SEARCH() returns a path string, e.g. "$[0]", which MariaDB treats as false
		 * when used as a condition.
		 */
		if ($groupIDs)
		{
			$query = $db->getQuery(true)
				->select([$db->quoteName('id'), $db->quoteName('privileges')])
				->from($db->quoteName('#__groups'))
				->where($db->quoteName('id') . ' IN(' . implode(',', $groupIDs) . ')');

			$groupIDs = array_map(
				fn(object $group) => $group->id,
				array_filter(
					$db->setQuery($query)->loadObjectList() ?: [],
					fn(object $group) => !empty(
						array_intersect(Groups::normalisePrivileges($group->privileges), $permissions)
					)
				)
			);
		}

		// Combine all groups
		$groupIDs = array_unique(array_merge($groupIDs, $mailGroups ?? []));

		// Nothing to match. A query without any condition would return every user.
		if (empty($permissions) && empty($groupIDs))
		{
			return [];
		}

		$query = $db->getQuery(true)
			->select(array_map($db->quoteName(...), $columns))
			->from($db->quoteName('#__users'));

		// Look for permissions...
		foreach ($permissions as $permission)
		{
			$query->where(
				$query->jsonExtract($db->quoteName('parameters'), '$.acl.' . $permission) . ' = TRUE',
				'OR'
			);
		}

		// ...or any of the group IDs, which may be stored as numbers or as strings
		foreach ($groupIDs as $groupID)
		{
			foreach ([(string) (int) $groupID, '"' . (int) $groupID . '"'] as $candidate)
			{
				$query->where(
					$query->jsonContains(
						$db->quoteName('parameters'),
						$db->quote($candidate),
						$db->quote('$.usergroups')
					), 'OR'
				);
			}
		}

		return $db->setQuery($query)->loadObjectList() ?: [];
	}

	/**
	 * Get the user IDs that match the given permissions.
	 *
	 * @param   array       $permissions  The permissions to check
	 * @param   int|null    $siteId       The site ID for per-site permissions
	 * @param   array|null  $mailGroups   Additional mail groups
	 *
	 * @return  int[]  Array of user IDs
	 * @since   __DEPLOY_VERSION__
	 */
	private function getRecipientUserIds(array $permissions, ?int $siteId = null, ?array $mailGroups = null): array
	{
		$site = null;

		if ($siteId !== null)
		{
			try
			{
				/** @var Site $site */
				$site = $this->container->mvcFactory->makeTempModel('Site');
				$site->findOrFail($siteId);
			}
			catch (\Exception)
			{
				// Site not found; continue without group filtering
				$site = null;
			}
		}

		return array_map(
			fn(object $user) => (int) $user->id,
			$this->findUsers($permissions, $site, $mailGroups, ['id'])
		);
	}
}
