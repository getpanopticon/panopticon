<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\Notification;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Notification\RecipientResolver;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Registry\Registry;

/**
 * Tests for RecipientResolver::resolveUserIds() — the shared recipient-resolution logic used by
 * both Web Push and any onNotificationSend plugin.
 *
 * @since 2.3.0
 */
class RecipientResolverTest extends AbstractControllerIntegrationTestCase
{
	public function testRecipientIdOverrideTakesPrecedence(): void
	{
		$data = new Registry();
		$data->set('recipient_id', 42);
		// A permission that would otherwise match nobody in the DB, to prove it's ignored.
		$data->set('permissions', ['panopticon.nonexistent']);

		$userIds = (new RecipientResolver())->resolveUserIds($data, null);

		$this->assertSame([42], $userIds);
	}

	public function testResolvesUsersByPermission(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);

		$data = new Registry();
		$data->set('permissions', ['panopticon.super']);

		$userIds = (new RecipientResolver())->resolveUserIds($data, null);

		$this->assertContains((int) $user->getId(), $userIds);
	}

	public function testOnlyMailGroupsRestrictsToGivenGroups(): void
	{
		$groupId = random_int(100000, 999999);

		$user = $this->createUser(['parameters' => ['usergroups' => [$groupId]]]);

		$data = new Registry();
		// only_email_groups=true means permissions are ignored entirely; only email_groups count.
		$data->set('permissions', ['panopticon.nonexistent']);
		$data->set('email_groups', [$groupId]);
		$data->set('only_email_groups', true);

		$userIds = (new RecipientResolver())->resolveUserIds($data, null);

		$this->assertContains((int) $user->getId(), $userIds);
	}

	public static function groupIdStorageProvider(): array
	{
		return [
			'IDs stored as integers' => [false],
			'IDs stored as strings'  => [true],
		];
	}

	/**
	 * @dataProvider groupIdStorageProvider
	 */
	public function testGroupedSiteResolvesSuperUsersAndGroupAdministrators(bool $asString): void
	{
		$adminGroup = $this->createGroup(['panopticon.view', 'panopticon.admin']);
		$viewGroup  = $this->createGroup(['panopticon.view']);
		$cast       = fn(int $id) => $asString ? (string) $id : $id;

		$super  = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$admin  = $this->createUser(['parameters' => ['usergroups' => [$cast($adminGroup)]]]);
		$viewer = $this->createUser(['parameters' => ['usergroups' => [$cast($viewGroup)]]]);
		$site   = $this->createSite(
			['config' => json_encode(['config' => ['groups' => [$cast($adminGroup), $cast($viewGroup)]]])]
		);

		$data = new Registry();
		$data->set('permissions', ['panopticon.super', 'panopticon.admin', 'panopticon.editown']);

		$userIds = (new RecipientResolver())->resolveUserIds($data, (int) $site->getId());

		$this->assertContains((int) $super->getId(), $userIds, 'Super User');
		$this->assertContains((int) $admin->getId(), $userIds, 'Group administrator');
		$this->assertNotContains((int) $viewer->getId(), $userIds, 'View-only member');
	}

	/**
	 * A user query without any condition would return every user.
	 */
	public function testNothingToMatchYieldsNoRecipients(): void
	{
		$group = $this->createGroup(['panopticon.admin']);
		$this->createUser(['parameters' => ['usergroups' => [$group]]]);
		$site = $this->createSite(['config' => json_encode(['config' => ['groups' => [$group]]])]);

		$resolver = new RecipientResolver();

		$this->assertSame([], $resolver->resolveUserIds(new Registry(), (int) $site->getId()), 'Grouped site');
		$this->assertSame([], $resolver->resolveUserIds(new Registry(), null), 'No site');
	}

	public function testNoMatchYieldsEmptyArray(): void
	{
		$data = new Registry();
		$data->set('permissions', ['panopticon.nonexistent']);

		$userIds = (new RecipientResolver())->resolveUserIds($data, null);

		$this->assertSame([], $userIds);
	}

	private function createGroup(array $privileges): int
	{
		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->insert($db->quoteName('#__groups'))
				->columns([$db->quoteName('title'), $db->quoteName('privileges')])
				->values(
					$db->quote('Group ' . bin2hex(random_bytes(4))) . ', ' . $db->quote(json_encode($privileges))
				)
		)->execute();

		return (int) $db->insertid();
	}
}
