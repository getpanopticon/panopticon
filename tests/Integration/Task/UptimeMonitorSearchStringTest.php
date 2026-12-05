<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

/**
 * The uptime monitor's search string check (gh-1127).
 *
 * The whitespace-collapsing pattern had no delimiters, so preg_replace() returned NULL and a site with a search string
 * was always reported as down.
 *
 * @see  https://github.com/getpanopticon/panopticon/issues/1127
 */
class UptimeMonitorSearchStringTest extends AbstractUptimeMonitorTestCase
{
	public function testSiteWithTheSearchStringIsUp(): void
	{
		$siteId = $this->checkSite(
			$this->htmlResponse('<html><body><h1>Welcome</h1><p>Powered by Panopticon</p></body></html>'),
			'Powered by Panopticon'
		);

		$this->assertNull($this->downSince($siteId), 'A site whose page contains the search string must be up');
	}

	public function testSiteWithoutTheSearchStringIsDown(): void
	{
		$siteId = $this->checkSite(
			$this->htmlResponse('<html><body><h1>Database error</h1></body></html>'),
			'Powered by Panopticon',
			self::DOWN_SINCE
		);

		$this->assertNotNull(
			$this->downSince($siteId), 'A site whose page lacks the search string must be down'
		);
	}

	/**
	 * Words separated only by a line break must not be glued together.
	 */
	public function testSearchStringAcrossALineBreakIsFound(): void
	{
		$siteId = $this->checkSite(
			$this->htmlResponse("<html><body><p>Powered\nby\r\nPanopticon</p></body></html>"),
			'Powered by Panopticon'
		);

		$this->assertNull($this->downSince($siteId));
	}

	/**
	 * Runs of whitespace, in the page and in the search string, compare as a single space.
	 */
	public function testRunsOfWhitespaceCompareAsOneSpace(): void
	{
		$siteId = $this->checkSite(
			$this->htmlResponse("<html><body><p>Powered \t <b>by</b>\n\n   Panopticon</p></body></html>"),
			'Powered  by Panopticon'
		);

		$this->assertNull($this->downSince($siteId));
	}

	/**
	 * A non-breaking space, as an entity or as a character, compares as a plain space.
	 */
	#[\PHPUnit\Framework\Attributes\TestWith(['Powered&nbsp;by&nbsp;Panopticon'])]
	#[\PHPUnit\Framework\Attributes\TestWith(["Powered\u{00A0}by\u{00A0}Panopticon"])]
	public function testNonBreakingSpaceComparesAsASpace(string $text): void
	{
		$siteId = $this->checkSite(
			$this->htmlResponse('<html><body><p>' . $text . '</p></body></html>'),
			'Powered by Panopticon'
		);

		$this->assertNull($this->downSince($siteId));
	}

	/**
	 * A page which is not valid UTF-8 (here, ISO-8859-1) must still be searched, not reported as down.
	 */
	public function testPageWhichIsNotValidUtf8IsSearched(): void
	{
		$siteId = $this->checkSite(
			$this->htmlResponse("<html><body><p>Caf\xE9 \xE0 la carte</p><p>Powered by Panopticon</p></body></html>"),
			'Powered by Panopticon'
		);

		$this->assertNull($this->downSince($siteId));
	}
}
