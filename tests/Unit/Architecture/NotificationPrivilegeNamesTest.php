<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Architecture;

defined('AKEEBA') || die;

use PHPUnit\Framework\TestCase;

/**
 * A list of privileges naming one which does not exist matches nobody, silently: emails asking for the non-existent
 * panopticon.manage only ever reached Super Users. Every list including panopticon.super must name real privileges.
 */
class NotificationPrivilegeNamesTest extends TestCase
{
	private const PRIVILEGES = ['super', 'admin', 'view', 'run', 'addown', 'editown'];

	public function testPrivilegeListsNameExistingPrivileges(): void
	{
		$files   = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator(APATH_ROOT . '/src', \FilesystemIterator::SKIP_DOTS)
		);
		$lists   = 0;
		$unknown = [];

		foreach ($files as $file)
		{
			if ($file->getExtension() !== 'php')
			{
				continue;
			}

			preg_match_all("/\[[^\[\]]*'panopticon\.super'[^\[\]]*\]/", file_get_contents($file->getPathname()), $matches);

			foreach ($matches[0] as $list)
			{
				$lists++;
				preg_match_all("/'panopticon\.([a-zA-Z_]+)'/", $list, $names);

				foreach (array_diff($names[1], self::PRIVILEGES) as $name)
				{
					$unknown[] = substr($file->getPathname(), strlen(APATH_ROOT) + 1) . ': panopticon.' . $name;
				}
			}
		}

		$this->assertGreaterThan(10, $lists, 'The scan must find the privilege lists');
		$this->assertSame([], $unknown);
	}
}
