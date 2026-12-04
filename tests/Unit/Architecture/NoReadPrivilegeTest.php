<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Architecture;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * There is no `read` privilege; reading a site needs `view`. Asking for `read` locks out everyone but Super Users
 * (gh-1122), which is easy to miss when testing as one.
 *
 * @since  __DEPLOY_VERSION__
 */
class NoReadPrivilegeTest extends AbstractUnitTestCase
{
	public function testNothingAsksForTheReadPrivilege(): void
	{
		$root      = dirname(__DIR__, 3);
		$offenders = [];
		$scanned   = 0;

		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) as $file)
		{
			if ($file->getExtension() !== 'php')
			{
				continue;
			}

			$scanned++;
			$code = (string) file_get_contents($file->getPathname());

			if (preg_match('/getSiteWithPermission\([^;]*[\'"]read[\'"]|(authorise|getPrivilege)\(\s*[\'"]panopticon\.read[\'"]/', $code))
			{
				$offenders[] = str_replace($root . '/', '', $file->getPathname());
			}
		}

		$this->assertGreaterThan(100, $scanned);
		$this->assertSame([], $offenders);
	}
}
