<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Captive;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Library\MultiFactorAuth\DataShape\MethodDescriptor;
use Akeeba\Panopticon\Model\Captive;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\View\Captive\Html;
use Awf\Application\ApplicationServiceProvider;

/**
 * The MFA method selection page escapes the title of the user's MFA methods.
 */
class SelectEscapingTest extends AbstractControllerIntegrationTestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		// The API tests leave a stub application in the shared container. Rendering the templates needs the real one.
		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}
	}

	public function testMethodTitleIsEscaped(): void
	{
		$view = new Html($this->container);
		$model = new Captive($this->container);
		$view->setDefaultModel($model);

		$record         = new \stdClass();
		$record->id     = 7;
		$record->method = 'totp';
		$record->title  = '<img src=x onerror=alert(1)>';

		$view->records            = [$record];
		$view->allowEntryBatching = false;
		$view->mfaMethods         = [
			'totp' => new MethodDescriptor(
				[
					'name'               => 'totp',
					'display'            => 'Authenticator app',
					'image'              => 'media/mfa/images/totp.svg',
					'allowEntryBatching' => false,
				]
			),
		];

		$html = (string) $view->loadAnyTemplate('Captive/select');

		$this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
		$this->assertStringNotContainsString('<img src=x', $html);
	}
}
