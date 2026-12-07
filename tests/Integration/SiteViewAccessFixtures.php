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
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Awf\Registry\Registry;

/**
 * A site full of secrets, and users with various levels of access to it (see AccessFixtures).
 */
trait SiteViewAccessFixtures
{
	use AccessFixtures;

	protected static function secrets(): array
	{
		return [
			'SECRET-URLPASS', 'SECRET-APIKEY', 'SECRET-HTTPPASS', 'SECRET-ADMINPASS', 'SECRET-BACKUPKEY',
			'SECRET-BACKUPINFO', 'SECRET-ADMINTOOLS', 'SECRET-DLKEY', 'SECRET-EXTRAQUERY', 'SECRET-DOWNLOADURL',
			'SECRET-UNKNOWN',
		];
	}

	/**
	 * Create a site full of secrets and log in as a user of the given kind. Returns the site ID.
	 *
	 * Kinds: `viewer` (member of a Viewer group attached to the site); `manager` (member of a Manager group attached
	 * to it); `none-group` (member of a role-none group attached to it); `allsites-viewer` and `allsites-manager`
	 * (member of an all-sites group which is not attached); `selfserve-owner` (Self-serve flag, owns it); `owner`
	 * (owns it, no Self-serve flag); `super`; `stranger` (a plain user with nothing to do with it).
	 */
	protected function loginViewerOfNewSite(string $kind): int
	{
		$groupIds   = [];
		$memberOf   = [];
		$userKind   = 'plain';
		$isOwner    = false;

		switch ($kind)
		{
			case 'viewer':
				$groupIds[] = $memberOf[] = $this->makeGroup(SiteRole::VIEWER);
				break;

			case 'manager':
				$groupIds[] = $memberOf[] = $this->makeGroup(SiteRole::MANAGER);
				break;

			case 'none-group':
				$groupIds[] = $memberOf[] = $this->makeGroup(SiteRole::NONE);
				break;

			case 'allsites-viewer':
				$memberOf[] = $this->makeGroup(SiteRole::VIEWER, true);
				break;

			case 'allsites-manager':
				$memberOf[] = $this->makeGroup(SiteRole::MANAGER, true);
				break;

			case 'selfserve-owner':
				$userKind = 'selfserve';
				$isOwner  = true;
				break;

			case 'owner':
				$isOwner = true;
				break;

			case 'super':
				$userKind = 'super';
				break;

			case 'stranger':
				break;

			default:
				throw new \InvalidArgumentException('Unknown kind ' . $kind);
		}

		$user   = $this->makeAccessUser($userKind, $memberOf);
		$config = [
			'cmsType'      => 'joomla',
			'config'       => [
				'apiKey'                     => 'SECRET-APIKEY',
				'password'                   => 'SECRET-HTTPPASS',
				'diaxeiristis_sunthimatiko'  => 'SECRET-ADMINPASS',
				'somethingNew'               => 'SECRET-UNKNOWN',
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

		$site = $this->makeAccessSite(
			$isOwner ? (int) $user->getId() : null,
			$groupIds,
			$config,
			'https://someone:SECRET-URLPASS@example.test/api'
		);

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
