<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Extensioninstall;

/**
 * Packages are ZIP files. The upload folder is under the web root, and not every web server honours its .htaccess, so
 * a file kept under a name the user chose could be run by requesting it.
 */
class ExtensionUploadTest extends AbstractControllerIntegrationTestCase
{
	private array $before = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->before = $this->uploads();
	}

	protected function tearDown(): void
	{
		array_map(unlink(...), array_diff($this->uploads(), $this->before));
		$_FILES = [];

		parent::tearDown();
	}

	public static function refusedNameProvider(): array
	{
		return [
			['probe.php'], ['probe.phtml'], ['probe.phar'], ['.htaccess'], ['probe.zip.php'], ['probe'],
			['probe.tar.gz'], ['probe.php%00.zip.php'],
		];
	}

	/**
	 * @dataProvider refusedNameProvider
	 */
	public function testOnlyZipFilesAreKept(string $name): void
	{
		$this->upload($name);

		$this->assertSame([], array_values(array_diff($this->uploads(), $this->before)));
	}

	public static function zipNameProvider(): array
	{
		return [['package.zip'], ['PACKAGE.ZIP'], ['shell.php.zip'], ['.zip'], ['../../index.zip']];
	}

	/**
	 * @dataProvider zipNameProvider
	 */
	public function testZipFilesAreKeptUnderASafeName(string $name): void
	{
		$this->upload($name);

		$new = array_values(array_diff($this->uploads(), $this->before));

		$this->assertCount(1, $new);
		// No other extension in the name, and not guessable
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_\-]+-[0-9a-f]{16}\.zip$/', basename($new[0]));
	}

	private function uploads(): array
	{
		$folder = APATH_CACHE . '/extension_install';

		return is_dir($folder)
			? array_map(fn($f) => $folder . '/' . $f, array_values(array_diff(scandir($folder), ['.', '..'])))
			: [];
	}

	private function upload(string $name): void
	{
		$user   = (int) $this->createUser(['parameters' => ['acl.panopticon.selfserve' => 1]])->getId();
		$siteId = (int) $this->createSite(['created_by' => $user])->getId();

		$this->loginAs($user);
		$this->container->segment->set('extensioninstall.sites', [$siteId]);

		$temp = tempnam(sys_get_temp_dir(), 'upl');
		file_put_contents($temp, 'PK');
		$_FILES = [
			'package_file' => ['name' => $name, 'type' => '', 'tmp_name' => $temp, 'error' => UPLOAD_ERR_OK, 'size' => 2],
		];

		$controller = new class($this->container) extends Extensioninstall {
			// The ACL goes by the controller's name, which an anonymous class does not have
			public function getName()
			{
				return 'extensioninstall';
			}

			protected function moveUpload(string $from, string $to): bool
			{
				return rename($from, $to);
			}
		};

		$this->dispatch($controller::class, 'install', ['view' => 'extensioninstall']);
	}
}
