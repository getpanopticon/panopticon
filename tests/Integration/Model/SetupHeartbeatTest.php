<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Model\Setup;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;

/**
 * Tests {@see Setup::getHeartbeat()}, which the setup wizard polls while the execution time test runs.
 *
 * @since 2.6.0
 */
class SetupHeartbeatTest extends AbstractIntegrationTestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->delete($db->quoteName('#__tasks'))
				->where($db->quoteName('type') . ' = ' . $db->quote('maxexec'))
		)->execute();
		$db->setQuery(
			$db->getQuery(true)
				->delete($db->quoteName('#__akeeba_common'))
				->where($db->quoteName('key') . ' LIKE ' . $db->quote('maxexec.%'))
		)->execute();
	}

	public function testMissingTaskIsReported(): void
	{
		$heartbeat = $this->getHeartbeat();

		$this->assertFalse($heartbeat->hasTask);
		$this->assertNull($heartbeat->error);
	}

	public function testWaitingTaskHasNotStartedAndRaisesNoWarning(): void
	{
		$this->model()->reRegisterMaxExecTask();

		$heartbeat = $this->getHeartbeat();

		$this->assertTrue($heartbeat->hasTask);
		$this->assertFalse($heartbeat->started);
		$this->assertFalse($heartbeat->finished);
		$this->assertSame(0, $heartbeat->elapsed);
	}

	public function testRunningTaskReportsElapsedTime(): void
	{
		$this->model()->reRegisterMaxExecTask();
		$this->setMarker('maxexec.lasttick', '25');

		$heartbeat = $this->getHeartbeat();

		$this->assertTrue($heartbeat->hasTask);
		$this->assertTrue($heartbeat->started);
		$this->assertFalse($heartbeat->finished);
		$this->assertSame(25, $heartbeat->elapsed);
	}

	/**
	 * The runner deletes the run-once task when it finishes. The wizard checks hasTask first, so it must stay true, or
	 * a successful test would end in the "task has not been installed" error.
	 */
	public function testFinishedAndDeletedTaskIsNotReportedAsMissing(): void
	{
		$this->setMarker('maxexec.lasttick', '59');
		$this->setMarker('maxexec.done', '1');

		$heartbeat = $this->getHeartbeat();

		$this->assertTrue($heartbeat->hasTask);
		$this->assertTrue($heartbeat->finished);
		$this->assertSame(59, $heartbeat->elapsed);
	}

	private function model(): Setup
	{
		/** @var Setup $model */
		$model = $this->container->mvcFactory->makeTempModel('Setup');

		return $model;
	}

	/**
	 * Get the heartbeat, failing on any PHP warning it raises.
	 */
	private function getHeartbeat(): object
	{
		$warnings = [];

		set_error_handler(
			function (int $errno, string $message) use (&$warnings): bool {
				$warnings[] = $message;

				return true;
			},
			E_WARNING | E_NOTICE
		);

		try
		{
			$heartbeat = $this->model()->getHeartbeat();
		}
		finally
		{
			restore_error_handler();
		}

		$this->assertSame([], $warnings);

		return $heartbeat;
	}

	private function setMarker(string $key, string $value): void
	{
		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->replace($db->quoteName('#__akeeba_common'))
				->values($db->quote($key) . ',' . $db->quote($value))
		)->execute();
	}
}
