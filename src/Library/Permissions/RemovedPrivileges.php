<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Permissions;

defined('AKEEBA') || die;

/**
 * The user privileges which were removed in Panopticon 2.6.0, and what replaces each of them.
 *
 * @since __DEPLOY_VERSION__
 */
final class RemovedPrivileges
{
	/**
	 * Removed privilege name => replacement text (English).
	 *
	 * @since __DEPLOY_VERSION__
	 */
	public const REPLACEMENTS = [
		'panopticon.view'    => 'membership of a group with the Viewer role (an all-sites group for every site)',
		'panopticon.run'     => 'membership of a group with the Manager role',
		'panopticon.admin'   => 'membership of a group with the Manager role',
		'panopticon.addown'  => 'panopticon.selfserve',
		'panopticon.editown' => 'panopticon.selfserve',
	];

	/**
	 * The removed privilege names.
	 *
	 * @since __DEPLOY_VERSION__
	 */
	public const NAMES = [
		'panopticon.view',
		'panopticon.run',
		'panopticon.admin',
		'panopticon.addown',
		'panopticon.editown',
	];

	/**
	 * Was this privilege name removed in 2.6.0?
	 *
	 * @param   string  $name  The privilege name, e.g. `panopticon.admin`
	 *
	 * @return  bool
	 * @since   __DEPLOY_VERSION__
	 */
	public static function isRemoved(string $name): bool
	{
		return in_array($name, self::NAMES, true);
	}

	/**
	 * What replaces a removed privilege? NULL when the name was not removed.
	 *
	 * @param   string  $name  The privilege name
	 *
	 * @return  string|null
	 * @since   __DEPLOY_VERSION__
	 */
	public static function replacementFor(string $name): ?string
	{
		return self::REPLACEMENTS[$name] ?? null;
	}
}
