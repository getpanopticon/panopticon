<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\View\Reports;


defined('AKEEBA') || die;

use Akeeba\Panopticon\Exception\AccessDenied;

class Raw extends Html
{
	protected function onBeforeMain(): bool
	{
		if (!is_string($this->viewOutput))
		{
			return parent::onBeforeMain();
		}

		$this->getContainer()->application->getDocument()->setMimeType('text/html');

		// This page prints one site. Refuse anything the user may not view, before loading or printing anything.
		$siteId = (int) $this->getModel()->getState('site_id', 0);

		if ($siteId <= 0 || !$this->getContainer()->userManager->getUser()->canViewSite($siteId))
		{
			throw new AccessDenied();
		}

		$title = htmlspecialchars(
			(string) $this->getContainer()->mvcFactory->makeTempModel('Sites')->findOrFail($siteId)->name,
			ENT_QUOTES | ENT_SUBSTITUTE,
			'UTF-8'
		);
		$style = $this->getModel('Mailtemplates')->getCommonCss();
		$this->viewOutput .= <<< HTML
<html>
<head>
<style>
$style
</style>
<title>$title</title>
</head>
<body>
HTML;

		return parent::onBeforeMain();
	}

	protected function onAfterMain(): bool
	{
		if (!is_string($this->viewOutput))
		{
			return true;
		}

		$this->viewOutput .= <<< HTML

</body>
</html>
HTML;
		return true;
	}
}