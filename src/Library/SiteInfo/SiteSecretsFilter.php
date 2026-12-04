<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\SiteInfo;

defined('AKEEBA') || die;

use Awf\Registry\Registry;

/**
 * Removes secrets from site information before showing it to someone without the `admin` privilege on the site.
 *
 * The site configuration holds connection credentials, Administrator passwords, secret keys and download keys. This
 * works with lists of what MAY be shown, not of what must be hidden: anything added to the site configuration in the
 * future stays private until it is deliberately listed here.
 *
 * @since  __DEPLOY_VERSION__
 */
final class SiteSecretsFilter
{
	/** Site configuration paths which are safe to show as they are. */
	private const CONFIG_PATHS = [
		'cmsType',
		'config.groups',
		'config.core_update.install',
		'config.core_update.when',
		'config.core_update.time',
		'config.extensions_update.when',
		'config.extensions_update.time',
		'config.backup.max_age',
		'config.ssl.warning',
		'config.domain.warning',
		'core.current.version',
		'core.current.stability',
		'core.latest.version',
		'core.latest.stability',
		'core.minimumStability',
		'core.canUpgrade',
		'core.extensionAvailable',
		'core.updateSiteAvailable',
		'core.overridesChanged',
		'core.lastAttempt',
		'core.lastUpdateTimestamp',
		'core.lastAutoUpdateVersion',
		'core.php',
		'core.serverInfo',
		'core.panopticon.version',
		'core.panopticon.api',
		'core.coreChecksums.lastCheck',
		'core.coreChecksums.lastFailure',
		'core.coreChecksums.lastStatus',
		'core.coreChecksums.modifiedCount',
		'core.coreChecksums.modifiedFiles',
		'extensions.hasUpdates',
		'extensions.lastAttempt',
		'akeebabackup.info.installed',
		'akeebabackup.info.version',
		'akeebabackup.info.api',
		'akeebabackup.latest.id',
		'akeebabackup.latest.description',
		'akeebabackup.latest.status',
		'akeebabackup.latest.meta',
		'akeebabackup.latest.origin',
		'akeebabackup.latest.type',
		'akeebabackup.latest.profile_id',
		'akeebabackup.latest.backupstart',
		'akeebabackup.latest.backupend',
		'akeebabackup.latest.total_size',
		'ssl',
		'whois',
	];

	/** Extension record fields which are safe to show as they are. */
	private const EXTENSION_FIELDS = [
		'extension_id', 'package_id', 'name', 'description', 'type', 'element', 'folder', 'client_id', 'enabled',
		'protected', 'locked', 'author', 'authorUrl', 'authorEmail', 'hasUpdateSites', 'naughtyUpdates',
		'client_translated', 'type_translated', 'folder_translated', 'type_s', 'folder_s', 'client_s',
	];

	/**
	 * Remove the username and password, if any, from a URL.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public static function url(?string $url): ?string
	{
		return $url === null ? null : preg_replace('#^([a-z][a-z0-9+.\-]*://)[^/?\#]*@#i', '$1', $url);
	}

	/**
	 * Return the part of a site's configuration which is safe to show.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public static function config(Registry $config): object
	{
		$safe = new Registry();

		foreach (self::CONFIG_PATHS as $path)
		{
			$value = $config->get($path);

			if ($value !== null)
			{
				$safe->set($path, $value);
			}
		}

		$extensions = $config->get('extensions.list');

		if ($extensions !== null)
		{
			$safe->set('extensions.list', (object) self::extensions((array) $extensions));
		}

		return $safe->toObject();
	}

	/**
	 * Return a list of extension records without download keys, and anything which may contain them.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public static function extensions(array $extensions): array
	{
		return array_map(
			function ($extension): object {
				$extension = (array) $extension;
				$safe      = array_intersect_key($extension, array_flip(self::EXTENSION_FIELDS));

				if (isset($extension['version']))
				{
					$safe['version'] = is_scalar($extension['version'])
						? $extension['version']
						: (object) array_intersect_key((array) $extension['version'], ['current' => 1, 'new' => 1, 'security' => 1]);
				}

				if (isset($extension['downloadkey']))
				{
					$downloadKey         = (array) $extension['downloadkey'];
					$safe['downloadkey'] = (object) [
						'supported' => (bool) ($downloadKey['supported'] ?? false),
						'valid'     => (bool) ($downloadKey['valid'] ?? false),
					];
				}

				return (object) $safe;
			},
			$extensions
		);
	}
}
