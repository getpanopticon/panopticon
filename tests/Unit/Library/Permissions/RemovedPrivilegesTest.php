<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Permissions\RemovedPrivileges;
use PHPUnit\Framework\TestCase;

class RemovedPrivilegesTest extends TestCase
{
	public function testEveryRemovedNameHasAReplacement(): void
	{
		$this->assertCount(5, RemovedPrivileges::NAMES);

		foreach (RemovedPrivileges::NAMES as $name)
		{
			$this->assertTrue(RemovedPrivileges::isRemoved($name));
			$this->assertNotEmpty(RemovedPrivileges::replacementFor($name));
		}
	}

	public function testReplacements(): void
	{
		$this->assertSame('panopticon.selfserve', RemovedPrivileges::replacementFor('panopticon.addown'));
		$this->assertSame('panopticon.selfserve', RemovedPrivileges::replacementFor('panopticon.editown'));
		$this->assertStringContainsString('Viewer', RemovedPrivileges::replacementFor('panopticon.view'));
		$this->assertStringContainsString('Manager', RemovedPrivileges::replacementFor('panopticon.run'));
		$this->assertStringContainsString('Manager', RemovedPrivileges::replacementFor('panopticon.admin'));
	}

	public function testCurrentAndUnknownNamesAreNotRemoved(): void
	{
		foreach (['panopticon.super', 'panopticon.selfserve', 'panopticon.bogus', '', 'view'] as $name)
		{
			$this->assertFalse(RemovedPrivileges::isRemoved($name));
			$this->assertNull(RemovedPrivileges::replacementFor($name));
		}
	}
}
