<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Awf\Database\Installer;

/**
 * A database update only creates the "Users" group when there are no groups at all (gh-1130).
 */
class DefaultGroupSeedTest extends AbstractIntegrationTestCase
{
	public function testCreatesTheGroupWhenThereAreNoGroups(): void
	{
		$this->deleteAllGroups();

		$this->runGroupSeed();

		$this->assertSame(['Users'], $this->getGroupTitles());
	}

	public function testDoesNotCreateTheGroupWhenAnotherGroupExists(): void
	{
		$this->deleteAllGroups();

		$group = (object) ['title' => 'Renamed users', 'privileges' => '[]'];
		$this->container->db->insertObject('#__groups', $group);

		$this->runGroupSeed();

		$this->assertSame(['Renamed users'], $this->getGroupTitles());
	}

	private function deleteAllGroups(): void
	{
		$db = $this->container->db;
		$db->setQuery($db->getQuery(true)->delete($db->quoteName('#__groups')))->execute();
	}

	private function getGroupTitles(): array
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select($db->quoteName('title'))
			->from($db->quoteName('#__groups'));

		return $db->setQuery($query)->loadColumn() ?: [];
	}

	/**
	 * Run the schema installer on the group seeding action alone: the rest of the schema is DDL, which would commit.
	 */
	private function runGroupSeed(): void
	{
		$schema  = simplexml_load_file(APATH_ROOT . '/src/schema/mysql.xml');
		$actions = array_values(
			array_filter(
				$schema->xpath('/schema/sql/action[@table="#__groups"]'),
				fn(\SimpleXMLElement $action) => str_contains((string) $action->query, 'INSERT INTO `#__groups`')
			)
		);

		$this->assertCount(1, $actions);

		$file = tempnam(sys_get_temp_dir(), 'pnpschema');
		file_put_contents(
			$file,
			'<schema>' . $schema->meta->asXML() . '<sql>' . $actions[0]->asXML() . '</sql></schema>'
		);

		try
		{
			$installer = new Installer($this->container);
			$installer->setForcedFile($file);
			$installer->updateSchema();
		}
		finally
		{
			unlink($file);
		}
	}
}
