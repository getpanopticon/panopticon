<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Task\Trait\SiteNotificationEmailTrait;
use Awf\Registry\Registry;
use PHPUnit\Framework\TestCase;

class SiteNotificationEmailTraitTest extends TestCase
{
	public function testNoCcAddressesMeansAnEmptyList(): void
	{
		$this->assertSame([], $this->parse(null));
		$this->assertSame([], $this->parse(''));
		$this->assertSame([], $this->parse(' , '));
	}

	public function testBlankEntriesAreRemoved(): void
	{
		$this->assertSame(
			[['a@example.test', ''], ['b@example.test', '']],
			$this->parse('a@example.test, ,b@example.test,')
		);
	}

	public function testNameAndAddressFormatKeepsTheWholeAddress(): void
	{
		$this->assertSame(
			[['john@example.com', 'John Doe'], ['foo@example.com', 'Mr. Foo Bar'], ['b@example.test', '']],
			$this->parse('John Doe <john@example.com>, Mr. Foo Bar <foo@example.com> ,<b@example.test>')
		);
	}

	public function testMissingClosingBracketKeepsTheWholeAddress(): void
	{
		$this->assertSame([['john@example.com', 'John Doe']], $this->parse('John Doe <john@example.com'));
	}

	public function testNameWithoutAnAddressIsRemoved(): void
	{
		$this->assertSame([], $this->parse('John Doe <>'));
	}

	/**
	 * Site::getConfig(), which the Update Summary passes along, returns a Registry.
	 */
	public function testCcIsReadFromARegistry(): void
	{
		$config = new Registry(['config' => ['core_update' => ['email' => ['cc' => 'a@example.test']]]]);

		$this->assertSame([['a@example.test', '']], $this->parser()->parse($config));
	}

	private function parse(?string $cc): array
	{
		return $this->parser()->parse(
			(object) ['config' => (object) ['core_update' => (object) ['email' => (object) ['cc' => $cc]]]]
		);
	}

	private function parser(): object
	{
		return new class {
			use SiteNotificationEmailTrait;

			public function parse(?object $config): array
			{
				return $this->getSiteNotificationEmails($config);
			}
		};
	}
}
