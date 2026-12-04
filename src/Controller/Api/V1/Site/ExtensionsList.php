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
 * API handler for GET /v1/site/:id/extensions — list site extensions.
 *
 * Requires the `view` privilege on the site, or being its creator. Those with the `admin` privilege on the site get the
 * extensions array exactly as `Model\Site::getExtensionsList()` provides it, download keys included. Everyone else
 * gets it filtered through {@see SiteSecretsFilter}.
 *
 * @since  1.4.0
 */
class ExtensionsList extends AbstractApiHandler
{
	public function handle(): void
	{
		$this->requireScope(ApiScope::SitesExtensions);
		$id   = $this->input->getInt('id', 0);
		$site = $this->getReadableSite($id);

		$extensions = $site->getExtensionsList();
		$quickInfo  = $site->getExtensionsQuickInfo($extensions);

		if (!$this->container->userManager->getUser()->authorise('panopticon.admin', $site))
		{
			$extensions = SiteSecretsFilter::extensions($extensions);
		}

		$this->sendJsonResponse([
			'extensions' => $extensions,
			'quickInfo'  => $quickInfo,
		]);
	}
}
