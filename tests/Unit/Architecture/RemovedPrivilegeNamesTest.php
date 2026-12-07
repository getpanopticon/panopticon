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
 * The permission names and methods removed in 2.6.0 must not come back (gh-1131).
 *
 * Only the files which legitimately name them may: the upgrade migration (which reads old data), the list of removed
 * names and its guard in User, and the tests of those. The scan also looks for raw reads of the old `privileges` column
 * in the code which ships.
 */
class RemovedPrivilegeNamesTest extends TestCase
{
	/** Words which must not appear anywhere (path relative to the project root => reason it is allowed). */
	private const NAME_ALLOWED = [
		'src/Library/Permissions/LegacyPermissionsMigration.php'                 => 'reads the old data',
		'src/Library/Permissions/RemovedPrivileges.php'                          => 'lists the removed names',
		'src/Library/Permissions/SiteRole.php'                                   => 'maps old privileges to a role, for the migration',
		'tests/Unit/Architecture/RemovedPrivilegeNamesTest.php'                  => 'this test',
		'tests/Unit/Library/Permissions/RemovedPrivilegesTest.php'               => 'tests the list',
		'tests/Unit/Library/Permissions/SiteRoleTest.php'                        => 'tests the mapping',
		'tests/Integration/Permissions/LegacyPermissionsMigrationTest.php'       => 'migration test',
		'tests/Integration/Permissions/StaleLegacyDataTest.php'                  => 'stale data is inert',
		'tests/Integration/Application/RemovedPrivilegeGuardTest.php'            => 'the guard',
		'tests/Integration/CliCommand/UserAndGroupExitCodeTest.php'              => 'CLI refuses removed names',
		'tests/Integration/Model/GroupsPrivilegesTest.php'                       => 'normalisePrivileges() for the migration',
		'tests/Integration/Library/Notification/RecipientResolverTest.php'       => 'old email data keeps working',
		'tests/Integration/View/Main/PermissionsUpgradeNoticeTest.php'           => 'the upgrade notice',
	];

	/** Where the old `privileges` column may be read (path relative to the project root). */
	private const COLUMN_ALLOWED = [
		'src/Library/Permissions/LegacyPermissionsMigration.php' => 'reads the old data',
		'src/Model/Groups.php'                                   => 'normalisePrivileges() and the model property docblock',
		'src/Application/UserPrivileges.php'                     => 'AWF privilege list, not the column',
	];

	private const NAME_PATTERN = '/panopticon\.(admin|view|run|addown|editown)\b|->authorise\(|canReadSite\(|getGroupPrivileges\(|setPrivileges\(|getPrivileges\(/';

	private const COLUMN_PATTERN = "/quoteName\\('privileges'\\)|->privileges\\b|['\"]privileges['\"]/";

	private static function root(): string
	{
		return dirname(__DIR__, 3);
	}

	/**
	 * @return  array<string, string>  Relative path => absolute path
	 */
	private static function files(array $folders, array $extensions): array
	{
		$files = [];

		foreach ($folders as $folder)
		{
			$path = self::root() . '/' . $folder;

			if (!is_dir($path))
			{
				continue;
			}

			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
			);

			foreach ($iterator as $file)
			{
				/** @var \SplFileInfo $file */
				if (!$file->isFile() || !in_array(strtolower($file->getExtension()), $extensions, true))
				{
					continue;
				}

				$relative = str_replace('\\', '/', substr($file->getPathname(), strlen(self::root()) + 1));

				if (str_starts_with($relative, 'tests/browser/node_modules/') || str_contains($relative, '/node_modules/'))
				{
					continue;
				}

				$files[$relative] = $file->getPathname();
			}
		}

		return $files;
	}

	/**
	 * @return  string[]  "path:line: text" for every hit
	 */
	private static function scan(array $files, string $pattern, array $allowed): array
	{
		$hits = [];

		foreach ($files as $relative => $absolute)
		{
			if (isset($allowed[$relative]))
			{
				continue;
			}

			foreach (file($absolute, FILE_IGNORE_NEW_LINES) ?: [] as $i => $line)
			{
				if (preg_match($pattern, $line))
				{
					$hits[] = sprintf('%s:%d: %s', $relative, $i + 1, trim($line));
				}
			}
		}

		return $hits;
	}

	public function testNoRemovedPermissionNameOrMethodIsUsed(): void
	{
		$files = self::files(['src', 'ViewTemplates', 'cli', 'user_code', 'tests'], ['php', 'xml', 'js', 'mjs']);

		// A plausible number: the project has well over a thousand such files. An empty scan proves nothing.
		$this->assertGreaterThan(500, count($files), 'The scan saw too few files');

		$this->assertSame([], self::scan($files, self::NAME_PATTERN, self::NAME_ALLOWED));
	}

	public function testTheOldPrivilegesColumnIsNotReadOutsideTheMigration(): void
	{
		$files = self::files(['src', 'ViewTemplates', 'cli', 'user_code'], ['php']);

		$this->assertGreaterThan(300, count($files), 'The scan saw too few files');

		$this->assertSame([], self::scan($files, self::COLUMN_PATTERN, self::COLUMN_ALLOWED));
	}

	public function testTheAllowListIsNotStale(): void
	{
		foreach (array_merge(array_keys(self::NAME_ALLOWED), array_keys(self::COLUMN_ALLOWED)) as $relative)
		{
			$this->assertFileExists(self::root() . '/' . $relative, 'Allowed file does not exist: ' . $relative);
		}
	}

	public function testTheScanPatternsCatchWhatTheyShould(): void
	{
		foreach (['panopticon.admin', "'panopticon.view'", 'acl.panopticon.run', '$u->authorise(', 'canReadSite(', 'setPrivileges('] as $bad)
		{
			$this->assertSame(1, preg_match(self::NAME_PATTERN, $bad), $bad);
		}

		foreach (['panopticon.viewer', 'panopticon.super', 'panopticon.selfserve', 'panopticon.administrator', 'userMayReadSite('] as $good)
		{
			$this->assertSame(0, preg_match(self::NAME_PATTERN, $good), $good);
		}
	}
}
