<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Controller\Api\V1\Site;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\AbstractApiHandler;
use Akeeba\Panopticon\Library\Enumerations\ApiScope;
use Akeeba\Panopticon\Library\SiteInfo\SiteSecretsFilter;

/**
 * API handler for GET /v1/site/:id — get full site details.
 *
 * Requires view access to the site (Superuser, a group of the site, or being its Self-serve owner).
 *
 * NOTE on the `config` field: those who may manage the site (Superusers, its Managers, its Self-serve owner) get the full site configuration Registry
 * verbatim — including download keys, basic-auth credentials and any other secrets stored against the site (master
 * plan decision #8). Everyone else only gets the parts listed in {@see SiteSecretsFilter}. Keep
 * assets/api/docs/sites.md in step with this.
 *
 * @since  1.4.0
 */
class Get extends AbstractApiHandler
{
	public function handle(): void
	{
		$this->requireScope(ApiScope::SitesRead);
		$id   = $this->input->getInt('id', 0);
		$site = $this->getReadableSite($id);

		$config  = $site->getConfig();
		$isAdmin = $this->container->userManager->getUser()->canManageSite($site);

		$toIso = function ($value): ?string
		{
			if (empty($value) || $value === '0000-00-00 00:00:00')
			{
				return null;
			}

			if ($value instanceof \Awf\Date\Date)
			{
				return $value->toISO8601();
			}

			try
			{
				return $this->container->dateFactory((string) $value)->toISO8601();
			}
			catch (\Throwable)
			{
				return null;
			}
		};

		$this->sendJsonResponse([
			'id'          => (int) $site->getId(),
			'name'        => $site->name,
			'url'         => $isAdmin ? $site->url : SiteSecretsFilter::url($site->url),
			'baseUrl'     => $isAdmin ? $site->getBaseUrl() : SiteSecretsFilter::url($site->getBaseUrl()),
			'enabled'     => (bool) $site->enabled,
			'cmsType'     => $site->cmsType()->value,
			'created_on'  => $toIso($site->created_on),
			'created_by'  => $site->created_by !== null ? (int) $site->created_by : null,
			'modified_on' => $toIso($site->modified_on),
			'modified_by' => $site->modified_by !== null ? (int) $site->modified_by : null,
			'notes'       => $site->notes,
			'config'      => $isAdmin ? $config->toObject() : SiteSecretsFilter::config($config),
		]);
	}
}
