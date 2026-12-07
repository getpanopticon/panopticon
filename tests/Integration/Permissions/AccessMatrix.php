<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Permissions;

defined('AKEEBA') || die;

/**
 * The 2.6.0 permissions, row by row: the single source of truth for who may do what to a site.
 *
 * The rows are written by hand from the table in gh-1131 and `.claude/memory/permissions-2.6.0.md`. They are not
 * computed, so that a bug in the policy cannot hide in the test. Read any row and check it against the rules:
 *
 * - A Superuser may do everything.
 * - Self-serve + owning the site: view, reload, manage and delete it. Not publish it. Owning it without the flag
 *   gives nothing. The flag alone gives only "add a site".
 * - A group the user belongs to gives its role (none, viewer, manager) on the sites it is attached to, and, when it
 *   applies to all sites, on every site. A Viewer may view and reload. A Manager may also manage, delete and publish.
 *   A group never lets its members add sites: managing and adding sites are separate jobs.
 * - Only Superusers change a site's groups or owner, or administer the application.
 *
 * Row layout: user kind, ownership, role of a group which is attached to the site and the user is in, role of an
 * all-sites group the user is in, and the expected answers, in this column order:
 *
 *     view reload manage delete publish addsite assign admin
 *
 * `assign` is "change the site's groups or owner"; `admin` is "administer the application" (configuration, users,
 * groups, logs, mail templates, all scheduled tasks, self-update). 1 means allowed, 0 means not.
 *
 * Kinds: plain, selfserve, super, guest (no account, in no group). Ownership: own (the user created the site), other.
 * The groups: nogroup (the user has no such group), none, viewer, manager.
 */
final class AccessMatrix
{
	/** The action columns of every row's last element, in order. */
	public const ACTIONS = ['view', 'reload', 'manage', 'delete', 'publish', 'addsite', 'assign', 'admin'];

	/**
	 * [kind, ownership, attached group's role, all-sites group's role, 'view reload manage delete publish addsite assign admin']
	 */
	public const ROWS = [
		// A plain user who owns the site: ownership alone gives nothing. Only groups do.
		['plain', 'own', 'nogroup', 'nogroup', '0 0 0 0 0 0 0 0'],
		['plain', 'own', 'nogroup', 'viewer', '1 1 0 0 0 0 0 0'],
		['plain', 'own', 'nogroup', 'manager', '1 1 1 1 1 0 0 0'],
		['plain', 'own', 'none', 'nogroup', '0 0 0 0 0 0 0 0'],
		['plain', 'own', 'none', 'viewer', '1 1 0 0 0 0 0 0'],
		['plain', 'own', 'none', 'manager', '1 1 1 1 1 0 0 0'],
		['plain', 'own', 'viewer', 'nogroup', '1 1 0 0 0 0 0 0'],
		['plain', 'own', 'viewer', 'viewer', '1 1 0 0 0 0 0 0'],
		['plain', 'own', 'viewer', 'manager', '1 1 1 1 1 0 0 0'],
		['plain', 'own', 'manager', 'nogroup', '1 1 1 1 1 0 0 0'],
		['plain', 'own', 'manager', 'viewer', '1 1 1 1 1 0 0 0'],
		['plain', 'own', 'manager', 'manager', '1 1 1 1 1 0 0 0'],

		// A plain user who does not own the site: the same, groups only.
		['plain', 'other', 'nogroup', 'nogroup', '0 0 0 0 0 0 0 0'],
		['plain', 'other', 'nogroup', 'viewer', '1 1 0 0 0 0 0 0'],
		['plain', 'other', 'nogroup', 'manager', '1 1 1 1 1 0 0 0'],
		['plain', 'other', 'none', 'nogroup', '0 0 0 0 0 0 0 0'],
		['plain', 'other', 'none', 'viewer', '1 1 0 0 0 0 0 0'],
		['plain', 'other', 'none', 'manager', '1 1 1 1 1 0 0 0'],
		['plain', 'other', 'viewer', 'nogroup', '1 1 0 0 0 0 0 0'],
		['plain', 'other', 'viewer', 'viewer', '1 1 0 0 0 0 0 0'],
		['plain', 'other', 'viewer', 'manager', '1 1 1 1 1 0 0 0'],
		['plain', 'other', 'manager', 'nogroup', '1 1 1 1 1 0 0 0'],
		['plain', 'other', 'manager', 'viewer', '1 1 1 1 1 0 0 0'],
		['plain', 'other', 'manager', 'manager', '1 1 1 1 1 0 0 0'],

		// A Self-serve user who owns the site: manages and deletes it, may add sites, but publishes only as a Manager through a group.
		['selfserve', 'own', 'nogroup', 'nogroup', '1 1 1 1 0 1 0 0'],
		['selfserve', 'own', 'nogroup', 'viewer', '1 1 1 1 0 1 0 0'],
		['selfserve', 'own', 'nogroup', 'manager', '1 1 1 1 1 1 0 0'],
		['selfserve', 'own', 'none', 'nogroup', '1 1 1 1 0 1 0 0'],
		['selfserve', 'own', 'none', 'viewer', '1 1 1 1 0 1 0 0'],
		['selfserve', 'own', 'none', 'manager', '1 1 1 1 1 1 0 0'],
		['selfserve', 'own', 'viewer', 'nogroup', '1 1 1 1 0 1 0 0'],
		['selfserve', 'own', 'viewer', 'viewer', '1 1 1 1 0 1 0 0'],
		['selfserve', 'own', 'viewer', 'manager', '1 1 1 1 1 1 0 0'],
		['selfserve', 'own', 'manager', 'nogroup', '1 1 1 1 1 1 0 0'],
		['selfserve', 'own', 'manager', 'viewer', '1 1 1 1 1 1 0 0'],
		['selfserve', 'own', 'manager', 'manager', '1 1 1 1 1 1 0 0'],

		// A Self-serve user who does not own the site: owns nothing here, so groups only; may still add sites.
		['selfserve', 'other', 'nogroup', 'nogroup', '0 0 0 0 0 1 0 0'],
		['selfserve', 'other', 'nogroup', 'viewer', '1 1 0 0 0 1 0 0'],
		['selfserve', 'other', 'nogroup', 'manager', '1 1 1 1 1 1 0 0'],
		['selfserve', 'other', 'none', 'nogroup', '0 0 0 0 0 1 0 0'],
		['selfserve', 'other', 'none', 'viewer', '1 1 0 0 0 1 0 0'],
		['selfserve', 'other', 'none', 'manager', '1 1 1 1 1 1 0 0'],
		['selfserve', 'other', 'viewer', 'nogroup', '1 1 0 0 0 1 0 0'],
		['selfserve', 'other', 'viewer', 'viewer', '1 1 0 0 0 1 0 0'],
		['selfserve', 'other', 'viewer', 'manager', '1 1 1 1 1 1 0 0'],
		['selfserve', 'other', 'manager', 'nogroup', '1 1 1 1 1 1 0 0'],
		['selfserve', 'other', 'manager', 'viewer', '1 1 1 1 1 1 0 0'],
		['selfserve', 'other', 'manager', 'manager', '1 1 1 1 1 1 0 0'],

		// A Superuser who owns the site: everything, whatever the groups say.
		['super', 'own', 'nogroup', 'nogroup', '1 1 1 1 1 1 1 1'],
		['super', 'own', 'nogroup', 'viewer', '1 1 1 1 1 1 1 1'],
		['super', 'own', 'nogroup', 'manager', '1 1 1 1 1 1 1 1'],
		['super', 'own', 'none', 'nogroup', '1 1 1 1 1 1 1 1'],
		['super', 'own', 'none', 'viewer', '1 1 1 1 1 1 1 1'],
		['super', 'own', 'none', 'manager', '1 1 1 1 1 1 1 1'],
		['super', 'own', 'viewer', 'nogroup', '1 1 1 1 1 1 1 1'],
		['super', 'own', 'viewer', 'viewer', '1 1 1 1 1 1 1 1'],
		['super', 'own', 'viewer', 'manager', '1 1 1 1 1 1 1 1'],
		['super', 'own', 'manager', 'nogroup', '1 1 1 1 1 1 1 1'],
		['super', 'own', 'manager', 'viewer', '1 1 1 1 1 1 1 1'],
		['super', 'own', 'manager', 'manager', '1 1 1 1 1 1 1 1'],

		// A Superuser who does not own the site: everything, whatever the groups say.
		['super', 'other', 'nogroup', 'nogroup', '1 1 1 1 1 1 1 1'],
		['super', 'other', 'nogroup', 'viewer', '1 1 1 1 1 1 1 1'],
		['super', 'other', 'nogroup', 'manager', '1 1 1 1 1 1 1 1'],
		['super', 'other', 'none', 'nogroup', '1 1 1 1 1 1 1 1'],
		['super', 'other', 'none', 'viewer', '1 1 1 1 1 1 1 1'],
		['super', 'other', 'none', 'manager', '1 1 1 1 1 1 1 1'],
		['super', 'other', 'viewer', 'nogroup', '1 1 1 1 1 1 1 1'],
		['super', 'other', 'viewer', 'viewer', '1 1 1 1 1 1 1 1'],
		['super', 'other', 'viewer', 'manager', '1 1 1 1 1 1 1 1'],
		['super', 'other', 'manager', 'nogroup', '1 1 1 1 1 1 1 1'],
		['super', 'other', 'manager', 'viewer', '1 1 1 1 1 1 1 1'],
		['super', 'other', 'manager', 'manager', '1 1 1 1 1 1 1 1'],

		// A guest: the site has a Manager group attached, but the guest is not in it, and the guest owns nothing.
		['guest', 'other', 'nogroup', 'nogroup', '0 0 0 0 0 0 0 0'],
	];

	/**
	 * Data provider rows: a readable name => [kind, ownership, attached, allsites, expected action => bool map].
	 *
	 * @return  array<string, array{0: string, 1: string, 2: string, 3: string, 4: array<string, bool>}>
	 */
	public static function rows(): array
	{
		$rows = [];

		foreach (self::ROWS as [$kind, $ownership, $attached, $allSites, $answers])
		{
			$flags = array_map(fn(string $flag) => $flag === '1', explode(' ', $answers));

			$rows[sprintf('%s, %s site, attached group: %s, all-sites group: %s', $kind, $ownership, $attached, $allSites)] = [
				$kind, $ownership, $attached, $allSites, array_combine(self::ACTIONS, $flags),
			];
		}

		return $rows;
	}
}
