<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Task\Status;
use Akeeba\Panopticon\Model\Task;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;

/**
 * The maxexec task must not repeat the execution time test when its previous run was cut short (gh-1134).
 *
 * The test seeds the tick marker a killed run would have left behind. Running the execution time test again overwrites
 * it and adds the "done" marker. The test environment's configuration is read-only, so a run which does happen stops
 * at its first tick instead of taking minutes.
 *
 * The execution time test locks tables, which commits, so everything created here is deleted in tearDown().
 *
 * @since 2.6.0
 */
class MaxExecPreviousRunTest extends AbstractIntegrationTestCase
{
	private const SEEDED_TICK = '42';

	private mixed $originalMaxExecution = null;

	protected function setUp(): void
	{
		parent::setUp();

		$this->originalMaxExecution = $this->container->appConfig->get('max_execution');
		$this->container->appConfig->set('cron_stuck_threshold', 3);

		$db = $this->container->db;
		$db->setQuery($db->getQuery(true)->delete($db->quoteName('#__tasks')))->execute();

		$this->deleteMarkers();

		$db->setQuery(
			$db->getQuery(true)
				->replace($db->quoteName('#__akeeba_common'))
				->values($db->quote('maxexec.lasttick') . ',' . $db->quote(self::SEEDED_TICK))
		)->execute();
	}

	protected function tearDown(): void
	{
		$this->container->appConfig->set('max_execution', $this->originalMaxExecution);

		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->delete($db->quoteName('#__tasks'))
				->where($db->quoteName('type') . ' = ' . $db->quote('maxexec'))
		)->execute();

		$this->deleteMarkers();

		parent::tearDown();
	}

	/**
	 * A killed process leaves the task RUNNING; the stuck task cleanup then restores it to WILL_RESUME.
	 */
	public function testKilledRunIsNotRepeated(): void
	{
		$longAgo = $this->container->dateFactory('now - 1 hour', 'UTC')->toSql();
		$task    = $this->makeTask(Status::RUNNING, $longAgo);

		$this->assertTrue((new Task($this->container))->runNextTask());

		$this->assertSame(['maxexec.lasttick' => self::SEEDED_TICK], $this->getMarkers());
		$this->assertTaskDeleted($task);
	}

	/**
	 * A PHP time limit (web CRON) is trapped on shutdown, which records TIMEOUT.
	 */
	public function testTimedOutRunIsNotRepeated(): void
	{
		$task = $this->makeTask(Status::TIMEOUT);

		$this->assertTrue((new Task($this->container))->runNextTask());

		$this->assertSame(['maxexec.lasttick' => self::SEEDED_TICK], $this->getMarkers());
		$this->assertTaskDeleted($task);
	}

	public function testFirstRunPerformsTheExecutionTimeTest(): void
	{
		$task = $this->makeTask(Status::INITIAL_SCHEDULE);

		$this->assertTrue((new Task($this->container))->runNextTask());

		$this->assertEquals(['maxexec.lasttick' => '0', 'maxexec.done' => '1'], $this->getMarkers());
		$this->assertTaskDeleted($task);
	}

	private function makeTask(Status $status, ?string $lastExecution = null): Task
	{
		$task = new Task($this->container);

		$task->setState('disable_next_execution_recalculation', true);
		$task->bind(
			[
				'site_id'         => null,
				'type'            => 'maxexec',
				'params'          => '{"run_once":"delete"}',
				'storage'         => '{}',
				'cron_expression' => '@daily',
				'enabled'         => 1,
				'last_exit_code'  => $status->value,
				'last_execution'  => $lastExecution,
				'last_run_end'    => null,
				'next_execution'  => $this->container->dateFactory('now - 1 minute', 'UTC')->toSql(),
				'times_executed'  => 0,
				'times_failed'    => 0,
				'locked'          => null,
				'priority'        => 1,
			]
		);
		$task->save();

		return $task;
	}

	private function assertTaskDeleted(Task $task): void
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select('COUNT(*)')
			->from($db->quoteName('#__tasks'))
			->where($db->quoteName('id') . ' = ' . (int) $task->getId());

		$this->assertSame(0, (int) $db->setQuery($query)->loadResult(), 'The run-once task must be deleted.');
	}

	private function getMarkers(): array
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select([$db->quoteName('key'), $db->quoteName('value')])
			->from($db->quoteName('#__akeeba_common'))
			->where($db->quoteName('key') . ' LIKE ' . $db->quote('maxexec.%'));

		return $db->setQuery($query)->loadAssocList('key', 'value') ?: [];
	}

	private function deleteMarkers(): void
	{
		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->delete($db->quoteName('#__akeeba_common'))
				->where($db->quoteName('key') . ' LIKE ' . $db->quote('maxexec.%'))
		)->execute();
	}
}
