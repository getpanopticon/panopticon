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

/**
 * A site's groups grant privileges on it, so only global administrators may change them. Otherwise anyone able to edit
 * a site could give themselves any privilege carried by a group they belong to.
 */
class SiteGroupAssignmentTest extends AbstractControllerIntegrationTestCase
{
	private int $power;

	private int $existing;

	protected function setUp(): void
	{
		parent::setUp();

		$this->power    = $this->createGroup(['panopticon.view', 'panopticon.admin', 'panopticon.run']);
		$this->existing = $this->createGroup(['panopticon.view', 'panopticon.admin']);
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
	public function testEditOwnOwnerCannotAddAGroupThroughTheForm(\Closure $input): void
	{
		$owner  = $this->owner();
		$siteId = $this->site($owner, [$this->existing]);

		$this->loginAs($owner);
		$this->saveForm($siteId, $input($this->power));

		$this->assertSame([$this->existing], $this->groupsOf($siteId));
		$this->assertFalse($this->container->userManager->getUser($owner)->authorise('panopticon.admin', $siteId));
	}

	public function testGlobalAdministratorChoosesGroupsInTheForm(): void
	{
		$admin  = (int) $this->createUser(['parameters' => ['acl.panopticon.admin' => 1, 'acl.panopticon.view' => 1]])
			->getId();
		$siteId = $this->site($admin, [$this->existing]);

		$this->loginAs($admin);
		$this->saveForm($siteId, ['groups' => [$this->power]]);

		$this->assertSame([$this->power], $this->groupsOf($siteId));
	}

	public function testSiteAdministratorCannotBatchAssignGroups(): void
	{
		$user   = (int) $this->createUser(['parameters' => ['usergroups' => [$this->existing, $this->power]]])
			->getId();
		$siteId = $this->site($this->owner(), [$this->existing]);

		$this->loginAs($user);
		$this->dispatch(Sites::class, 'batch', ['cid' => [$siteId], 'groups' => [$this->power]]);

		$this->assertSame([$this->existing], $this->groupsOf($siteId));
	}

	public function testGlobalAdministratorCanBatchAssignGroups(): void
	{
		$admin  = (int) $this->createUser(['parameters' => ['acl.panopticon.admin' => 1]])->getId();
		$siteId = $this->site($this->owner(), []);

		$this->loginAs($admin);
		$this->dispatch(Sites::class, 'batch', ['cid' => [$siteId], 'groups' => [$this->power]]);

		$this->assertSame([$this->power], $this->groupsOf($siteId));
	}

	/**
	 * An Edit Own user who also belongs to the powerful group, which their site is not in.
	 */
	private function owner(): int
	{
		return (int) $this->createUser(
			['parameters' => ['acl.panopticon.editown' => 1, 'usergroups' => [$this->power]]]
		)->getId();
	}

	private function site(int $ownerId, array $groups): int
	{
		return (int) $this->createSite(
			[
				'created_by' => $ownerId,
				'url'        => 'https://site-' . bin2hex(random_bytes(3)) . '.example/api',
				'config'     => json_encode(['config' => ['apiKey' => 'abc123', 'groups' => $groups]]),
			]
		)->getId();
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
