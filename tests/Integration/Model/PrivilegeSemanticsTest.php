<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;

/**
 * Pins what each privilege gives on a site, as documented in .claude/memory/permissions.md. Do not change an expectation
 * here without asking the maintainer.
 */
class PrivilegeSemanticsTest extends AbstractControllerIntegrationTestCase
{
	public static function privilegeProvider(): array
	{
		// global privilege held, is the user the site's creator, privileges authorise() then grants on the site
		return [
			'super'                         => ['super', false, ['admin', 'view', 'run', 'editown']],
			'admin does not include run'    => ['admin', false, ['admin']],
			'run does not include admin'    => ['run', false, ['run']],
			'view'                          => ['view', false, ['view']],
			'edit own, own site'            => ['editown', true, ['view', 'run', 'editown']],
			"edit own, someone else's site" => ['editown', false, []],
			'add own, own site'             => ['addown', true, []],
		];
	}

	/**
	 * Otherwise whoever adds a site would have to ask for View on it before being able to see it.
	 */
	public function testTheCreatorSeesTheSiteWithoutAnyPrivilege(): void
	{
		$creator  = $this->createUser();
		$stranger = $this->createUser();
		$site     = $this->createSite(['created_by' => (int) $creator->getId()]);

		$this->assertTrue($creator->canReadSite($site));
		$this->assertFalse($stranger->canReadSite($site));
	}

	/**
	 * @dataProvider privilegeProvider
	 */
	public function testWhatAPrivilegeGrantsOnASite(string $held, bool $isCreator, array $granted): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.' . $held => 1]]);
		$site = $this->createSite($isCreator ? ['created_by' => (int) $user->getId()] : []);

		foreach (['admin', 'view', 'run', 'editown'] as $privilege)
		{
			$this->assertSame(
				in_array($privilege, $granted, true),
				$user->authorise('panopticon.' . $privilege, (int) $site->getId()),
				$privilege
			);
		}
	}
}
