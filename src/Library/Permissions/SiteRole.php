<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Permissions;

defined('AKEEBA') || die;

/**
 * The role a user group gives its members on the sites the group applies to.
 *
 * @since __DEPLOY_VERSION__
 */
enum SiteRole: string
{
	case NONE = 'none';
	case VIEWER = 'viewer';
	case MANAGER = 'manager';

	/**
	 * Parse a role as stored in the database. NULL, empty or unknown values fail closed to NONE.
	 *
	 * @param   mixed  $value  The stored value
	 *
	 * @return  self
	 * @since   __DEPLOY_VERSION__
	 */
	public static function fromStored(mixed $value): self
	{
		if (!is_string($value))
		{
			return self::NONE;
		}

		return self::tryFrom(strtolower(trim($value))) ?? self::NONE;
	}

	/**
	 * Map the legacy (pre-2.6.0) group privileges to a role. This is the only place which does so.
	 *
	 * @param   string[]  $privileges  List as returned by Groups::normalisePrivileges()
	 *
	 * @return  self
	 * @since   __DEPLOY_VERSION__
	 */
	public static function fromLegacyPrivileges(array $privileges): self
	{
		if (in_array('panopticon.run', $privileges, true) || in_array('panopticon.admin', $privileges, true))
		{
			return self::MANAGER;
		}

		if (in_array('panopticon.view', $privileges, true))
		{
			return self::VIEWER;
		}

		return self::NONE;
	}

	/**
	 * Numeric rank: none = 0, viewer = 1, manager = 2.
	 *
	 * @return  int
	 * @since   __DEPLOY_VERSION__
	 */
	public function rank(): int
	{
		return match ($this)
		{
			self::NONE => 0,
			self::VIEWER => 1,
			self::MANAGER => 2,
		};
	}

	/**
	 * Does this role give at least as much access as the other one?
	 *
	 * @param   self  $other
	 *
	 * @return  bool
	 * @since   __DEPLOY_VERSION__
	 */
	public function atLeast(self $other): bool
	{
		return $this->rank() >= $other->rank();
	}

	/**
	 * Do members of a group with this role receive site emails when the group does not say otherwise?
	 *
	 * @return  bool
	 * @since   __DEPLOY_VERSION__
	 */
	public function defaultSiteEmails(): bool
	{
		return $this === self::MANAGER;
	}
}
