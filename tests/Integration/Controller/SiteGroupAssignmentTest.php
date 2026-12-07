<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;

/**
 * A site's groups grant access to it, so only Superusers may change them. Otherwise anyone able to manage a site
 * could give themselves any access carried by a group they belong to.
 */
class SiteGroupAssignmentTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	private int $power;

	private int $existing;

	protected function setUp(): void
	{
		parent::setUp();

		$this->power    = $this->makeGroup(SiteRole::MANAGER);
		$this->existing = $this->makeGroup(SiteRole::MANAGER);
	}

	public static function formInputProvider(): array
	{
		return [
			'groups key'       => [fn(int $g) => ['config' => ['config.groups' => [$g]]]],
			'one list element' => [fn(int $g) => ['config' => ['config.groups.5' => $g]]],
			'doubled dot'      => [fn(int $g) => ['config' => ['config..groups' => [$g]]]],
			'whole node'       => [fn(int $g) => ['config' => ['config' => ['apiKey' => 'abc123', 'groups' => [$g]]]]],
			'groups field'     => [fn(int $g) => ['groups' => [$g]]],
		];
	}

	/**
	 * @dataProvider formInputProvider
	 */
	public function testSelfServeOwnerCannotAddAGroupThroughTheForm(\Closure $input): void
	{
		$owner  = $this->owner();
		$siteId = $this->site($owner, [$this->existing]);

		$this->loginAs($owner);
		$this->saveForm($siteId, $input($this->power));

		$this->assertSame([$this->existing], $this->groupsOf($siteId));
		// The group they tried to add would have made them a Manager of the site, which can publish it
		$this->assertFalse($this->container->userManager->getUser($owner)->canPublishSite($siteId));
	}

	public function testSuperuserChoosesGroupsInTheForm(): void
	{
		$admin  = (int) $this->makeAccessUser('super')->getId();
		$siteId = $this->site($admin, [$this->existing]);

		$this->loginAs($admin);
		$this->saveForm($siteId, ['groups' => [$this->power]]);

		$this->assertSame([$this->power], $this->groupsOf($siteId));
	}

	public function testSiteManagerCannotBatchAssignGroups(): void
	{
		$user   = (int) $this->makeAccessUser('plain', [$this->existing, $this->power])->getId();
		$siteId = $this->site($this->owner(), [$this->existing]);

		$this->loginAs($user);
		$this->dispatch(Sites::class, 'batch', ['cid' => [$siteId], 'groups' => [$this->power]]);

		$this->assertSame([$this->existing], $this->groupsOf($siteId));
	}

	public function testSuperuserCanBatchAssignGroups(): void
	{
		$admin  = (int) $this->makeAccessUser('super')->getId();
		$siteId = $this->site($this->owner(), []);

		$this->loginAs($admin);
		$this->dispatch(Sites::class, 'batch', ['cid' => [$siteId], 'groups' => [$this->power]]);

		$this->assertSame([$this->power], $this->groupsOf($siteId));
	}

	/**
	 * A Self-serve user who also belongs to the powerful group, which their site is not in.
	 */
	private function owner(): int
	{
		return (int) $this->makeAccessUser('selfserve', [$this->power])->getId();
	}

	private function site(int $ownerId, array $groups): int
	{
		return (int) $this->makeAccessSite($ownerId, $groups, ['config' => ['apiKey' => 'abc123']])->getId();
	}

	/**
	 * Submit the site edit form without changing the connection, and make sure it was saved.
	 */
	private function saveForm(int $siteId, array $input): void
	{
		$site = $this->site_($siteId);

		$this->dispatch(
			Sites::class, 'save',
			$input + [
				'view'     => 'sites',
				'id'       => $siteId,
				'name'     => 'Saved by form',
				'url'      => $site->url,
				'apiToken' => 'abc123',
				'enabled'  => '1',
			]
		);

		$this->assertSame('Saved by form', $this->site_($siteId)->name, 'The form was not saved');
	}

	private function site_(int $siteId): object
	{
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->findOrFail($siteId);

		return $site;
	}

	private function groupsOf(int $siteId): array
	{
		return array_map('intval', array_values((array) $this->site_($siteId)->getConfig()->get('config.groups', [])));
	}
}
