<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Container;
use Akeeba\Panopticon\Model\Groups;
use Awf\Text\Language;
use Psr\Log\LoggerInterface;

/**
 * Converts the pre-2.6.0 privileges of users and groups to the 2.6.0 permissions model.
 *
 * The migration is idempotent, can resume after a run which stopped half-way, uses DML only and never opens a
 * transaction of its own. Before it changes anything it writes a record of everything it plans to do to the
 * `#__akeeba_common` row `permissions_migration_260`, which the upgrade notice reads.
 *
 * @since __DEPLOY_VERSION__
 */
class LegacyPermissionsMigration
{
	/**
	 * The key of the migration record in `#__akeeba_common`.
	 *
	 * @since __DEPLOY_VERSION__
	 */
	public const RECORD_KEY = 'permissions_migration_260';

	/**
	 * The legacy privileges, as stored under `acl.panopticon` in a user's parameters.
	 *
	 * @since __DEPLOY_VERSION__
	 */
	private const OLD_KEYS = ['admin', 'view', 'run', 'addown', 'editown'];

	/**
	 * English fallbacks for the titles of the groups the migration creates.
	 *
	 * @since __DEPLOY_VERSION__
	 */
	private const TITLES = [
		'viewer'  => ['PANOPTICON_PERMISSIONS_MIGRATION_GROUP_ALLSITES_VIEWERS', 'All sites – viewers'],
		'manager' => ['PANOPTICON_PERMISSIONS_MIGRATION_GROUP_ALLSITES_MANAGERS', 'All sites – managers'],
	];

	/**
	 * Order of precedence of the actions, when a user has several. The first one is the primary `action`.
	 *
	 * @since __DEPLOY_VERSION__
	 */
	private const ACTION_ORDER = ['admin_no_add', 'group_widened', 'addown_only', 'editown_only', 'none'];

	public function __construct(
		private readonly Container $container,
		private readonly ?Language $language = null
	)
	{
	}

	/**
	 * Run the migration.
	 *
	 * @return  void
	 * @since   __DEPLOY_VERSION__
	 */
	public function migrate(): void
	{
		$record = $this->loadRecord();
		$before = json_encode($record);

		// 1. Plan everything in PHP first.
		$groupPlans = $this->planGroups();
		$newGroups  = [];

		foreach ($groupPlans as $plan)
		{
			if ($plan['record'])
			{
				$newGroups[$plan['id']] = $plan;
			}
		}

		$userRows  = $this->loadUsers();
		$userPlans = [];

		foreach ($userRows as $row)
		{
			$plan = $this->planUser($row);

			if ($plan !== null)
			{
				$userPlans[] = $plan;
			}
		}

		$needsViewers  = false;
		$needsManagers = false;

		foreach ($userPlans as $plan)
		{
			$needsViewers  = $needsViewers || $plan['needs'] === 'viewer';
			$needsManagers = $needsManagers || $plan['needs'] === 'manager';
		}

		// 2. Create the "All sites" groups which are needed and do not exist yet.
		if ($needsViewers)
		{
			$record['viewers_group_id'] = $this->ensureAllSitesGroup(
				SiteRole::VIEWER, (int) ($record['viewers_group_id'] ?? 0)
			);
		}

		if ($needsManagers)
		{
			$record['managers_group_id'] = $this->ensureAllSitesGroup(
				SiteRole::MANAGER, (int) ($record['managers_group_id'] ?? 0)
			);
		}

		// 3. Complete the plan with the group IDs, and merge it into the record.
		$added = false;

		foreach ($newGroups as $plan)
		{
			$added = $this->mergeGroupEntry($record, [
				'id'     => $plan['id'],
				'title'  => $plan['title'],
				'before' => $plan['before'],
				'role'   => $plan['role']->value,
			]) || $added;

			// Members of a group whose meaning widened are told about it, once, when the group is converted.
			foreach ($userRows as $row)
			{
				if (!$this->isMemberOf($row['params'], $plan['id']) || $this->holdsSuper($row['params']))
				{
					continue;
				}

				$added = $this->mergeUserEntry($record, [
					'id'       => $row['id'],
					'username' => $row['username'],
					'name'     => $row['name'],
					'before'   => $this->heldOldPrivileges($row['params']),
					'after'    => ['selfserve' => false, 'groups' => []],
					'actions'  => ['group_widened'],
				]) || $added;
			}
		}

		foreach ($userPlans as &$plan)
		{
			$groupId = match ($plan['needs'])
			{
				'viewer'  => (int) $record['viewers_group_id'],
				'manager' => (int) $record['managers_group_id'],
				default   => 0,
			};

			$plan['addGroups'] = $groupId ? [$groupId] : [];

			if ($plan['record'])
			{
				$added = $this->mergeUserEntry($record, [
					'id'       => $plan['id'],
					'username' => $plan['username'],
					'name'     => $plan['name'],
					'before'   => $plan['before'],
					'after'    => ['selfserve' => $plan['selfserve'], 'groups' => $plan['addGroups']],
					'actions'  => $plan['actions'],
				]) || $added;
			}
		}

		unset($plan);

		// 4. Write the record before applying anything, so a crash leaves a record of everything planned.
		if ($added)
		{
			$record['dismissed'] = false;
		}

		if (!empty($record['users']) || !empty($record['groups']))
		{
			$record['created_on'] ??= gmdate('Y-m-d H:i:s');

			if (json_encode($record) !== $before)
			{
				$this->saveRecord($record);
			}
		}

		// 5. Apply the group conversions, then the user conversions.
		foreach ($groupPlans as $plan)
		{
			$this->applyGroup($plan);
		}

		foreach ($userPlans as $plan)
		{
			$this->applyUser($plan, $userRows[$plan['id']]);
		}

		// 6. Log it.
		$this->log($groupPlans, $userPlans);
	}

	/**
	 * Plan the conversion of every group which has not been converted yet.
	 *
	 * @return  array<int, array>
	 * @since   __DEPLOY_VERSION__
	 */
	private function planGroups(): array
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select($db->quoteName(['id', 'title', 'privileges', 'site_emails']))
			->from($db->quoteName('#__groups'))
			->where($db->quoteName('role') . ' IS NULL');

		$plans = [];

		foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row)
		{
			$privileges = Groups::normalisePrivileges($row->privileges);
			$role       = SiteRole::fromLegacyPrivileges($privileges);
			$run        = in_array('panopticon.run', $privileges, true);
			$admin      = in_array('panopticon.admin', $privileges, true);
			$view       = in_array('panopticon.view', $privileges, true);

			$plans[] = [
				'id'         => (int) $row->id,
				'title'      => (string) $row->title,
				'before'     => array_values(array_map(
					fn(string $p) => preg_replace('/^panopticon\./', '', $p), $privileges
				)),
				'role'       => $role,
				'siteEmails' => $row->site_emails === null
					? ($role->defaultSiteEmails() ? 1 : 0)
					: (int) $row->site_emails,
				'record'     => ($run xor $admin) || (($run || $admin) && !$view),
			];
		}

		return $plans;
	}

	/**
	 * Load every user with their decoded parameters.
	 *
	 * The selection by presence of an old key happens in PHP, so that a user whose `parameters` is not valid JSON
	 * cannot make the query fail. Users with group memberships are loaded too, to tell the members of a group whose
	 * meaning widened.
	 *
	 * @return  array<int, array>  Keyed by user ID
	 * @since   __DEPLOY_VERSION__
	 */
	private function loadUsers(): array
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select($db->quoteName(['id', 'username', 'name', 'parameters']))
			->from($db->quoteName('#__users'))
			->where(
				'(' . $db->quoteName('parameters') . ' LIKE ' . $db->quote('%panopticon%')
				. ' OR ' . $db->quoteName('parameters') . ' LIKE ' . $db->quote('%usergroups%') . ')'
			);

		$users = [];

		foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row)
		{
			$params = json_decode((string) $row->parameters);

			if (!is_object($params))
			{
				continue;
			}

			$users[(int) $row->id] = [
				'id'       => (int) $row->id,
				'username' => (string) $row->username,
				'name'     => (string) $row->name,
				'params'   => $params,
			];
		}

		return $users;
	}

	/**
	 * Plan the conversion of one user. Returns NULL when the user has no old key at all.
	 *
	 * @param   array  $row  A row from loadUsers()
	 *
	 * @return  array|null
	 * @since   __DEPLOY_VERSION__
	 */
	private function planUser(array $row): ?array
	{
		$acl = $row['params']->acl->panopticon ?? null;

		if (!is_object($acl))
		{
			return null;
		}

		$hasKey = false;

		foreach (self::OLD_KEYS as $key)
		{
			$hasKey = $hasKey || property_exists($acl, $key);
		}

		if (!$hasKey)
		{
			return null;
		}

		$held  = $this->heldOldPrivileges($row['params']);
		$plan  = [
			'id'        => $row['id'],
			'username'  => $row['username'],
			'name'      => $row['name'],
			'before'    => $held,
			'selfserve' => false,
			'needs'     => null,
			'actions'   => [],
			'record'    => false,
		];

		if ($this->holdsSuper($row['params']))
		{
			return $plan;
		}

		if ($held === [])
		{
			return $plan;
		}

		$has     = fn(string $name) => in_array($name, $held, true);
		$actions = [];

		if ($has('addown') && $has('editown'))
		{
			$plan['selfserve'] = true;
		}
		elseif ($has('addown'))
		{
			$actions[] = 'addown_only';
		}
		elseif ($has('editown'))
		{
			$actions[] = 'editown_only';
		}

		if ($has('run') || $has('admin'))
		{
			$plan['needs'] = 'manager';

			if ($has('admin') && !$plan['selfserve'])
			{
				$actions[] = 'admin_no_add';
			}
		}
		elseif ($has('view'))
		{
			$plan['needs'] = 'viewer';
		}

		$plan['actions'] = $actions ?: ['none'];
		$plan['record']  = true;

		return $plan;
	}

	/**
	 * The old privileges (without the `panopticon.` prefix) which the user actually holds.
	 *
	 * @param   object  $params  The decoded user parameters
	 *
	 * @return  string[]
	 * @since   __DEPLOY_VERSION__
	 */
	private function heldOldPrivileges(object $params): array
	{
		$acl  = $params->acl->panopticon ?? null;
		$held = [];

		if (!is_object($acl))
		{
			return $held;
		}

		foreach (self::OLD_KEYS as $key)
		{
			if (property_exists($acl, $key) && self::isTruthy($acl->{$key}))
			{
				$held[] = $key;
			}
		}

		return $held;
	}

	private function holdsSuper(object $params): bool
	{
		$acl = $params->acl->panopticon ?? null;

		return is_object($acl) && property_exists($acl, 'super') && self::isTruthy($acl->super);
	}

	private function isMemberOf(object $params, int $groupId): bool
	{
		foreach ((array) ($params->usergroups ?? []) as $id)
		{
			if (is_scalar($id) && (int) $id === $groupId)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * `true`, `1` and `"1"` are held; `false`, `0`, `"0"`, `""` and NULL are not.
	 *
	 * @param   mixed  $value
	 *
	 * @return  bool
	 * @since   __DEPLOY_VERSION__
	 */
	private static function isTruthy(mixed $value): bool
	{
		if (is_string($value))
		{
			return !in_array(strtolower(trim($value)), ['', '0', 'false'], true);
		}

		return (bool) $value;
	}

	/**
	 * Make sure an "All sites" group of the given role exists, and return its ID.
	 *
	 * @param   SiteRole  $role      The role of the group
	 * @param   int       $recordId  The ID stored in the migration record, 0 if none
	 *
	 * @return  int
	 * @since   __DEPLOY_VERSION__
	 */
	private function ensureAllSitesGroup(SiteRole $role, int $recordId): int
	{
		$db = $this->container->db;

		if ($recordId > 0)
		{
			$query = $db->getQuery(true)
				->select($db->quoteName('id'))
				->from($db->quoteName('#__groups'))
				->where($db->quoteName('id') . ' = ' . (int) $recordId)
				->where($db->quoteName('role') . ' = ' . $db->quote($role->value))
				->where($db->quoteName('all_sites') . ' = 1');

			if ($db->setQuery($query)->loadResult())
			{
				return $recordId;
			}
		}

		$object = (object) [
			'title'       => $this->groupTitle($role),
			'privileges'  => '[]',
			'role'        => $role->value,
			'all_sites'   => 1,
			'site_emails' => $role->defaultSiteEmails() ? 1 : 0,
		];

		$db->insertObject('#__groups', $object);

		return (int) $db->insertid();
	}

	/**
	 * The title of an "All sites" group, in the installation's language, never as a bare language key.
	 *
	 * @param   SiteRole  $role
	 *
	 * @return  string
	 * @since   __DEPLOY_VERSION__
	 */
	public function groupTitle(SiteRole $role): string
	{
		[$key, $fallback] = self::TITLES[$role->value];

		$language = $this->language ?? $this->container->language;
		$title    = $language->text($key);

		if ($title === $key)
		{
			try
			{
				$code = $this->container->appConfig->get('language', 'en-GB') ?: 'en-GB';
				$language->loadLanguage($code, null, false);
				$title = $language->text($key);
			}
			catch (\Throwable)
			{
				$title = $key;
			}
		}

		return ($title === $key || $title === '') ? $fallback : $title;
	}

	private function applyGroup(array $plan): void
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->update($db->quoteName('#__groups'))
			->set($db->quoteName('role') . ' = ' . $db->quote($plan['role']->value))
			->set($db->quoteName('site_emails') . ' = ' . (int) $plan['siteEmails'])
			->where($db->quoteName('id') . ' = ' . (int) $plan['id'])
			->where($db->quoteName('role') . ' IS NULL');

		$db->setQuery($query)->execute();
	}

	private function applyUser(array $plan, array $row): void
	{
		$params = $row['params'];
		$acl    = $params->acl->panopticon;

		foreach (self::OLD_KEYS as $key)
		{
			unset($acl->{$key});
		}

		if ($plan['selfserve'])
		{
			$acl->selfserve = true;
		}

		if ($plan['addGroups'])
		{
			$groups = is_array($params->usergroups ?? null) ? $params->usergroups : [];
			$have   = array_map(fn($g) => is_scalar($g) ? (int) $g : 0, $groups);

			foreach ($plan['addGroups'] as $id)
			{
				if (!in_array($id, $have, true))
				{
					$groups[] = (int) $id;
				}
			}

			$params->usergroups = array_values($groups);
		}

		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->update($db->quoteName('#__users'))
			->set($db->quoteName('parameters') . ' = ' . $db->quote(json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))
			->where($db->quoteName('id') . ' = ' . (int) $plan['id']);

		$db->setQuery($query)->execute();
	}

	/**
	 * Returns the migration record, or NULL when there is none (e.g. a clean installation).
	 *
	 * @return  array|null
	 * @since   __DEPLOY_VERSION__
	 */
	public function getRecord(): ?array
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select($db->quoteName('value'))
			->from($db->quoteName('#__akeeba_common'))
			->where($db->quoteName('key') . ' = ' . $db->quote(self::RECORD_KEY));

		$raw = $db->setQuery($query)->loadResult();

		if ($raw === null || $raw === false || $raw === '')
		{
			return null;
		}

		$record = json_decode((string) $raw, true);

		return is_array($record) ? $this->loadRecordFrom($record) : null;
	}

	/**
	 * Returns the record only when the upgrade notice must be shown: it exists, it has not been dismissed, and it has
	 * at least one user or group entry.
	 *
	 * @return  array|null
	 * @since   __DEPLOY_VERSION__
	 */
	public function getPendingNotice(): ?array
	{
		$record = $this->getRecord();

		if ($record === null || !empty($record['dismissed']))
		{
			return null;
		}

		if (empty($record['users']) && empty($record['groups']))
		{
			return null;
		}

		return $record;
	}

	/**
	 * Marks the record as dismissed. The data is kept for the log's sake.
	 *
	 * @return  void
	 * @since   __DEPLOY_VERSION__
	 */
	public function dismiss(): void
	{
		$record = $this->getRecord();

		if ($record === null || !empty($record['dismissed']))
		{
			return;
		}

		$record['dismissed'] = true;

		$this->saveRecord($record);
	}

	/**
	 * @param   array  $record  A decoded record
	 *
	 * @return  array  The record with every key present.
	 * @since   __DEPLOY_VERSION__
	 */
	private function loadRecordFrom(array $record): array
	{
		return array_merge([
			'viewers_group_id'  => null,
			'managers_group_id' => null,
			'users'             => [],
			'groups'            => [],
			'created_on'        => null,
			'dismissed'         => false,
		], $record);
	}

	/**
	 * @return  array  The migration record, with every key present.
	 * @since   __DEPLOY_VERSION__
	 */
	private function loadRecord(): array
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select($db->quoteName('value'))
			->from($db->quoteName('#__akeeba_common'))
			->where($db->quoteName('key') . ' = ' . $db->quote(self::RECORD_KEY));

		$record = json_decode((string) $db->setQuery($query)->loadResult(), true);

		if (!is_array($record))
		{
			$record = [];
		}

		return array_merge([
			'viewers_group_id'  => null,
			'managers_group_id' => null,
			'users'             => [],
			'groups'            => [],
			'created_on'        => null,
			'dismissed'         => false,
		], $record);
	}

	private function saveRecord(array $record): void
	{
		$db    = $this->container->db;
		$value = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

		$query = $db->getQuery(true)
			->delete($db->quoteName('#__akeeba_common'))
			->where($db->quoteName('key') . ' = ' . $db->quote(self::RECORD_KEY));
		$db->setQuery($query)->execute();

		$query = $db->getQuery(true)
			->insert($db->quoteName('#__akeeba_common'))
			->columns($db->quoteName(['key', 'value']))
			->values($db->quote(self::RECORD_KEY) . ',' . $db->quote($value));
		$db->setQuery($query)->execute();
	}

	/**
	 * Merge a group entry into the record. Returns true if it changed anything.
	 *
	 * @since __DEPLOY_VERSION__
	 */
	private function mergeGroupEntry(array &$record, array $entry): bool
	{
		foreach ($record['groups'] as $i => $existing)
		{
			if ((int) ($existing['id'] ?? 0) === $entry['id'])
			{
				return false;
			}
		}

		$record['groups'][] = $entry;

		return true;
	}

	/**
	 * Merge a user entry into the record, de-duplicating by ID and merging reasons. Returns true if it changed
	 * anything.
	 *
	 * @since __DEPLOY_VERSION__
	 */
	private function mergeUserEntry(array &$record, array $entry): bool
	{
		$entry['actions'] = array_values(array_unique($entry['actions']));

		foreach ($record['users'] as $i => $existing)
		{
			if ((int) ($existing['id'] ?? 0) !== $entry['id'])
			{
				continue;
			}

			$merged = $existing;
			$actions = array_values(array_unique(array_merge(
				$existing['actions'] ?? [$existing['action'] ?? 'none'], $entry['actions']
			)));

			// A real reason makes the placeholder "none" redundant
			if (count($actions) > 1)
			{
				$actions = array_values(array_diff($actions, ['none']));
			}

			$merged['before']  = array_values(array_unique(array_merge($existing['before'] ?? [], $entry['before'])));
			$merged['after']   = [
				'selfserve' => !empty($existing['after']['selfserve']) || $entry['after']['selfserve'],
				'groups'    => array_values(array_unique(array_map('intval', array_merge(
					$existing['after']['groups'] ?? [], $entry['after']['groups']
				)))),
			];
			$merged['actions'] = $actions;
			$merged['action']  = $this->primaryAction($actions);

			if ($merged === $existing)
			{
				return false;
			}

			$record['users'][$i] = $merged;

			return true;
		}

		$entry['action']    = $this->primaryAction($entry['actions']);
		$record['users'][] = $entry;

		return true;
	}

	private function primaryAction(array $actions): string
	{
		foreach (self::ACTION_ORDER as $action)
		{
			if (in_array($action, $actions, true))
			{
				return $action;
			}
		}

		return 'none';
	}

	private function log(array $groupPlans, array $userPlans): void
	{
		if (!$groupPlans && !$userPlans)
		{
			return;
		}

		try
		{
			/** @var LoggerInterface $logger */
			$logger = $this->container->loggerFactory->get('panopticon');
		}
		catch (\Throwable)
		{
			return;
		}

		foreach ($groupPlans as $plan)
		{
			$logger->info(sprintf(
				'Permissions upgrade: group #%d "%s" (had: %s) now has the role %s',
				$plan['id'], $plan['title'], implode(', ', $plan['before']) ?: 'nothing', $plan['role']->value
			));
		}

		foreach ($userPlans as $plan)
		{
			if (!$plan['record'])
			{
				continue;
			}

			$message = sprintf(
				'Permissions upgrade: user #%d "%s" (had: %s) is now %s%s',
				$plan['id'], $plan['username'], implode(', ', $plan['before']) ?: 'nothing',
				$plan['selfserve'] ? 'Self-serve' : 'not Self-serve',
				$plan['needs'] ? ', member of the all-sites ' . $plan['needs'] . 's group' : ''
			);

			if (array_intersect($plan['actions'], ['addown_only', 'editown_only', 'admin_no_add']))
			{
				$logger->warning($message . '; a Superuser must decide (' . implode(', ', $plan['actions']) . ')');
			}
			else
			{
				$logger->info($message);
			}
		}

		$logger->info(sprintf(
			'Permissions upgrade: converted %d group(s) and %d user(s)', count($groupPlans), count($userPlans)
		));
	}
}
