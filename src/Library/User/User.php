<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\User;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Library\Password\HIBPCheck;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Model\Groups;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Model\Trait\UserAvatarTrait;
use Awf\Container\ContainerAwareInterface;
use Awf\Container\ContainerAwareTrait;
use Awf\Registry\Registry;

class User extends \Awf\User\User implements ContainerAwareInterface
{
	use UserAvatarTrait;
	use ContainerAwareTrait;

	private array $groupPrivileges = [];

	/** @var array<int, array{role: SiteRole, all_sites: bool, site_emails: bool}> */
	private array $groupGrants = [];

	public function __construct()
	{
		// Set up a default container for this object
		$this->setContainer(Factory::getContainer());
	}

	public function bind(&$data)
	{
		parent::bind($data);

		$this->groupPrivileges = $this->loadGroupPrivileges();
		$this->groupGrants     = $this->loadGroupGrants();
	}

	public function getPrivilege($privilege, $default = false)
	{
		$result = parent::getPrivilege($privilege, $default);

		// The panopticon.super privilege magically grants you all other privileges
		if ($privilege !== 'panopticon.super')
		{
			return $result || $this->getPrivilege('panopticon.super', false);
		}

		return $result;
	}

	/**
	 * Is this user a Superuser?
	 *
	 * @return  bool
	 * @since   __DEPLOY_VERSION__
	 */
	public function isSuperUser(): bool
	{
		return (bool) $this->getPrivilege('panopticon.super');
	}

	/**
	 * Does this user have the Self-serve flag? Being a Superuser does not imply it.
	 *
	 * @return  bool
	 * @since   __DEPLOY_VERSION__
	 */
	public function isSelfServe(): bool
	{
		return (bool) parent::getPrivilege('panopticon.selfserve');
	}

	public function authorise(string $privilege, int|Site $site): bool
	{
		// Self-Manage never applies by itself: only to the sites I created. See .claude/memory/permissions.md
		$isEditOwn = $privilege === 'panopticon.editown';

		// Am I a Super User, or have this privilege globally?
		if ($this->getPrivilege($isEditOwn ? 'panopticon.super' : $privilege))
		{
			return true;
		}

		// If I have a site ID let me grab the actual site object
		if (is_int($site))
		{
			try
			{
				$site = $this->getContainer()->mvcFactory->makeTempModel('Site')
					->findOrFail($site);
			}
			catch (\Exception)
			{
				return false;
			}
		}

		if ($isEditOwn)
		{
			if ((int) $this->getId() <= 0 || (int) $site->created_by !== (int) $this->getId())
			{
				return false;
			}

			if ($this->getPrivilege($privilege))
			{
				return true;
			}
		}

		// Self-Manage includes View and Execute on the sites I created
		if (
			in_array($privilege, ['panopticon.view', 'panopticon.run'], true)
			&& $this->authorise('panopticon.editown', $site)
		)
		{
			return true;
		}

		// Get the user groups for this site
		$config = ($site->config instanceof Registry)
			? $site->config
			: new Registry($site->config ?? '{}');

		$groupIDs = $config->get('config.groups', []) ?: [];

		if (empty($groupIDs))
		{
			return false;
		}

		// Evaluate user group privileges
		foreach ($groupIDs as $gid)
		{
			if (!isset($this->groupPrivileges[$gid]))
			{
				continue;
			}

			if (in_array($privilege, $this->groupPrivileges[$gid]))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * May I read this site's information? I need the `view` privilege on it, or to be the one who created it.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canReadSite(Site $site): bool
	{
		return $this->authorise('panopticon.view', $site)
		       || ((int) $this->getId() > 0 && (int) $site->created_by === (int) $this->getId());
	}

	public function getGroupPrivileges(): array
	{
		return $this->groupPrivileges;
	}

	/**
	 * What each of the user's groups gives them: the role, whether it applies to all sites, whether its members get
	 * site emails.
	 *
	 * @return  array<int, array{role: SiteRole, all_sites: bool, site_emails: bool}>  Keyed by group ID
	 * @since   __DEPLOY_VERSION__
	 */
	public function getGroupGrants(): array
	{
		return $this->groupGrants;
	}

	/**
	 * May this user add sites? Superusers and Self-serve users.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canAddSites(): bool
	{
		return $this->getContainer()->accessPolicy->canAddSites($this);
	}

	/**
	 * May this user see the site, its extensions and its reports, and reload its information?
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canViewSite(Site|int $site): bool
	{
		return $this->getContainer()->accessPolicy->canView($this, $site);
	}

	/**
	 * May this user edit the site, run updates, backups and scans on it, and delete it?
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canManageSite(Site|int $site): bool
	{
		return $this->getContainer()->accessPolicy->canManage($this, $site);
	}

	/**
	 * May this user publish or unpublish the site? Never through Self-serve ownership alone.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canPublishSite(Site|int $site): bool
	{
		return $this->getContainer()->accessPolicy->canPublish($this, $site);
	}

	/**
	 * May this user change a site's groups or owner (also through Batch)? Superusers only.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canChangeSiteGroupsOrOwner(): bool
	{
		return $this->getContainer()->accessPolicy->canChangeGroupsOrOwner($this);
	}

	/**
	 * Can this user manage at least some site? Superusers, Self-serve users and members of a Manager group.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canManageAnySite(): bool
	{
		return $this->getContainer()->accessPolicy->canManageAnySite($this);
	}

	/**
	 * Is this user a member of any group whose role is Manager (all-sites groups included)?
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function isInManagerGroup(): bool
	{
		return $this->getContainer()->accessPolicy->isInManagerGroup($this);
	}

	public function setPassword($password)
	{
		if (
			$this->getContainer()->appConfig->get('password_hibp', 1)
			&& (new HIBPCheck($this->getContainer()))->isPasswordLeaked($password)
		)
		{
			throw new \RuntimeException(
				$this->getContainer()->language->text('PANOPTICON_SYSERROR_LEAKED_PASSWORD')
			);
		}

		parent::setPassword($password);
	}


	private function loadGroupPrivileges(): array
	{
		$db       = $this->getContainer()->db;
		$groupIDs = implode(
			',',
			array_map(
				$db->quote(...),
				$this->getParameters()->get('usergroups', [])
			)
		);

		if (empty($groupIDs))
		{
			return [];
		}

		$query    = $db->getQuery(true)
			->select([
				$db->quoteName('id'),
				$db->quoteName('privileges'),
			])
			->from($db->quoteName('#__groups'))
			->where($db->quoteName('id') . ' IN(' . $groupIDs . ')');

		return array_map(
			fn(object $x) => Groups::normalisePrivileges($x->privileges),
			$db->setQuery($query)->loadObjectList('id') ?: []
		);
	}

	/**
	 * Load the 2.6.0 grants of the user's groups. Group IDs may be stored as numbers or as strings. Deleted groups
	 * are skipped.
	 *
	 * @return  array<int, array{role: SiteRole, all_sites: bool, site_emails: bool}>
	 */
	private function loadGroupGrants(): array
	{
		$groupIds = [];

		foreach ((array) ($this->getParameters()->get('usergroups', []) ?: []) as $gid)
		{
			if ((is_int($gid) || is_string($gid)) && ctype_digit((string) $gid) && (int) $gid > 0)
			{
				$groupIds[] = (int) $gid;
			}
		}

		$groupIds = array_values(array_unique($groupIds));

		if (empty($groupIds))
		{
			return [];
		}

		$db    = $this->getContainer()->db;
		$query = $db->getQuery(true)
			->select(array_map($db->quoteName(...), ['id', 'role', 'all_sites', 'site_emails']))
			->from($db->quoteName('#__groups'))
			->where($db->quoteName('id') . ' IN(' . implode(',', array_map($db->quote(...), $groupIds)) . ')');

		$grants = [];

		foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row)
		{
			$role = SiteRole::fromStored($row->role);

			$grants[(int) $row->id] = [
				'role'        => $role,
				'all_sites'   => !empty($row->all_sites),
				'site_emails' => Groups::siteEmailsFor($role, $row->site_emails),
			];
		}

		return $grants;
	}
}
