<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Model\Apitoken;
use Akeeba\Panopticon\Model\Groups;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;

/**
 * Tests how Apitoken::getEffectiveLimitForUser() resolves a user's API token limit from their groups.
 *
 * Regression guard for gh-1123: a user whose groups carried exactly one explicit limit got a TypeError
 * ("max(): Argument #1 ($value) must be of type array, int given") and the API Tokens page died with HTTP 500.
 *
 * @since __DEPLOY_VERSION__
 */
class ApitokenEffectiveLimitTest extends AbstractIntegrationTestCase
{
	public function testASingleGroupLimitIsUsed(): void
	{
		$groupId = $this->createGroup(1);
		$user    = $this->createUser(['parameters' => ['usergroups' => [$groupId]]]);

		$this->assertSame(1, $this->makeModel()->getEffectiveLimitForUser((int) $user->getId()));
	}

	public function testTheHighestOfSeveralGroupLimitsWins(): void
	{
		$groupLow  = $this->createGroup(2);
		$groupHigh = $this->createGroup(7);
		$user      = $this->createUser(['parameters' => ['usergroups' => [$groupLow, $groupHigh]]]);

		$this->assertSame(7, $this->makeModel()->getEffectiveLimitForUser((int) $user->getId()));
	}

	public function testAGroupWithoutALimitDoesNotOverrideTheOneWithALimit(): void
	{
		$groupNoLimit = $this->createGroup(null);
		$groupLimit   = $this->createGroup(3);
		$user         = $this->createUser(['parameters' => ['usergroups' => [$groupNoLimit, $groupLimit]]]);

		$this->assertSame(3, $this->makeModel()->getEffectiveLimitForUser((int) $user->getId()));
	}

	public function testGroupsWithoutALimitFallBackToTheGlobalDefault(): void
	{
		$appConfig = $this->container->appConfig;
		$previous  = $appConfig->get('api_tokens_per_user_max', null);
		$appConfig->set('api_tokens_per_user_max', 4);

		try
		{
			$groupId = $this->createGroup(null);
			$user    = $this->createUser(['parameters' => ['usergroups' => [$groupId]]]);

			$this->assertSame(4, $this->makeModel()->getEffectiveLimitForUser((int) $user->getId()));
		}
		finally
		{
			$appConfig->set('api_tokens_per_user_max', $previous);
		}
	}

	private function makeModel(): Apitoken
	{
		/** @var Apitoken $model */
		$model = $this->container->mvcFactory->makeTempModel('Apitoken');

		return $model;
	}

	private function createGroup(?int $apiTokenLimit): int
	{
		$group = new Groups($this->container);
		$group->bind(['title' => 'API Token Limit ' . bin2hex(random_bytes(4))]);
		$group->api_token_limit = $apiTokenLimit;
		$group->save();

		return (int) $group->getId();
	}
}
