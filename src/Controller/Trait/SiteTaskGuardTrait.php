<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Controller\Trait;

use Akeeba\Panopticon\Exception\AccessDenied;

defined('AKEEBA') || die;

/**
 * For the controllers managing one type of scheduled task of one site.
 */
trait SiteTaskGuardTrait
{
	/**
	 * Refuse the request unless every task it names belongs to the site and is of the given type.
	 *
	 * Filtering the model with where() is not enough: DataModel::find(), which loads records by ID, ignores it.
	 *
	 * @param   int     $siteId  The site the user has been authorised on.
	 * @param   string  $type    The task type managed by the controller.
	 *
	 * @return  void
	 * @throws  AccessDenied
	 */
	protected function guardSiteTaskIds(int $siteId, string $type): void
	{
		// Everything DataController may load, change, or bind as the record's ID
		$requested = [...array_values($this->input->get('cid', [], 'array')), $this->input->get('id', null, 'raw')];
		$ids       = [];

		foreach ($requested as $value)
		{
			// No ID, as in the form for a new task
			if (in_array($value, [null, '', 0, '0'], true))
			{
				continue;
			}

			// The database would happily read a number out of a string such as "12abc"
			if (!is_scalar($value) || !ctype_digit((string) $value))
			{
				throw new AccessDenied();
			}

			$ids[] = (int) $value;
		}

		$ids = array_unique($ids);

		if (empty($ids))
		{
			return;
		}

		$db    = $this->getContainer()->db;
		$query = $db->getQuery(true)
			->select('COUNT(*)')
			->from($db->quoteName('#__tasks'))
			->where($db->quoteName('id') . ' IN(' . implode(',', $ids) . ')')
			->where($db->quoteName('site_id') . ' = ' . $siteId)
			->where($db->quoteName('type') . ' = ' . $db->quote($type));

		if ((int) $db->setQuery($query)->loadResult() !== count($ids))
		{
			throw new AccessDenied();
		}
	}
}
