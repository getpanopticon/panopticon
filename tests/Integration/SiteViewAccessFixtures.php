<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Task\CallbackInterface;
use Akeeba\Panopticon\Library\Task\Status;
use Akeeba\Panopticon\Model\Groups;
use Awf\Registry\Registry;

/**
 * A site full of secrets, and users with various levels of access to it.
 */
trait SiteViewAccessFixtures
{
	protected static function secrets(): array
	{
		return [
			'SECRET-URLPASS', 'SECRET-APIKEY', 'SECRET-HTTPPASS', 'SECRET-ADMINPASS', 'SECRET-BACKUPKEY',
			'SECRET-BACKUPINFO', 'SECRET-ADMINTOOLS', 'SECRET-DLKEY', 'SECRET-EXTRAQUERY', 'SECRET-DOWNLOADURL',
			'SECRET-UNKNOWN',
		];
	}

	/**
	 * Create a site and log in as a user of the given kind. Returns the site ID.
	 */
	protected function loginViewerOfNewSite(string $kind): int
	{
		$groupPrivileges = match ($kind)
		{
			'group' => ['panopticon.view'],
			'group-run-only' => ['panopticon.run'],
			'group-admin' => ['panopticon.view', 'panopticon.admin'],
			default => null,
		};

		$parameters = match ($kind)
		{
			'global' => ['acl.panopticon.view' => 1],
			'owner-editown' => ['acl.panopticon.editown' => 1],
			'super' => ['acl.panopticon.super' => 1],
			default => [],
		};

		$groupId = null;

		if ($groupPrivileges !== null)
		{
			$group = new Groups($this->container);
			$group->reset();
			$group->title = 'View access ' . bin2hex(random_bytes(3));
			$group->setPrivileges($groupPrivileges);
			$group->save();
			$groupId                  = (int) $group->getId();
			$parameters['usergroups'] = [$groupId];
		}

		$user   = $this->createUser(['parameters' => $parameters]);
		$config = [
			'cmsType'      => 'joomla',
			'config'       => [
				'apiKey'                     => 'SECRET-APIKEY',
				'password'                   => 'SECRET-HTTPPASS',
				'diaxeiristis_sunthimatiko'  => 'SECRET-ADMINPASS',
				'somethingNew'               => 'SECRET-UNKNOWN',
				'groups'                     => $groupId === null ? [] : [$groupId],
			],
			'core'         => [
				'current'    => ['version' => '5.2.0'],
				'php'        => '8.3.1',
				'admintools' => ['secret_word' => 'SECRET-ADMINTOOLS'],
			],
			'akeebabackup' => [
				'endpoint' => ['secret' => 'SECRET-BACKUPKEY'],
				'info'     => ['installed' => true, 'secret' => 'SECRET-BACKUPINFO'],
			],
			'extensions'   => [
				'list' => [
					'42' => [
						'extension_id' => 42,
						'name'         => 'com_example',
						'type'         => 'component',
						'element'      => 'com_example',
						'version'      => ['current' => '1.0.0', 'new' => '1.1.0', 'security' => 3],
						'extra_query'  => 'dlid=SECRET-EXTRAQUERY',
						'update'       => ['downloadurl' => 'https://dl.test/?key=SECRET-DOWNLOADURL'],
						'downloadkey'  => ['supported' => true, 'valid' => true, 'value' => 'SECRET-DLKEY'],
					],
				],
			],
		];

		// Saving a site records the current user as its creator.
		$creator = in_array($kind, ['owner', 'owner-editown'], true) ? $user : $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $creator->getId());

		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save([
			'name'    => 'View access ' . bin2hex(random_bytes(3)),
			'url'     => 'https://someone:SECRET-URLPASS@example.test/api',
			'enabled' => 1,
			'config'  => json_encode($config),
		]);

		$this->loginAs((int) $user->getId());

		return (int) $site->getId();
	}

	/**
	 * Replace the refresh tasks with no-ops, so nothing touches the network.
	 */
	protected function stubRefreshTasks(): void
	{
		foreach (['refreshsiteinfo', 'refreshinstalledextensions'] as $type)
		{
			$this->container->taskRegistry->add($type, new class($type) implements CallbackInterface {
				public function __construct(private readonly string $type) {}

				public function __invoke(object $task, Registry $storage): int
				{
					return Status::OK->value;
				}

				public function getTaskType(): string
				{
					return $this->type;
				}

				public function getDescription(): string
				{
					return 'Test stub';
				}
			});
		}
	}
}
