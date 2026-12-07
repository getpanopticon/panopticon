<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\View\Sites\Html;

/**
 * Publishing and unpublishing a site needs Administration on it, also through the edit form.
 */
class SitePublishingTest extends AbstractControllerIntegrationTestCase
{
	public static function enabledProvider(): array
	{
		return ['published' => [1], 'unpublished' => [0]];
	}

	/**
	 * Both with the field missing (a disabled checkbox is not submitted) and with it flipped.
	 *
	 * @dataProvider enabledProvider
	 */
	public function testOwnersCannotChangeItInTheForm(int $enabled): void
	{
		$owner  = (int) $this->createUser(['parameters' => ['acl.panopticon.editown' => 1]])->getId();
		$siteId = $this->site($owner, $enabled);

		$this->loginAs($owner);

		foreach ([[], $enabled ? ['enabled' => '0'] : ['enabled' => '1']] as $input)
		{
			$this->saveForm($siteId, $input);

			$this->assertSame($enabled, (int) $this->load($siteId)->enabled);
		}
	}

	public function testAdministratorsCanUnpublishInTheForm(): void
	{
		$admin  = (int) $this->createUser(
			['parameters' => ['acl.panopticon.admin' => 1, 'acl.panopticon.view' => 1]]
		)->getId();
		$siteId = $this->site($admin, 1);

		$this->loginAs($admin);
		$this->saveForm($siteId, []);

		$this->assertSame(0, (int) $this->load($siteId)->enabled);
	}

	public function testTheSwitchIsDisabledWithoutAdministration(): void
	{
		$owner  = (int) $this->createUser(['parameters' => ['acl.panopticon.editown' => 1]])->getId();
		$admin  = (int) $this->createUser(['parameters' => ['acl.panopticon.admin' => 1]])->getId();
		$siteId = $this->site($owner, 1);

		foreach ([[$owner, true], [$admin, false]] as [$userId, $disabled])
		{
			$this->loginAs($userId);

			$view = new Html($this->container);
			(new \ReflectionProperty($view, 'item'))->setValue($view, $this->load($siteId));

			set_error_handler(fn() => true, E_WARNING | E_NOTICE | E_DEPRECATED);

			try
			{
				$html = $view->loadAnyTemplate('Sites/form_properties');
			}
			finally
			{
				restore_error_handler();
			}

			$this->assertSame(1, preg_match('/<input[^>]*name="enabled"[^>]*>/s', $html, $matches));
			$this->assertSame($disabled, str_contains($matches[0], 'disabled'));
		}
	}

	private function site(int $ownerId, int $enabled): int
	{
		return (int) $this->createSite(
			[
				'created_by' => $ownerId,
				'enabled'    => $enabled,
				'url'        => 'https://pub-' . bin2hex(random_bytes(3)) . '.example/api',
				'config'     => json_encode(['config' => ['apiKey' => 'abc123']]),
			]
		)->getId();
	}

	/**
	 * Submit the site edit form without changing the connection, and make sure it was saved.
	 */
	private function saveForm(int $siteId, array $input): void
	{
		$name = 'Saved ' . bin2hex(random_bytes(3));

		$this->dispatch(
			Sites::class, 'save',
			$input + [
				'view'     => 'sites',
				'id'       => $siteId,
				'name'     => $name,
				'url'      => $this->load($siteId)->url,
				'apiToken' => 'abc123',
			]
		);

		$this->assertSame($name, $this->load($siteId)->name, 'The form was not saved');
	}

	private function load(int $siteId): object
	{
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->findOrFail($siteId);

		return $site;
	}
}
