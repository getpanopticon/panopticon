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
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Model\Reports;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\View\Reports\Raw;
use Awf\Application\ApplicationServiceProvider;

/**
 * The printable report page (`view=reports&format=raw&site_id=N`) only shows sites the user can view.
 */
class RawAccessTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	protected function setUp(): void
	{
		parent::setUp();

		// The API tests leave a stub application in the shared container. Rendering needs the real one.
		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}
	}

	private function namedSite(string $name, array $groupIds): \Akeeba\Panopticon\Model\Site
	{
		$site = $this->makeAccessSite(null, $groupIds);
		$db   = $this->container->db;

		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName('#__sites'))
				->set($db->quoteName('name') . ' = ' . $db->quote($name))
				->where($db->quoteName('id') . ' = ' . (int) $site->getId())
		)->execute();

		return $this->container->mvcFactory->makeTempModel('Site')->findOrFail((int) $site->getId());
	}

	/**
	 * Run the raw view's onBeforeMain() for a site ID, the way the Reports controller does.
	 *
	 * @return  string  The HTML the wrapper has produced so far
	 */
	private function renderRaw(mixed $siteId): string
	{
		$model = new Reports($this->container);
		$model->setIgnoreRequest(true);
		$model->setState('site_id', $siteId);

		$view = new Raw($this->container);
		$view->setDefaultModel($model);

		// AWF's View creates this as a dynamic property in display(); onBeforeMain() only works when it is a string
		$view->viewOutput = '';

		(new \ReflectionMethod($view, 'onBeforeMain'))->invoke($view);

		return (string) $view->viewOutput;
	}

	public function testViewerOfOneSiteCannotPrintAnotherSite(): void
	{
		$group  = $this->makeGroup(SiteRole::VIEWER);
		$mine   = $this->namedSite('Mine Site', [$group]);
		$theirs = $this->namedSite('SecretOtherSiteName', []);
		$user   = $this->makeAccessUser('plain', [$group]);
		$this->accessLoginAs((int) $user->getId());

		$output = '';

		try
		{
			$output = $this->renderRaw((int) $theirs->getId());
			$this->fail('The raw view did not refuse a site the user cannot view');
		}
		catch (AccessDenied)
		{
			$this->assertStringNotContainsString('SecretOtherSiteName', $output);
		}
	}

	public function testViewerCanPrintTheirOwnSite(): void
	{
		$group = $this->makeGroup(SiteRole::VIEWER);
		$mine  = $this->namedSite('Mine Site', [$group]);
		$user  = $this->makeAccessUser('plain', [$group]);
		$this->accessLoginAs((int) $user->getId());

		$this->assertStringContainsString('<title>Mine Site</title>', $this->renderRaw((int) $mine->getId()));
	}

	public function testSuperuserCanPrintAnySite(): void
	{
		$site = $this->namedSite('Any Site', []);
		$this->accessLoginAs((int) $this->makeAccessUser('super')->getId());

		$this->assertStringContainsString('<title>Any Site</title>', $this->renderRaw((int) $site->getId()));
	}

	public function testMissingOrUnknownSiteIsRefused(): void
	{
		$this->accessLoginAs((int) $this->makeAccessUser('super')->getId());

		foreach ([null, 0, '', 999999] as $siteId)
		{
			try
			{
				$this->renderRaw($siteId);
				$this->fail('The raw view accepted site ID ' . var_export($siteId, true));
			}
			catch (AccessDenied)
			{
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testSiteNameIsEscapedInTheTitle(): void
	{
		$site = $this->namedSite('</title><script>alert(1)</script>', []);
		$this->accessLoginAs((int) $this->makeAccessUser('super')->getId());

		$output = $this->renderRaw((int) $site->getId());

		$this->assertStringNotContainsString('<script>', $output);
		$this->assertStringContainsString(
			'<title>&lt;/title&gt;&lt;script&gt;alert(1)&lt;/script&gt;</title>', $output
		);
	}

	public function testUserNameAndUsernameAreEscapedInTheReportsList(): void
	{
		$site = $this->namedSite('Site', []);
		$user = $this->makeAccessUser('super');
		$db   = $this->container->db;

		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName('#__users'))
				->set($db->quoteName('name') . ' = ' . $db->quote('<img src=x onerror=alert(1)>'))
				->set($db->quoteName('username') . ' = ' . $db->quote('<svg onload=alert(2)>'))
				->where($db->quoteName('id') . ' = ' . (int) $user->getId())
		)->execute();

		$report = \Akeeba\Panopticon\Model\Reports::fromBackup((int) $site->getId(), 1, true);
		$report->created_by = (int) $user->getId();
		$report->save();

		$this->accessLoginAs((int) $user->getId());

		$model = new Reports($this->container);
		$model->setIgnoreRequest(true);
		$model->setState('site_id', (int) $site->getId());

		$view = new \Akeeba\Panopticon\View\Reports\Html($this->container);
		$view->setDefaultModel($model);
		(new \ReflectionMethod($view, 'onBeforeMain'))->invoke($view);

		$html = (string) $view->loadAnyTemplate('Reports/default');

		$this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
		$this->assertStringNotContainsString('<img src=x', $html);
		$this->assertStringNotContainsString('<svg onload', $html);
	}
}
