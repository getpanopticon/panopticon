<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Sysconfig;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\View\Sysconfig\Html;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The Connection Doctor access drop-down offers the three values and shows a stored legacy value as its replacement.
 */
class ConnectionDoctorOptionTest extends AbstractIntegrationTestCase
{
	private mixed $original;

	protected function setUp(): void
	{
		parent::setUp();

		$this->original = $this->container->appConfig->get('connection_doctor_access');
	}

	protected function tearDown(): void
	{
		$this->container->appConfig->set('connection_doctor_access', $this->original);

		parent::tearDown();
	}

	public static function storedProvider(): array
	{
		return [
			'new default' => ['manager', 'manager'],
			'super'       => ['super', 'super'],
			'selfserve'   => ['selfserve', 'selfserve'],
			'legacy admin' => ['admin', 'manager'],
			'legacy own'   => ['own', 'selfserve'],
			'junk'         => ['bogus', 'manager'],
		];
	}

	#[DataProvider('storedProvider')]
	public function testSelectedOption(string $stored, string $expectedSelected): void
	{
		$this->container->appConfig->set('connection_doctor_access', $stored);

		$html = (new Html($this->container))->loadAnyTemplate('Sysconfig/default_sitelimits');

		$this->assertSame(1, preg_match('#<select[^>]*name="options\[connection_doctor_access\]"[^>]*>(.*?)</select>#s', $html, $select));

		preg_match_all('#<option value="([^"]*)"([^>]*)>#', $select[1], $options, PREG_SET_ORDER);

		$values   = array_map(fn($o) => $o[1], $options);
		$selected = array_map(fn($o) => $o[1], array_filter($options, fn($o) => str_contains($o[2], 'selected')));

		$this->assertSame(['super', 'manager', 'selfserve'], $values);
		$this->assertSame([$expectedSelected], array_values($selected));
	}
}
