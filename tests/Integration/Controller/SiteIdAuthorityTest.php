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
use Akeeba\Panopticon\Exception\AccessDenied;

/**
 * A privilege on one site, held through its group, must never carry over to another site named in the same request.
 */
class SiteIdAuthorityTest extends AbstractControllerIntegrationTestCase
{
	private int $mine;

	private int $alsoMine;

	private int $theirs;

	protected function setUp(): void
	{
		parent::setUp();

		$group = $this->createGroup(['panopticon.admin', 'panopticon.view', 'panopticon.run']);
		$me    = $this->createUser(['parameters' => ['usergroups' => [$group]]]);
		$config = json_encode(['config' => ['groups' => [$group]]]);

		$this->mine     = (int) $this->createSite(['config' => $config])->getId();
		$this->alsoMine = (int) $this->createSite(['config' => $config])->getId();
		$this->theirs   = (int) $this->createSite()->getId();

		$this->loginAs((int) $me->getId());
	}

	public static function foreignSiteProvider(): array
	{
		return [
			'mine in id, theirs in cid'   => [fn(int $mine, int $theirs) => ['id' => $mine, 'cid' => [$theirs]]],
			'theirs first in cid'         => [fn(int $mine, int $theirs) => ['cid' => [$theirs, $mine]]],
			'theirs last in cid'          => [fn(int $mine, int $theirs) => ['cid' => [$mine, $theirs]]],
			'theirs in id, mine in cid'   => [fn(int $mine, int $theirs) => ['id' => $theirs, 'cid' => [$mine]]],
			'theirs disguised as a string' => [fn(int $mine, int $theirs) => ['id' => $mine, 'cid' => [$theirs . 'x']]],
		];
	}

	/**
	 * @dataProvider foreignSiteProvider
	 */
	public function testAnotherSiteCannotBeSmuggledIn(\Closure $input): void
	{
		foreach (['remove', 'publish', 'unpublish'] as $task)
		{
			try
			{
				$this->runSites($task, $input($this->mine, $this->theirs));
				$this->fail("Access must be denied: $task");
			}
			catch (AccessDenied)
			{
				$this->addToAssertionCount(1);
			}
		}

		$this->assertRowCount('#__sites', $this->theirs, 1);
		$this->assertRowCount('#__sites', $this->mine, 1);
	}

	public function testAdministratorCanRemoveTheSelectedSitesTheyAdminister(): void
	{
		$this->runSites(
			'remove', ['id' => $this->mine, 'cid' => [(string) $this->mine, (string) $this->alsoMine]]
		);

		$this->assertRowCount('#__sites', $this->mine, 0);
		$this->assertRowCount('#__sites', $this->alsoMine, 0);
		$this->assertRowCount('#__sites', $this->theirs, 1);
	}

	private function runSites(string $task, array $input): void
	{
		$this->dispatch(Sites::class, $task, $input + ['view' => 'sites']);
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
