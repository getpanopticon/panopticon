<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Enumerations\JoomlaUpdateRunState;
use Akeeba\Panopticon\Library\Enumerations\WordPressUpdateRunState;
use Akeeba\Panopticon\Library\Task\Status;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Model\Task;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;

/**
 * The state of a site whose automatic core update installed, but whose task then failed while still enabled.
 *
 * The mysqli driver returns last_exit_code as a string, so a strict comparison with the EXCEPTION value never matched
 * and the state was reported as invalid instead of failed.
 */
class SiteCoreRefreshStateTest extends AbstractControllerIntegrationTestCase
{
	public function testFailedJoomlaRefreshIsARefreshError(): void
	{
		$site = $this->makeUpdatedSiteWithFailedTask('joomla', 'joomlaupdate');

		$this->assertSame(JoomlaUpdateRunState::REFRESH_ERROR, $site->getJoomlaUpdateRunState());
	}

	public function testFailedWordPressRefreshIsAnError(): void
	{
		$site = $this->makeUpdatedSiteWithFailedTask('wordpress', 'wordpressupdate');

		$this->assertSame(WordPressUpdateRunState::ERROR, $site->getWordPressUpdateRunState());
	}

	private function makeUpdatedSiteWithFailedTask(string $cmsType, string $taskType): Site
	{
		$site = $this->createSite(
			[
				'config' => json_encode(
					[
						'cmsType' => $cmsType,
						'core'    => ['lastAutoUpdateVersion' => '6.0.0', 'current' => ['version' => '6.0.0']],
					]
				),
			]
		);

		/** @var Task $task */
		$task = $this->container->mvcFactory->makeTempModel('Task');
		$task->save(
			[
				'site_id'         => (int) $site->getId(),
				'type'            => $taskType,
				'params'          => '{}',
				'storage'         => '{}',
				'cron_expression' => '@daily',
				'enabled'         => 1,
				'last_exit_code'  => Status::EXCEPTION->value,
			]
		);

		return $site;
	}
}
