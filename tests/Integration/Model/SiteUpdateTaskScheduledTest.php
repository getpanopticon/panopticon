<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Task\Status;
use Akeeba\Panopticon\Model\Task;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * An update which is due, but which no CRON run has picked up yet, is still scheduled.
 *
 * The mysqli driver returns last_exit_code as a string, so a strict comparison with the INITIAL_SCHEDULE value never
 * matched and every overdue task was reported as not scheduled.
 */
class SiteUpdateTaskScheduledTest extends AbstractControllerIntegrationTestCase
{
	#[TestWith(['joomla', 'joomlaupdate', 'isJoomlaUpdateTaskScheduled'])]
	#[TestWith(['joomla', 'extensionsupdate', 'isExtensionsUpdateTaskScheduled'])]
	#[TestWith(['wordpress', 'wordpressupdate', 'isWordPressUpdateTaskScheduled'])]
	#[TestWith(['wordpress', 'pluginsupdate', 'isPluginsUpdateTaskScheduled'])]
	public function testOverdueUpdateNotYetStartedIsScheduled(string $cmsType, string $taskType, string $method): void
	{
		$site = $this->createSite(['config' => json_encode(['cmsType' => $cmsType])]);
		$this->makeOverdueTask((int) $site->getId(), $taskType, Status::INITIAL_SCHEDULE);

		$this->assertTrue($site->$method());
	}

	public function testFinishedUpdateIsNotScheduled(): void
	{
		$site = $this->createSite();
		$this->makeOverdueTask((int) $site->getId(), 'joomlaupdate', Status::OK);

		$this->assertFalse($site->isJoomlaUpdateTaskScheduled());
	}

	private function makeOverdueTask(int $siteId, string $type, Status $status): void
	{
		/** @var Task $task */
		$task = $this->container->mvcFactory->makeTempModel('Task');
		$task->setState('disable_next_execution_recalculation', true);
		$task->save(
			[
				'site_id'         => $siteId,
				'type'            => $type,
				'params'          => '{}',
				'storage'         => '{}',
				'cron_expression' => '@daily',
				'enabled'         => 1,
				'last_exit_code'  => $status->value,
				'next_execution'  => $this->container->dateFactory('now -1 minute', 'UTC')->toSql(),
			]
		);
	}
}
