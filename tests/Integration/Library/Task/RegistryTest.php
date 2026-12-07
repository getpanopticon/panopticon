<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Task\CallbackInterface;
use Akeeba\Panopticon\Library\Task\Registry;
use Akeeba\Panopticon\Task\SendMail;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Awf\Registry\Registry as AwfRegistry;
use Psr\Log\LoggerInterface;

/**
 * Plugins and user_code register their tasks before anything looks one up. That must not hide the built-in tasks.
 */
class RegistryTest extends AbstractIntegrationTestCase
{
	public function testAddingATaskFirstKeepsTheBuiltInTasks(): void
	{
		$registry = new Registry($this->container);
		$custom   = $this->makeCallback('custom');

		$registry->add('custom', $custom);

		$this->assertTrue($registry->has('sendmail'));
		$this->assertInstanceOf(SendMail::class, $registry->get('sendmail'));
		$this->assertSame($custom, $registry->get('custom'));
		$this->assertContains('sendmail', array_keys(iterator_to_array($registry->getIterator())));
	}

	public function testATaskAddedFirstStillReplacesTheBuiltInOne(): void
	{
		$registry = new Registry($this->container);
		$custom   = $this->makeCallback('sendmail');

		$registry->add('SendMail', $custom);

		$this->assertTrue($registry->has('logrotate'));
		$this->assertSame($custom, $registry->get('sendmail'));
	}

	public function testRemovedTasksDoNotComeBack(): void
	{
		$registry = new Registry($this->container);

		foreach (array_keys(iterator_to_array($registry->getIterator())) as $type)
		{
			$registry->remove($type);
		}

		$this->assertFalse($registry->has('sendmail'));
	}

	public function testWithoutAutoPopulationOnlyAddedTasksExist(): void
	{
		$registry = new Registry(container: $this->container, autoPopulate: false);

		$registry->add('custom', $this->makeCallback('custom'));

		$this->assertTrue($registry->has('custom'));
		$this->assertFalse($registry->has('sendmail'));
	}

	private function makeCallback(string $type): CallbackInterface
	{
		return new class($type) implements CallbackInterface {
			public function __construct(private readonly string $type) {}

			public function __invoke(object $task, AwfRegistry $storage): int
			{
				return 0;
			}

			public function setLogger(LoggerInterface $logger): void {}

			public function getTaskType(): string
			{
				return $this->type;
			}

			public function getDescription(): string
			{
				return 'Test task';
			}
		};
	}
}
