<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\User\User;
use Akeeba\Panopticon\Model\Groups;
use Akeeba\Panopticon\Model\Site;
use Awf\Container\Container;
use Awf\Database\Query;

/**
 * Who may do what to which site: the one place which answers every site permission question.
 *
 * There are two levels of access to a site, view and manage; manage includes view. Access only adds up. A user
 * reaches a site through one or more of:
 *
 * - being a Superuser: manages every site, and the application itself;
 * - the Self-serve flag together with owning the site (`created_by`): manages it, except for publishing it;
 * - a group of theirs whose role is Viewer or Manager, which is attached to the site (`config.groups`) or applies to
 *   all sites.
 *
 * The same rules are applied in PHP (levelOn() and its wrappers) and in SQL (scopeSites(), siteAudienceUserIds()),
 * so that lists, reports and email recipients cannot disagree with the single-site checks. Neither ever answers
 * "everything" because a list of conditions turned out to be empty: nothing to match means nothing matches.
 *
 * The user flags (Superuser, Self-serve) are read by one rule in both: see isFlagSet() and superuserCondition().
 *
 * @since __DEPLOY_VERSION__
 */
class AccessPolicy
{
	public function __construct(private readonly Container $container)
	{
	}

	// ------------------------------------------------------------------------------------------------------------
	// Questions which do not involve a site
	// ------------------------------------------------------------------------------------------------------------

	/**
	 * Is a stored flag (Superuser, Self-serve) set?
	 *
	 * The one rule for PHP and SQL: the flag is set by `true`, `1`, `"1"` and `"true"`, which is exactly what
	 * `JSON_UNQUOTE(JSON_EXTRACT(...)) IN ('true', '1')` matches. Anything else (`false`, `0`, `"0"`, `""`, `"false"`,
	 * `"no"`, `"off"`, NULL, arrays, other numbers) means it is not set. `user:config:set` can only store strings.
	 *
	 * @param   mixed  $value  The value as stored
	 *
	 * @return  bool
	 * @since   __DEPLOY_VERSION__
	 */
	public static function isFlagSet(mixed $value): bool
	{
		return $value === true || $value === 1 || $value === '1' || $value === 'true';
	}

	/**
	 * Is the user a Superuser?
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function isSuper(User $user): bool
	{
		return $this->isAuthenticated($user) && $user->isSuperUser();
	}

	/**
	 * May the user administer the application: configuration, users, groups, mail templates, logs, all scheduled
	 * tasks, self-update?
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canAdminister(User $user): bool
	{
		return $this->isSuper($user);
	}

	/**
	 * May the user add sites? Superusers and Self-serve users.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canAddSites(User $user): bool
	{
		return $this->isAuthenticated($user) && ($user->isSuperUser() || $user->isSelfServe());
	}

	/**
	 * May the user change a site's groups or owner, also through Batch? Superusers only.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canChangeGroupsOrOwner(User $user): bool
	{
		return $this->isSuper($user);
	}

	/**
	 * Can the user manage at least some site? Superusers, Self-serve users, members of any Manager group.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canManageAnySite(User $user): bool
	{
		return $this->isAuthenticated($user)
		       && ($user->isSuperUser() || $user->isSelfServe() || $this->isInManagerGroup($user));
	}

	/**
	 * Is the user a member of any group whose role is Manager? Groups which apply to all sites count.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function isInManagerGroup(User $user): bool
	{
		if (!$this->isAuthenticated($user))
		{
			return false;
		}

		foreach ($user->getGroupGrants() as $grant)
		{
			if ($grant['role'] === SiteRole::MANAGER)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The three values of the `connection_doctor_access` option, in the order they widen access.
	 *
	 * @since __DEPLOY_VERSION__
	 */
	public const CONNECTION_DOCTOR_MODES = ['super', 'manager', 'selfserve'];

	/**
	 * Normalise the stored `connection_doctor_access` value. The pre-2.6.0 values keep working: `admin` is `manager`,
	 * `own` is `selfserve`. Anything unknown or empty is the default, `manager`.
	 *
	 * @param   mixed  $stored  The value from the configuration
	 *
	 * @return  string  One of CONNECTION_DOCTOR_MODES
	 * @since   __DEPLOY_VERSION__
	 */
	public static function normaliseConnectionDoctorMode(mixed $stored): string
	{
		$stored = is_string($stored) ? strtolower(trim($stored)) : '';

		return match ($stored)
		{
			'super' => 'super',
			'selfserve', 'own' => 'selfserve',
			default => 'manager',
		};
	}

	/**
	 * May the user run the Connection Doctor? Decided by the `connection_doctor_access` option:
	 *
	 * - `super`: Superusers only;
	 * - `manager` (the default): Superusers, and Managers of the site through a group (all-sites groups included);
	 * - `selfserve`: also whoever manages the site because they own it as a Self-serve user; and, for a site which is
	 *   being added (no site yet), whoever may add sites.
	 *
	 * This is a second gate on top of the right to edit the site, which callers check first.
	 *
	 * @param   User       $user  The user
	 * @param   Site|null  $site  The site; NULL for a site which is being added
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canUseConnectionDoctor(User $user, ?Site $site): bool
	{
		if ($this->isSuper($user))
		{
			return true;
		}

		return match (self::normaliseConnectionDoctorMode($this->container->appConfig->get('connection_doctor_access', 'manager')))
		{
			'super' => false,
			'manager' => $site !== null && $this->managesViaGroup($user, $site),
			'selfserve' => $site !== null ? $this->canManage($user, $site) : $this->canAddSites($user),
		};
	}

	// ------------------------------------------------------------------------------------------------------------
	// Questions about one site
	// ------------------------------------------------------------------------------------------------------------

	/**
	 * The highest level of access the user has on the site.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function levelOn(User $user, Site $site): SiteRole
	{
		if (!$this->isAuthenticated($user))
		{
			return SiteRole::NONE;
		}

		if ($user->isSuperUser())
		{
			return SiteRole::MANAGER;
		}

		$level = SiteRole::NONE;

		if ($this->isSelfServeOwner($user, $site))
		{
			$level = SiteRole::MANAGER;
		}

		foreach ($this->grantsReaching($user, $site) as $grant)
		{
			if ($grant['role']->atLeast($level))
			{
				$level = $grant['role'];
			}
		}

		return $level;
	}

	/**
	 * May the user see the site, its extensions and its reports?
	 *
	 * @param   User      $user
	 * @param   Site|int  $site  A site, or its ID. A site which does not exist can be seen by nobody.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canView(User $user, Site|int $site): bool
	{
		return $this->hasLevel($user, $site, SiteRole::VIEWER);
	}

	/**
	 * May the user reload the site's information and its extensions' information? Whoever can view the site.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canReload(User $user, Site|int $site): bool
	{
		return $this->canView($user, $site);
	}

	/**
	 * May the user edit the site, run updates, backups and scans on it, manage its scheduled tasks, install
	 * extensions and manage download keys?
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canManage(User $user, Site|int $site): bool
	{
		return $this->hasLevel($user, $site, SiteRole::MANAGER);
	}

	/**
	 * May the user delete the site? Whoever can manage it.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canDelete(User $user, Site|int $site): bool
	{
		return $this->canManage($user, $site);
	}

	/**
	 * Does one of the user's Manager groups reach the site (attached to it, or applying to all sites)?
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function managesViaGroup(User $user, Site|int $site): bool
	{
		$site = $this->resolveSite($site);

		if ($site === null || !$this->isAuthenticated($user))
		{
			return false;
		}

		foreach ($this->grantsReaching($user, $site) as $grant)
		{
			if ($grant['role'] === SiteRole::MANAGER)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * May the user publish or unpublish the site? Superusers and Managers through a group, never through Self-serve
	 * ownership alone.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canPublish(User $user, Site|int $site): bool
	{
		if (!$this->isAuthenticated($user))
		{
			return false;
		}

		if ($user->isSuperUser())
		{
			return $this->resolveSite($site) !== null;
		}

		return $this->managesViaGroup($user, $site);
	}

	// ------------------------------------------------------------------------------------------------------------
	// SQL
	// ------------------------------------------------------------------------------------------------------------

	/**
	 * Restrict a query over `#__sites` to the sites on which the user's level is at least `$minimum`.
	 *
	 * Built from the same data and the same comparison rules as levelOn(). When the user has no way to reach any
	 * site, the query gets an always-false condition, never no condition. A minimum of NONE is treated as VIEWER:
	 * nobody gets to see a site just by asking for "at least nothing".
	 *
	 * @param   Query     $query       The query to restrict (a `WHERE` is added to it)
	 * @param   User      $user        The user
	 * @param   SiteRole  $minimum     The least access which qualifies a site: VIEWER or MANAGER
	 * @param   string    $tableAlias  The alias of `#__sites` in the query, if it has one
	 *
	 * @return  void
	 * @since   __DEPLOY_VERSION__
	 */
	public function scopeSites(Query $query, User $user, SiteRole $minimum, string $tableAlias = ''): void
	{
		if ($minimum === SiteRole::NONE)
		{
			$minimum = SiteRole::VIEWER;
		}

		if (!$this->isAuthenticated($user))
		{
			$query->where('1 = 0');

			return;
		}

		if ($user->isSuperUser())
		{
			return;
		}

		$prefix  = $tableAlias === '' ? '' : $tableAlias . '.';
		$clauses = [];

		// Self-serve owners manage their own sites, so they meet any minimum
		if ($user->isSelfServe())
		{
			$clauses[] = $query->quoteName($prefix . 'created_by') . ' = ' . (int) $user->getId();
		}

		foreach ($user->getGroupGrants() as $groupId => $grant)
		{
			if (!$grant['role']->atLeast($minimum))
			{
				continue;
			}

			if ($grant['all_sites'])
			{
				// A qualifying group which applies to all sites: every site qualifies
				return;
			}

			foreach ($this->jsonContainsGroup($query, $query->quoteName($prefix . 'config'), $groupId) as $clause)
			{
				$clauses[] = $clause;
			}
		}

		if (empty($clauses))
		{
			$query->where('1 = 0');

			return;
		}

		$query->where('(' . implode(' OR ', $clauses) . ')');
	}

	/**
	 * SQL condition: the user has the Superuser flag.
	 *
	 * Matches exactly what isFlagSet() accepts in PHP: JSON true, 1, the string "1" or the string "true" (the strings
	 * are what user:config:set writes). A bare `= TRUE` comparison would miss the string forms.
	 *
	 * @param   string  $parametersColumn  The quoted name of the column holding the user parameters
	 *
	 * @return  string
	 * @since   __DEPLOY_VERSION__
	 */
	public function superuserCondition(string $parametersColumn = ''): string
	{
		$db     = $this->container->db;
		$column = $parametersColumn ?: $db->quoteName('parameters');

		return 'JSON_UNQUOTE(JSON_EXTRACT(' . $column . ', ' . $db->quote('$.acl.panopticon.super') . ')) IN ('
		       . $db->quote('true') . ', ' . $db->quote('1') . ')';
	}

	/**
	 * The IDs of all Superusers.
	 *
	 * @return  int[]  Sorted, without duplicates
	 * @since   __DEPLOY_VERSION__
	 */
	public function superuserIds(): array
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select($db->quoteName('id'))
			->from($db->quoteName('#__users'))
			->where($this->superuserCondition());

		return $this->uniqueSorted(array_map('intval', $db->setQuery($query)->loadColumn() ?: []));
	}

	/**
	 * The IDs of the users who get a site's notifications by default.
	 *
	 * Superusers, when asked; the members of every Viewer or Manager group which receives site emails and is
	 * attached to the site or applies to all sites; the site's owner, if they have the Self-serve flag. Explicit
	 * email groups and recipients are not part of this.
	 *
	 * @param   Site|null  $site                The site. NULL means no site: only Superusers can be returned.
	 * @param   bool       $includeSuperusers   Include Superusers?
	 *
	 * @return  int[]  Sorted, without duplicates
	 * @since   __DEPLOY_VERSION__
	 */
	public function siteAudienceUserIds(?Site $site, bool $includeSuperusers): array
	{
		$db  = $this->container->db;
		$ids = [];

		if ($includeSuperusers)
		{
			$ids = array_merge($ids, $this->superuserIds());
		}

		if ($site === null)
		{
			return $this->uniqueSorted($ids);
		}

		// Members of the groups
		$attached = $this->attachedGroupIds($site);
		$groupIds = [];

		$query = $db->getQuery(true)
			->select(array_map($db->quoteName(...), ['id', 'role', 'all_sites', 'site_emails']))
			->from($db->quoteName('#__groups'));

		foreach ($db->setQuery($query)->loadObjectList() ?: [] as $group)
		{
			$role = SiteRole::fromStored($group->role);

			if (
				$role->atLeast(SiteRole::VIEWER)
				&& Groups::siteEmailsFor($role, $group->site_emails)
				&& (!empty($group->all_sites) || in_array((int) $group->id, $attached, true))
			)
			{
				$groupIds[] = (int) $group->id;
			}
		}

		if (!empty($groupIds))
		{
			$query   = $db->getQuery(true)
				->select($db->quoteName('id'))
				->from($db->quoteName('#__users'));
			$clauses = [];

			foreach ($groupIds as $groupId)
			{
				foreach ($this->jsonContainsGroup($query, $db->quoteName('parameters'), $groupId, '$.usergroups') as $clause)
				{
					$clauses[] = $clause;
				}
			}

			$query->where('(' . implode(' OR ', $clauses) . ')');

			$ids = array_merge($ids, array_map('intval', $db->setQuery($query)->loadColumn() ?: []));
		}

		// The owner, if Self-serve. Decided in PHP, like levelOn(), whatever type the flag is stored as.
		$ownerId = (int) $site->created_by;

		if ($ownerId > 0)
		{
			$owner = $this->container->userManager->getUser($ownerId);

			if ((int) $owner->getId() === $ownerId && $owner->isSelfServe())
			{
				$ids[] = $ownerId;
			}
		}

		return $this->uniqueSorted($ids);
	}

	// ------------------------------------------------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------------------------------------------------

	private function isAuthenticated(User $user): bool
	{
		return (int) $user->getId() > 0;
	}

	private function hasLevel(User $user, Site|int $site, SiteRole $minimum): bool
	{
		$site = $this->resolveSite($site);

		return $site !== null && $this->levelOn($user, $site)->atLeast($minimum);
	}

	private function resolveSite(Site|int $site): ?Site
	{
		if ($site instanceof Site)
		{
			return $site;
		}

		if ($site <= 0)
		{
			return null;
		}

		try
		{
			return $this->container->mvcFactory->makeTempModel('Site')->findOrFail($site);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * Does a Self-serve user own the site? Creating a site gives nothing without the flag.
	 */
	private function isSelfServeOwner(User $user, Site $site): bool
	{
		return $user->isSelfServe() && (int) $site->created_by === (int) $user->getId();
	}

	/**
	 * The IDs of the groups the site is attached to, as integers. Entries which are not whole numbers are dropped, as
	 * the SQL candidates cannot match them either.
	 *
	 * @return  int[]
	 */
	private function attachedGroupIds(Site $site): array
	{
		$ids = [];

		foreach ($site->getGroups() as $gid)
		{
			if ((is_int($gid) || is_string($gid)) && ctype_digit((string) $gid))
			{
				$ids[] = (int) $gid;
			}
		}

		return array_values(array_unique($ids));
	}

	/**
	 * The user's groups which give them something on this site: attached to it, or applying to all sites.
	 *
	 * @return  array<int, array{role: SiteRole, all_sites: bool, site_emails: bool}>
	 */
	private function grantsReaching(User $user, Site $site): array
	{
		$attached = $this->attachedGroupIds($site);
		$reaching = [];

		foreach ($user->getGroupGrants() as $groupId => $grant)
		{
			if ($grant['all_sites'] || in_array((int) $groupId, $attached, true))
			{
				$reaching[$groupId] = $grant;
			}
		}

		return $reaching;
	}

	/**
	 * The two `JSON_CONTAINS()` conditions which match a group ID stored as a number or as a string.
	 *
	 * @param   Query   $query      The query, for quoting
	 * @param   string  $column     The quoted column holding the JSON
	 * @param   int     $groupId    The group ID
	 * @param   string  $path       The JSON path of the list of group IDs
	 *
	 * @return  string[]
	 */
	private function jsonContainsGroup(Query $query, string $column, int $groupId, string $path = '$.config.groups'): array
	{
		return [
			$query->jsonContains($column, $query->quote((string) $groupId), $query->quote($path)),
			$query->jsonContains($column, $query->quote('"' . $groupId . '"'), $query->quote($path)),
		];
	}

	/**
	 * @param   int[]  $ids
	 *
	 * @return  int[]
	 */
	private function uniqueSorted(array $ids): array
	{
		$ids = array_values(array_unique(array_filter($ids, fn(int $id) => $id > 0)));
		sort($ids);

		return $ids;
	}
}
