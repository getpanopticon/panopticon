<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Trait\ACLTrait;
use Akeeba\Panopticon\Controller\Trait\SafeReturnUrlTrait;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Awf\Mvc\DataController;

class Groups extends DataController
{
	use ACLTrait;
	use SafeReturnUrlTrait;

	public function execute($task)
	{
		$this->guardReturnUrlInput();

		$this->aclCheck($task);

		return parent::execute($task);
	}

	protected function onBeforeApplySave(array|object|null &$data)
	{
		$data = (array)$data;

		// The role (junk values fail closed to "none"), whether the group applies to all sites, and the site emails
		$model = $this->getModel();
		$model->setRole(SiteRole::fromStored($data['role'] ?? null));
		$model->setAppliesToAllSites(filter_var($data['all_sites'] ?? false, FILTER_VALIDATE_BOOLEAN));

		if (array_key_exists('site_emails', $data))
		{
			$model->setReceivesSiteEmails(filter_var($data['site_emails'], FILTER_VALIDATE_BOOLEAN));
		}
		elseif (!$model->getId())
		{
			// A new group whose form did not send the switch (it is disabled for the role "No access"): the role's default
			$model->setReceivesSiteEmails(null);
		}

		unset($data['role'], $data['all_sites'], $data['site_emails'], $data['permissions']);

		// Handle the optional per-group API token limit (empty string → NULL).
		$rawLimit = isset($data['api_token_limit']) ? trim((string) $data['api_token_limit']) : '';

		if ($rawLimit === '')
		{
			$this->getModel()->api_token_limit = null;
		}
		else
		{
			$this->getModel()->api_token_limit = max(0, (int) $rawLimit);
		}

		unset($data['api_token_limit']);

		// Handle the optional per-group list of disallowed MCP tools.
		$this->getModel()->setMcpDisallowedTools((array) ($data['mcp_disallowed_tools'] ?? []));
		unset($data['mcp_disallowed_tools']);

		// Handle the optional per-group badge colour (junk values are persisted as NULL).
		$data['colour'] = $this->getContainer()->helper->colour->sanitise($data['colour'] ?? null);
	}
}