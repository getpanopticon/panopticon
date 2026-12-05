<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Task\UptimeMonitor;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;

/**
 * Tests for the search string check of the uptime monitor.
 *
 * The check used to call `preg_replace()` with a pattern that had no delimiters. PHP returned NULL, so
 * a site with a search string configured was always reported as down.
 */
class UptimeMonitorTest extends AbstractUnitTestCase
{
	public function testFindsSearchStringPresentInThePage(): void
	{
		$html = '<html><body><h1>Welcome</h1><p>All systems operational</p></body></html>';

		$this->assertTrue(UptimeMonitor::bodyContainsString($html, 'All systems operational'));
	}

	public function testDoesNotFindSearchStringAbsentFromThePage(): void
	{
		$html = '<html><body><h1>Welcome</h1></body></html>';

		$this->assertFalse(UptimeMonitor::bodyContainsString($html, 'All systems operational'));
	}

	public function testSearchIsCaseInsensitive(): void
	{
		$this->assertTrue(UptimeMonitor::bodyContainsString('<p>Hello World</p>', 'hello world'));
	}

	public function testWordsSeparatedOnlyByALineBreakStayApart(): void
	{
		$html = "<p>Hello\nWorld</p>";

		$this->assertTrue(UptimeMonitor::bodyContainsString($html, 'Hello World'));
		$this->assertFalse(UptimeMonitor::bodyContainsString($html, 'HelloWorld'));
	}

	public function testRunsOfWhitespaceCollapseToASingleSpace(): void
	{
		$html = "<p>Hello \t \r\n  World</p>";

		$this->assertTrue(UptimeMonitor::bodyContainsString($html, 'Hello World'));
	}

	public function testTagsAreIgnoredAndEntitiesAreDecoded(): void
	{
		$html = '<p>Caf&eacute; <b>Open</b> &amp; Ready</p>';

		$this->assertTrue(UptimeMonitor::bodyContainsString($html, 'Café Open & Ready'));
	}
}
