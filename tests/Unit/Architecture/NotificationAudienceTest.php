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
 * Every notification names its audience: `site` (the site audience) or `superusers` (about Panopticon itself). An
 * unknown name would silently fall back to a default in the RecipientResolver, and mail data which still carries the
 * 2.5.x `permissions` list would not mean what its author thinks.
 */
class NotificationAudienceTest extends TestCase
{
	private const AUDIENCES = ['site', 'superusers'];

	private function sourceFiles(): iterable
	{
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator(APATH_ROOT . '/src', \FilesystemIterator::SKIP_DOTS)
		);

		foreach ($files as $file)
		{
			if ($file->getExtension() === 'php')
			{
				yield substr($file->getPathname(), strlen(APATH_ROOT) + 1) => file_get_contents($file->getPathname());
			}
		}
	}

	public function testAudiencesAreKnown(): void
	{
		$senders = 0;
		$unknown = [];

		foreach ($this->sourceFiles() as $path => $code)
		{
			preg_match_all("/->set\(\s*'audience'\s*,\s*([^)]*)\)/", $code, $matches);

			foreach ($matches[1] as $value)
			{
				$senders++;
				$value = trim($value);

				if (!in_array(trim($value, "'\""), self::AUDIENCES, true) || $value[0] !== "'")
				{
					$unknown[] = $path . ': ' . $value;
				}
			}
		}

		$this->assertGreaterThan(15, $senders, 'The scan must find the senders');
		$this->assertSame([], $unknown);
	}

	public function testNoMailDataCarriesTheOldPermissionsList(): void
	{
		$offenders = [];

		foreach ($this->sourceFiles() as $path => $code)
		{
			// The resolver and the policy are the only ones which may mention the legacy key (in comments).
			if (preg_match("/->set\(\s*'permissions'|'permissions'\s*=>\s*\[\s*'panopticon\./", $code))
			{
				$offenders[] = $path;
			}
		}

		$this->assertSame([], $offenders);
	}
}
