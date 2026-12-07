<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Library\User\User;
use Akeeba\Panopticon\Model\Groups;
use Akeeba\Panopticon\Model\Site;

/**
 * Fixtures for the 2.6.0 permissions: groups with a role, users of the three kinds, sites with an owner and groups.
 *
 * Use it in a class which extends AbstractIntegrationTestCase. Create the groups first, then the users (a user reads
 * their groups when they are loaded), then the sites. Nothing here commits, so the test's rollback cleans up.
 */
trait AccessFixtures
{
	/**
	 * Create a group.
	 *
	 * @param   SiteRole|string  $role        Its role: none, viewer or manager
	 * @param   bool             $allSites    Does it apply to all sites?
	 * @param   bool|null        $siteEmails  Do its members receive site emails? NULL: the role's default.
	 *
	 * @return  int  The group ID
	 */
	protected function makeGroup(SiteRole|string $role, bool $allSites = false, ?bool $siteEmails = null): int
	{
		$group = new Groups($this->container);
		$group->reset();
		$group->title      = 'Access group ' . bin2hex(random_bytes(4));
		$group->privileges = '[]';
		$group->setRole($role);
		$group->setAppliesToAllSites($allSites);
		$group->setReceivesSiteEmails($siteEmails);
		$group->save();

		return (int) $group->getId();
	}

	/**
	 * Create a user and return it, loaded.
	 *
	 * @param   string  $kind      `plain`; `selfserve` (the Self-serve flag); `super` (a Superuser); `guest`
	 *                             (no database row: user ID 0, which belongs to no group)
	 * @param   int[]   $groupIds  The groups the user belongs to
	 */
	protected function makeAccessUser(string $kind, array $groupIds = []): User
	{
		if ($kind === 'guest')
		{
			return $this->container->userManager->getUser(0);
		}

		$parameters = match ($kind)
		{
			'plain' => [],
			'selfserve' => ['acl.panopticon.selfserve' => 1],
			'super' => ['acl.panopticon.super' => 1],
			default => throw new \InvalidArgumentException('Unknown user kind ' . $kind),
		};

		if (!empty($groupIds))
		{
			$parameters['usergroups'] = array_values($groupIds);
		}

		return $this->createUser(['parameters' => $parameters]);
	}

	/**
	 * Create a site and save it through the model (which never commits).
	 *
	 * The site's creator is the owner. The model stamps the current user as the creator, so this logs the owner in
	 * for the duration of the save, then restores whoever was logged in.
	 *
	 * @param   int|null  $ownerId   The owner's user ID. NULL: a new plain user nobody else uses.
	 * @param   array     $groupIds  What to store in `config.groups`, as given: pass strings to store strings.
	 * @param   array     $config    More of the site's configuration, merged over the defaults
	 * @param   string|null  $url    The site's URL. NULL: a random one.
	 */
	protected function makeAccessSite(?int $ownerId, array $groupIds = [], array $config = [], ?string $url = null): Site
	{
		$ownerId ??= (int) $this->makeAccessUser('plain')->getId();
		$config    = array_replace_recursive(
			['cmsType' => 'joomla', 'config' => ['groups' => []]],
			$config
		);

		// array_replace_recursive() would merge the group lists by position; set them outright.
		$config['config']['groups'] = array_values($groupIds);

		$previous = $this->container->userManager->getUser();
		$this->accessLoginAs($ownerId);

		try
		{
			$site = $this->container->mvcFactory->makeTempModel('Site');
			$site->save([
				'name'    => 'Access site ' . bin2hex(random_bytes(4)),
				'url'     => $url ?? 'https://access-' . bin2hex(random_bytes(4)) . '.example.test',
				'enabled' => 1,
				'config'  => json_encode($config),
			]);
		}
		finally
		{
			$this->accessSetCurrentUser($previous);
		}

		return $this->container->mvcFactory->makeTempModel('Site')->findOrFail((int) $site->getId());
	}

	/**
	 * Build what one row of the access matrix describes, and log the user in.
	 *
	 * @param   array{kind: string, ownership: string, attached: string, allsites: string}  $row
	 *          `kind`: plain, selfserve, super, guest. `ownership`: own or other. `attached`: nogroup, none, viewer or
	 *          manager (a group of that role, the user is in it, attached to the site). `allsites`: nogroup, viewer
	 *          or manager (an all-sites group of that role, the user is in it).
	 *
	 * For a guest, the site has a Manager group attached, which the guest cannot be in.
	 *
	 * @return  array{user: User, site: Site}
	 */
	protected function setUpMatrixRow(array $row): array
	{
		$isGuest      = $row['kind'] === 'guest';
		$memberGroups = [];
		$siteGroups   = [];

		if ($isGuest)
		{
			$siteGroups[] = $this->makeGroup(SiteRole::MANAGER);
		}
		elseif ($row['attached'] !== 'nogroup')
		{
			$siteGroups[] = $memberGroups[] = $this->makeGroup($row['attached']);
		}

		if (!$isGuest && $row['allsites'] !== 'nogroup')
		{
			$memberGroups[] = $this->makeGroup($row['allsites'], true);
		}

		$user    = $this->makeAccessUser($row['kind'], $memberGroups);
		$ownerId = $row['ownership'] === 'own' ? (int) $user->getId() : null;
		$site    = $this->makeAccessSite($ownerId, $siteGroups);

		$this->accessLoginAs((int) $user->getId());

		return ['user' => $user, 'site' => $site];
	}

	/**
	 * Log a user in (user ID 0 is a guest).
	 */
	protected function accessLoginAs(int $userId): void
	{
		$this->accessSetCurrentUser($this->container->userManager->getUser($userId));
	}

	private function accessSetCurrentUser(User $user): void
	{
		$manager  = $this->container->userManager;
		$property = (new \ReflectionObject($manager))->getProperty('currentUser');
		$property->setValue($manager, $user);
	}

	/**
	 * Delete what the fixtures leave behind when the code under test commits the test's transaction (the task queue
	 * does), so that the rollback cannot undo it. Left alone, hundreds of leftover sites push the site a later test
	 * looks for off the first page of a list. Call it from tearDown(), after the parent's.
	 */
	protected function purgeCommittedAccessFixtures(): void
	{
		$db = $this->container->db;

		foreach (
			[
				'#__sites'  => 'name LIKE ' . $db->quote('Access site %'),
				'#__groups' => 'title LIKE ' . $db->quote('Access group %'),
			] as $table => $where
		)
		{
			try
			{
				$db->setQuery('DELETE FROM ' . $db->quoteName($table) . ' WHERE ' . $where)->execute();
			}
			catch (\Throwable)
			{
				// Nothing to clean up, or still referenced: the next run's rollback takes care of it
			}
		}
	}
}
