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

/**
 * Every route which updates the database schema must run the data migrations which follow it, through the one shared
 * method, so that an upgrade never skips the conversion of users and groups.
 *
 * @since __DEPLOY_VERSION__
 */
class PostSchemaMigrationsTest extends AbstractUnitTestCase
{
	public function testEverySchemaUpdateRouteRunsThePostSchemaMigrations(): void
	{
		$root = dirname(__DIR__, 3);

		foreach (['src/Model/Setup.php', 'src/CliCommand/DatabaseUpdate.php', 'tests/bootstrap.php'] as $file)
		{
			$source = file_get_contents($root . '/' . $file);

			$this->assertMatchesRegularExpression(
				'/updateSchema\(\);.*?runPostSchemaMigrations\(/s',
				$source,
				$file . ' must call runPostSchemaMigrations() after updateSchema()'
			);
		}
	}

	public function testThePostSchemaMethodRunsThePermissionsMigration(): void
	{
		$source = file_get_contents(dirname(__DIR__, 3) . '/src/Model/Setup.php');

		$this->assertMatchesRegularExpression(
			'/function runPostSchemaMigrations\(.*?LegacyPermissionsMigration\(.*?->migrate\(\)/s',
			$source
		);
	}
}
