<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Application;

defined('AKEEBA') || die;

use Awf\User\Privilege;

class UserPrivileges extends Privilege
{
	public function __construct()
	{
		$this->name       = 'panopticon';
		$this->privileges = [
			'super'     => false,
			'selfserve' => false,
		];
	}

	/**
	 * Unknown names (e.g. the privileges removed in 2.6.0) get the default value and are never remembered. The base
	 * class would add them to the list, and onBeforeSave() would write them back to the user's parameters.
	 *
	 * @inheritDoc
	 */
	public function getPrivilege($privilege, $default = false)
	{
		if (!array_key_exists($privilege, $this->privileges))
		{
			return $default;
		}

		return $this->privileges[$privilege];
	}

	/**
	 * Unknown names are ignored.
	 *
	 * @inheritDoc
	 */
	public function setPrivilege($privilege, $value)
	{
		if (!array_key_exists($privilege, $this->privileges))
		{
			return;
		}

		$this->privileges[$privilege] = $value;
	}
}
