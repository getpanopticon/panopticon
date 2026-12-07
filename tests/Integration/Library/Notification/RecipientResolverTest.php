<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\Notification;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Notification\RecipientResolver;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Registry\Registry;

/**
 * Tests for RecipientResolver::resolveUserIds() — the shared recipient-resolution logic used by email, Web Push and any
 * onNotificationSend plugin.
 *
 * The test database may hold users from other tests, so assertions look at the users this test created.
 *
 * @since 2.3.0
 */
class RecipientResolverTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	private mixed $originalSuperuserSiteEmails = null;

	protected function setUp(): void
	{
		parent::setUp();

		$this->originalSuperuserSiteEmails = $this->container->appConfig->get('superuser_site_emails', true);
	}

	protected function tearDown(): void
	{
		$this->container->appConfig->set('superuser_site_emails', $this->originalSuperuserSiteEmails);

		parent::tearDown();
	}

	private function id(object $user): int
	{
		return (int) $user->getId();
	}

	/**
	 * @param   int[]  $ids
	 * @param   int[]  $mine
	 *
	 * @return  int[]
	 */
	private function onlyMine(array $ids, array $mine): array
	{
		$result = array_values(array_intersect($ids, $mine));
		sort($result);

		return $result;
	}

	private function resolve(array $data, ?int $siteId, array $mine): array
	{
		return $this->onlyMine((new RecipientResolver())->resolveUserIds(new Registry($data), $siteId), $mine);
	}

	public function testRecipientIdOverrideTakesPrecedence(): void
	{
		$data = new Registry();
		$data->set('recipient_id', 42);
		$data->set('audience', 'superusers');

		$this->assertSame([42], (new RecipientResolver())->resolveUserIds($data, null));
	}

	public function testSuperusersAudienceIgnoresTheSwitch(): void
	{
		$super = $this->id($this->makeAccessUser('super'));
		$plain = $this->id($this->makeAccessUser('plain'));
		$mine  = [$super, $plain];

		foreach ([true, false] as $switch)
		{
			$this->container->appConfig->set('superuser_site_emails', $switch);

			$this->assertSame([$super], $this->resolve(['audience' => 'superusers'], null, $mine), 'Switch ' . (int) $switch);
		}
	}

	public function testSiteAudienceFollowsTheSwitchForSuperusers(): void
	{
		$super = $this->id($this->makeAccessUser('super'));
		$site  = $this->makeAccessSite(null);

		$this->container->appConfig->set('superuser_site_emails', true);
		$this->assertSame([$super], $this->resolve(['audience' => 'site'], (int) $site->getId(), [$super]));

		$this->container->appConfig->set('superuser_site_emails', false);
		$this->assertSame([], $this->resolve(['audience' => 'site'], (int) $site->getId(), [$super]));
	}

	public static function groupIdStorageProvider(): array
	{
		return [
			'IDs stored as integers' => [false],
			'IDs stored as strings'  => [true],
		];
	}

	/**
	 * @dataProvider groupIdStorageProvider
	 */
	public function testSiteAudienceIsTheGroupsOfTheSiteAndTheSelfServeOwner(bool $asString): void
	{
		$cast = fn(int $id) => $asString ? (string) $id : $id;

		$managerGroup   = $this->makeGroup('manager');
		$viewerGroup    = $this->makeGroup('viewer');
		$viewerEmails   = $this->makeGroup('viewer', false, true);
		$noneEmails     = $this->makeGroup('none', false, true);
		$allSitesViewer = $this->makeGroup('viewer', true, true);
		$foreignManager = $this->makeGroup('manager');

		$u = [
			'manager'    => $this->makeAccessUser('plain', [$cast($managerGroup)]),
			'viewer'     => $this->makeAccessUser('plain', [$cast($viewerGroup)]),
			'viewerMail' => $this->makeAccessUser('plain', [$cast($viewerEmails)]),
			'none'       => $this->makeAccessUser('plain', [$cast($noneEmails)]),
			'allSites'   => $this->makeAccessUser('plain', [$cast($allSitesViewer)]),
			'foreign'    => $this->makeAccessUser('plain', [$cast($foreignManager)]),
			'selfserve'  => $this->makeAccessUser('selfserve'),
			'plainOwner' => $this->makeAccessUser('plain'),
			'super'      => $this->makeAccessUser('super'),
		];
		$mine = array_map($this->id(...), $u);
		$ids  = fn(string ...$names) => $this->onlyMine(array_map(fn($n) => $this->id($u[$n]), $names), $mine);

		$groups = [$cast($managerGroup), $cast($viewerGroup), $cast($viewerEmails), $cast($noneEmails)];

		$withOwner  = $this->makeAccessSite($this->id($u['selfserve']), $groups);
		$plainOwner = $this->makeAccessSite($this->id($u['plainOwner']), $groups);

		$this->container->appConfig->set('superuser_site_emails', true);

		$this->assertSame(
			$ids('manager', 'viewerMail', 'allSites', 'selfserve', 'super'),
			$this->resolve(['audience' => 'site'], (int) $withOwner->getId(), $mine),
			'Self-serve owner'
		);
		$this->assertSame(
			$ids('manager', 'viewerMail', 'allSites', 'super'),
			$this->resolve(['audience' => 'site'], (int) $plainOwner->getId(), $mine),
			'Owner without the flag'
		);

		$this->container->appConfig->set('superuser_site_emails', false);

		$this->assertSame(
			$ids('manager', 'viewerMail', 'allSites'),
			$this->resolve(['audience' => 'site'], (int) $plainOwner->getId(), $mine),
			'Superusers switched off'
		);
	}

	public function testEmailGroupsAddToTheAudience(): void
	{
		$extraGroup = $this->makeGroup('none');
		$member     = $this->id($this->makeAccessUser('plain', [(string) $extraGroup]));
		$super      = $this->id($this->makeAccessUser('super'));
		$site       = $this->makeAccessSite(null);
		$mine       = [$member, $super];

		$this->container->appConfig->set('superuser_site_emails', true);

		$this->assertSame(
			$this->onlyMine([$member, $super], $mine),
			$this->resolve(['audience' => 'site', 'email_groups' => [$extraGroup]], (int) $site->getId(), $mine)
		);
	}

	public function testOnlyEmailGroupsIgnoresTheAudience(): void
	{
		$extraGroup = $this->makeGroup('none');
		$member     = $this->id($this->makeAccessUser('plain', [$extraGroup]));
		$super      = $this->id($this->makeAccessUser('super'));
		$site       = $this->makeAccessSite(null);

		$this->assertSame(
			[$member],
			$this->resolve(
				['audience' => 'site', 'email_groups' => [$extraGroup], 'only_email_groups' => true],
				(int) $site->getId(),
				[$member, $super]
			)
		);
	}

	/**
	 * A user query without any condition would return every user.
	 */
	public function testNothingToMatchYieldsNoRecipients(): void
	{
		$group = $this->makeGroup('manager');
		$this->makeAccessUser('plain', [$group]);
		$this->container->appConfig->set('superuser_site_emails', false);

		$resolver = new RecipientResolver();

		$this->assertSame([], $resolver->resolveUserIds(new Registry(['only_email_groups' => true]), null));
		$this->assertSame([], $resolver->resolveUserIds(new Registry(['audience' => 'site']), null));
	}

	/**
	 * Mail queued by 2.5.x has a `permissions` list and no `audience`. It must still go to the right people, and
	 * never to more people than before.
	 */
	public function testLegacyQueueItems(): void
	{
		$group   = $this->makeGroup('manager');
		$manager = $this->id($this->makeAccessUser('plain', [$group]));
		$super   = $this->id($this->makeAccessUser('super'));
		$mine    = [$manager, $super];
		$site    = $this->makeAccessSite(null, [$group]);

		$this->container->appConfig->set('superuser_site_emails', true);

		$legacy = ['permissions' => ['panopticon.super', 'panopticon.admin', 'panopticon.editown']];

		$this->assertSame(
			$this->onlyMine([$manager, $super], $mine),
			$this->resolve($legacy, (int) $site->getId(), $mine),
			'With a site'
		);
		$this->assertSame([$super], $this->resolve($legacy, null, $mine), 'Without a site: Superusers only');
	}

	/**
	 * In 2.5.x an empty or missing permissions list matched nobody. It still must.
	 */
	public function testItemsWithoutAnAudienceReachNobodyButTheMailGroups(): void
	{
		$group   = $this->makeGroup('manager');
		$manager = $this->id($this->makeAccessUser('plain', [$group]));
		$super   = $this->id($this->makeAccessUser('super'));
		$mine    = [$manager, $super];
		$siteId  = (int) $this->makeAccessSite(null, [$group])->getId();

		$this->container->appConfig->set('superuser_site_emails', true);

		$this->assertSame([], $this->resolve([], $siteId, $mine), 'Neither key, with a site');
		$this->assertSame([], $this->resolve([], null, $mine), 'Neither key, no site');
		$this->assertSame([], $this->resolve(['permissions' => []], $siteId, $mine), 'Empty list, with a site');
		$this->assertSame([], $this->resolve(['audience' => 'everyone'], $siteId, $mine), 'Unknown audience');
		$this->assertSame(
			[$manager],
			$this->resolve(['email_groups' => [$group]], $siteId, $mine),
			'The mail groups still count'
		);
	}

	public function testGetAudienceMapsLegacyData(): void
	{
		$resolver = new RecipientResolver();

		$this->assertSame('site', $resolver->getAudience(new Registry(['audience' => 'site']), null));
		$this->assertSame('superusers', $resolver->getAudience(new Registry(['audience' => 'superusers']), 5));
		$this->assertSame('site', $resolver->getAudience(new Registry(['permissions' => ['panopticon.super']]), 5));
		$this->assertSame('superusers', $resolver->getAudience(new Registry(['permissions' => ['panopticon.super']]), null));
		$this->assertSame('superusers', $resolver->getAudience(new Registry(['permissions' => ['panopticon.super']]), 0));
		$this->assertNull($resolver->getAudience(new Registry(), 5));
		$this->assertNull($resolver->getAudience(new Registry(['permissions' => []]), 5));
		$this->assertNull($resolver->getAudience(new Registry(['audience' => 'x', 'permissions' => ['panopticon.super']]), 5));
	}
}
