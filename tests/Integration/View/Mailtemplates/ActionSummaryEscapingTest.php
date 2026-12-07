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
use Akeeba\Panopticon\Model\Reports;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\View\Mailtemplates\Html as MailtemplatesHtml;
use Awf\Application\ApplicationServiceProvider;
use DateTime;

/**
 * The Action Summary email escapes what users can store in their own account.
 */
class ActionSummaryEscapingTest extends AbstractControllerIntegrationTestCase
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

	public function testActingUsersUsernameIsEscaped(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$db   = $this->container->db;

		// Web forms strip tags from usernames; the CLI and the database do not.
		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName('#__users'))
				->set($db->quoteName('username') . ' = ' . $db->quote('<svg onload=alert(2)>'))
				->where($db->quoteName('id') . ' = ' . (int) $user->getId())
		)->execute();

		$this->loginAs((int) $user->getId());

		$siteId = (int) $this->createSite(['config' => json_encode(['cmsType' => 'joomla'])])->getId();
		$report = Reports::fromExtensionUpdateFound($siteId, 'com_foo', 'Foo', '1.0.0', '1.0.1');
		$report->created_by = (int) $user->getId();
		$report->save();

		/** @var Reports $reloaded */
		$reloaded = $this->container->mvcFactory->makeTempModel('Reports');
		$reloaded->findOrFail($report->getId());

		$view = new MailtemplatesHtml($this->container);
		$html = (string) $view->loadAnyTemplate(
			'Mailtemplates/mail_action_summary',
			[
				'site'    => $this->container->mvcFactory->makeTempModel('Sites')->findOrFail($siteId),
				'records' => [$reloaded],
				'start'   => new DateTime('2026-01-01'),
				'end'     => new DateTime('2026-01-31'),
			]
		);

		$this->assertStringContainsString('&lt;svg onload=alert(2)&gt;', $html);
		$this->assertStringNotContainsString('<svg onload', $html);
	}
}
