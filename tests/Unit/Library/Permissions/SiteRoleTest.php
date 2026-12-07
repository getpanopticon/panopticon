<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Permissions\SiteRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SiteRoleTest extends TestCase
{
	public function testRanks(): void
	{
		$this->assertSame(0, SiteRole::NONE->rank());
		$this->assertSame(1, SiteRole::VIEWER->rank());
		$this->assertSame(2, SiteRole::MANAGER->rank());
	}

	public function testAtLeast(): void
	{
		foreach (SiteRole::cases() as $a)
		{
			foreach (SiteRole::cases() as $b)
			{
				$this->assertSame($a->rank() >= $b->rank(), $a->atLeast($b), $a->value . ' vs ' . $b->value);
			}
		}

		$this->assertTrue(SiteRole::MANAGER->atLeast(SiteRole::VIEWER));
		$this->assertFalse(SiteRole::VIEWER->atLeast(SiteRole::MANAGER));
		$this->assertFalse(SiteRole::NONE->atLeast(SiteRole::VIEWER));
	}

	public function testDefaultSiteEmails(): void
	{
		$this->assertTrue(SiteRole::MANAGER->defaultSiteEmails());
		$this->assertFalse(SiteRole::VIEWER->defaultSiteEmails());
		$this->assertFalse(SiteRole::NONE->defaultSiteEmails());
	}

	public static function storedProvider(): array
	{
		return [
			'none'           => ['none', SiteRole::NONE],
			'viewer'         => ['viewer', SiteRole::VIEWER],
			'manager'        => ['manager', SiteRole::MANAGER],
			'case and spaces' => [' Manager ', SiteRole::MANAGER],
			'null'           => [null, SiteRole::NONE],
			'empty'          => ['', SiteRole::NONE],
			'junk'           => ['superuser', SiteRole::NONE],
			'int'            => [1, SiteRole::NONE],
			'array'          => [['manager'], SiteRole::NONE],
			'bool'           => [true, SiteRole::NONE],
		];
	}

	#[DataProvider('storedProvider')]
	public function testFromStored(mixed $value, SiteRole $expected): void
	{
		$this->assertSame($expected, SiteRole::fromStored($value));
	}

	public static function legacyProvider(): array
	{
		return [
			'nothing'          => [[], SiteRole::NONE],
			'view'             => [['panopticon.view'], SiteRole::VIEWER],
			'run'              => [['panopticon.run'], SiteRole::MANAGER],
			'admin'            => [['panopticon.admin'], SiteRole::MANAGER],
			'view+run'         => [['panopticon.view', 'panopticon.run'], SiteRole::MANAGER],
			'view+admin'       => [['panopticon.view', 'panopticon.admin'], SiteRole::MANAGER],
			'run+admin'        => [['panopticon.run', 'panopticon.admin'], SiteRole::MANAGER],
			'view+run+admin'   => [['panopticon.view', 'panopticon.run', 'panopticon.admin'], SiteRole::MANAGER],
			'unrelated'        => [['panopticon.super'], SiteRole::NONE],
		];
	}

	#[DataProvider('legacyProvider')]
	public function testFromLegacyPrivileges(array $privileges, SiteRole $expected): void
	{
		$this->assertSame($expected, SiteRole::fromLegacyPrivileges($privileges));
	}
}
