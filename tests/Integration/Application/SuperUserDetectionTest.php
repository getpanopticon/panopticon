<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Application;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application\BootstrapUtilities;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;

/**
 * The error page's Super User check, run against real user objects (privileges are stored as 1/true in the user
 * parameters, so the check must cope with both).
 *
 * @since  2.5.0
 */
class SuperUserDetectionTest extends AbstractIntegrationTestCase
{
	public function testSuperUserIsDetected(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$id   = (int) $user->getId();

		$this->assertTrue(BootstrapUtilities::isSuperUser(fn() => $this->container->userManager->getUser($id), fn() => true));
	}

	public function testRegularUserIsNotDetected(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.selfserve' => 1]]);
		$id   = (int) $user->getId();

		$this->assertFalse(BootstrapUtilities::isSuperUser(fn() => $this->container->userManager->getUser($id), fn() => true));
	}

	public function testGuestIsNotDetected(): void
	{
		$this->assertFalse(BootstrapUtilities::isSuperUser(fn() => $this->container->userManager->getUser(0), fn() => true));
	}
}
