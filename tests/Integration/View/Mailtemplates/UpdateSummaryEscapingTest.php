<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Mailtemplates;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\View\Mailtemplates\Html as MailtemplatesHtml;
use Awf\Application\ApplicationServiceProvider;

/**
 * The Scheduled Update Summary email prints version numbers and extension IDs which the monitored site reports. A
 * compromised site must not be able to inject HTML into the email.
 */
class UpdateSummaryEscapingTest extends AbstractControllerIntegrationTestCase
{
	private const EVIL = '5.0.0<a href="https://evil.example">x</a>';

	protected function setUp(): void
	{
		parent::setUp();

		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}
	}

	private function render(array $siteConfig, ?object $coreUpdates, array $extensionUpdates): string
	{
		$site = $this->createSite(['config' => json_encode($siteConfig)]);
		$site = $this->container->mvcFactory->makeTempModel('Sites')->findOrFail((int) $site->getId());
		$view = new MailtemplatesHtml($this->container);

		return (string) $view->loadAnyTemplate(
			'Mailtemplates/mail_scheduled_update_summary',
			[
				'site'                   => $site,
				'reportCoreUpdates'      => true,
				'coreUpdates'            => $coreUpdates,
				'reportExtensionUpdates' => true,
				'extensionUpdates'       => $extensionUpdates,
			]
		);
	}

	public function testCoreVersionsAreEscaped(): void
	{
		$html = $this->render(
			['cmsType' => 'joomla'],
			(object) ['current' => self::EVIL, 'latest' => '6.' . self::EVIL],
			[]
		);

		$this->assertStringContainsString('5.0.0&lt;a href=&quot;https://evil.example&quot;&gt;x&lt;/a&gt;', $html);
		$this->assertStringNotContainsString('<a href="https://evil.example">', $html);
	}

	public function testCurrentVersionWithoutUpdatesIsEscaped(): void
	{
		$html = $this->render(
			['cmsType' => 'joomla', 'core' => ['current' => ['version' => self::EVIL]]],
			null,
			[]
		);

		$this->assertStringContainsString('&lt;a href=&quot;https://evil.example&quot;&gt;', $html);
		$this->assertStringNotContainsString('<a href="https://evil.example">', $html);
	}

	public function testExtensionIdIsEscaped(): void
	{
		$html = $this->render(
			['cmsType' => 'joomla'],
			null,
			[['id' => '12<b>3</b>', 'name' => 'Foo', 'author' => '', 'current' => '1.0.0', 'new' => '1.0.1']]
		);

		$this->assertStringContainsString('#12&lt;b&gt;3&lt;/b&gt;', $html);
		$this->assertStringNotContainsString('<b>3</b>', $html);
	}
}
