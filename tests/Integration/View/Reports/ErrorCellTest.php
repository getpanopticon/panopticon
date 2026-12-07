<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Reports;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\View\Reports\Html;
use Awf\Application\ApplicationServiceProvider;

/**
 * A report's exception shows its message to everyone who can see the report, but the file, line and stack trace
 * (server paths, call arguments) only to Superusers.
 */
class ErrorCellTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	private const CONTEXT = [
		'exception' => [
			'type'    => 'RuntimeException',
			'code'    => 42,
			'message' => 'The backup failed badly',
			'file'    => '/var/www/secret-path/src/Task/Backup.php',
			'line'    => 1234,
			'trace'   => "#0 /var/www/secret-path/vendor/foo/Bar.php(77): Foo->baz('hunter2')\n#1 {main}",
		],
	];

	protected function setUp(): void
	{
		parent::setUp();

		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}
	}

	private function render(): string
	{
		$view = new Html($this->container);

		return (string) $view->loadAnyTemplate('Reports/error_cell', ['context' => self::CONTEXT]);
	}

	public function testViewerSeesOnlyTheMessage(): void
	{
		$group = $this->makeGroup(SiteRole::VIEWER);
		$this->accessLoginAs((int) $this->makeAccessUser('plain', [$group])->getId());

		$html = $this->render();

		$this->assertStringContainsString('The backup failed badly', $html);
		$this->assertStringNotContainsString('secret-path', $html);
		$this->assertStringNotContainsString('1234', $html);
		$this->assertStringNotContainsString('hunter2', $html);
		$this->assertStringNotContainsString('{main}', $html);
	}

	public function testManagerSeesOnlyTheMessage(): void
	{
		$group = $this->makeGroup(SiteRole::MANAGER);
		$this->accessLoginAs((int) $this->makeAccessUser('plain', [$group])->getId());

		$html = $this->render();

		$this->assertStringContainsString('The backup failed badly', $html);
		$this->assertStringNotContainsString('secret-path', $html);
		$this->assertStringNotContainsString('hunter2', $html);
	}

	public function testSuperuserSeesEverything(): void
	{
		$this->accessLoginAs((int) $this->makeAccessUser('super')->getId());

		$html = $this->render();

		$this->assertStringContainsString('The backup failed badly', $html);
		$this->assertStringContainsString('/var/www/secret-path/src/Task/Backup.php', $html);
		$this->assertStringContainsString('1234', $html);
		$this->assertStringContainsString('hunter2', $html);
	}
}
