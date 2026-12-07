<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Task;

use Akeeba\Panopticon\Container;
use Akeeba\Panopticon\Exception\InvalidTaskType;
use DirectoryIterator;
use DomainException;
use RuntimeException;
use Throwable;

defined('AKEEBA') || die;

class Registry
{
	private bool $isPopulated = false;

	public function __construct(
		private readonly Container $container,
		private array $registry = [],
		private readonly bool $autoPopulate = true
	) {}

	public function add(string $type, CallbackInterface $callback): void
	{
		if (empty($type))
		{
			throw new DomainException('Adding task types to the Task Registry requires a non-empty task type', 500);
		}

		// Load the built-in tasks first, so that this one is added to them (or replaces one of them)
		$this->populateOnce();

		$this->registry[strtolower($type)] = $callback;
	}

	public function remove(string $type): void
	{
		$this->populateOnce();

		if (empty($type) || !isset($this->registry[strtolower($type)]))
		{
			return;
		}

		unset($this->registry[strtolower($type)]);
	}

	public function has(string $type): bool
	{
		$this->populateOnce();

		return !empty($type) && isset($this->registry[strtolower($type)]);
	}

	public function get(string $type): CallbackInterface
	{
		$this->populateOnce();

		if (empty($type) || !isset($this->registry[strtolower($type)]))
		{
			throw new InvalidTaskType($type);
		}

		return $this->registry[strtolower($type)];
	}

	public function addFromClassname(string $classname): void
	{
		if (empty($classname))
		{
			throw new DomainException(
				'Adding task types to the Task Registry by class name requires a non-empty class name', 500
			);
		}

		if (!class_exists($classname))
		{
			throw new DomainException(
				sprintf('Cannot add non-existent class ‘%s’ to the Task Registry.', $classname),
				500
			);
		}

		try
		{
			$o = new $classname($this->container);
		}
		catch (Throwable $e)
		{
			throw new RuntimeException(
				sprintf('Error instantiating class ‘%s’: #%d -- %s', $classname, $e->getCode(), $e->getMessage()),
				500,
				$e
			);
		}

		if (!$o instanceof CallbackInterface)
		{
			throw new DomainException(
				sprintf('Class ‘%s’ does not implement %s.', $classname, CallbackInterface::class),
				500
			);
		}

		$this->add($o->getTaskType(), $o);
	}

	public function getIterator(): \Iterator
	{
		$this->populateOnce();

		foreach ($this->registry as $k => $v)
		{
			yield $k => $v;
		}
	}

	/**
	 * Load the built-in tasks, unless that has already happened or was not asked for.
	 */
	private function populateOnce(): void
	{
		if (!$this->autoPopulate || $this->isPopulated)
		{
			return;
		}

		// Set before populating: populate() calls add(), which calls this method
		$this->isPopulated = true;

		// Tasks passed to the constructor win over the built-in ones
		$preset = $this->registry;

		$this->populate();

		$this->registry = array_merge($this->registry, $preset);
	}

	private function populate(): void
	{
		foreach (
			[
				APATH_USER_CODE . '/Task',
				APATH_ROOT . '/src/Task',
			] as $directory
		)
		{
			if (!@is_dir($directory) || !is_readable($directory))
			{
				continue;
			}

			$di = new DirectoryIterator($directory);

			foreach ($di as $file)
			{
				if (!$file->isFile() || $file->getExtension() != 'php')
				{
					continue;
				}

				$className = '\\Akeeba\\Panopticon\\Task\\' . $file->getBasename('.php');

				if (!class_exists($className))
				{
					continue;
				}

				$this->addFromClassname($className);
			}
		}
	}
}