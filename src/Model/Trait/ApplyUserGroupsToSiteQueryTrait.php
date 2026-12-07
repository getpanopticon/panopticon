<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Model\Trait;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Awf\Database\Query;

trait ApplyUserGroupsToSiteQueryTrait
{
	/**
	 * Limit display of sites only to those the user is allowed to access.
	 *
	 * This is common code, used by models which query the `#__sites` table. The rules live in the access policy
	 * (`$container->accessPolicy->scopeSites()`): Superusers see every site; a Self-serve user sees the sites they
	 * own (owning a site means nothing without the Self-serve flag); everyone else sees the sites attached to a
	 * group of theirs whose role is at least `$minimum`, or any site when such a group applies to all sites.
	 *
	 * The filtering has no effect when the model is used under the CLI.
	 *
	 * @param   Query     $query    The query to restrict
	 * @param   SiteRole  $minimum  The least role the user needs on a site for it to be listed
	 * @param   string    $alias    The alias of `#__sites` in the query, if it has one
	 *
	 * @return  void
	 * @since   1.0.5
	 */
	private function applyUserGroupsToQuery(
		Query $query, SiteRole $minimum = SiteRole::VIEWER, string $alias = ''
	): void
	{
		if (defined('AKEEBA_CLI'))
		{
			return;
		}

		$user = $this->container->userManager->getUser();

		$this->container->accessPolicy->scopeSites($query, $user, $minimum, $alias);
	}

}
