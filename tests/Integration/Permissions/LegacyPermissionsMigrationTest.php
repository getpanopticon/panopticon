<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Permissions\LegacyPermissionsMigration;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Awf\Text\Language;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The upgrade of users and groups from the pre-2.6.0 privileges to the 2.6.0 permissions.
 *
 * The users and groups tables are not truncated between tests, and the test bootstrap runs the migration outside any
 * transaction. setUp() therefore neutralises every legacy row which already exists (inside the test's transaction,
 * so it is rolled back) and every assertion is scoped to the rows the test created.
 */
class LegacyPermissionsMigrationTest extends AbstractIntegrationTestCase
{
	private const KEY = 'permissions_migration_260';

	protected function setUp(): void
	{
		parent::setUp();

		$db = $this->container->db;

		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__users') . ' SET ' . $db->quoteName('parameters') . ' = ' . $db->quote('{}')
			. ' WHERE ' . $db->quoteName('parameters') . ' LIKE ' . $db->quote('%panopticon%')
		)->execute();
		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__groups') . ' SET ' . $db->quoteName('role') . ' = ' . $db->quote('none')
			. ' WHERE ' . $db->quoteName('role') . ' IS NULL'
		)->execute();
		$this->deleteRecord();
	}

	private function deleteRecord(): void
	{
		$db = $this->container->db;
		$db->setQuery(
			'DELETE FROM ' . $db->quoteName('#__akeeba_common') . ' WHERE ' . $db->quoteName('key') . ' = '
			. $db->quote(self::KEY)
		)->execute();
	}

	private function setRecord(array $record): void
	{
		$this->deleteRecord();
		$db = $this->container->db;
		$db->setQuery(
			'INSERT INTO ' . $db->quoteName('#__akeeba_common') . ' (' . $db->quoteName('key') . ','
			. $db->quoteName('value') . ') VALUES (' . $db->quote(self::KEY) . ',' . $db->quote(json_encode($record)) . ')'
		)->execute();
	}

	private function getRecord(): ?array
	{
		$db  = $this->container->db;
		$raw = $db->setQuery(
			'SELECT ' . $db->quoteName('value') . ' FROM ' . $db->quoteName('#__akeeba_common') . ' WHERE '
			. $db->quoteName('key') . ' = ' . $db->quote(self::KEY)
		)->loadResult();

		return $raw === null ? null : json_decode($raw, true);
	}

	private function migrate(): void
	{
		(new LegacyPermissionsMigration($this->container))->migrate();
	}

	/**
	 * Create a legacy group: privileges as given, role NULL.
	 */
	private function legacyGroup(array $privileges, ?string $title = null): int
	{
		$db     = $this->container->db;
		$title ??= 'Legacy ' . bin2hex(random_bytes(4));
		$object = (object) ['title' => $title, 'privileges' => json_encode($privileges)];
		$db->insertObject('#__groups', $object);
		$id = (int) $db->insertid();

		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__groups') . ' SET ' . $db->quoteName('role') . ' = NULL, '
			. $db->quoteName('site_emails') . ' = NULL WHERE ' . $db->quoteName('id') . ' = ' . $id
		)->execute();

		return $id;
	}

	private function group(int $id): object
	{
		$db = $this->container->db;

		return $db->setQuery(
			'SELECT * FROM ' . $db->quoteName('#__groups') . ' WHERE ' . $db->quoteName('id') . ' = ' . $id
		)->loadObject();
	}

	/**
	 * Create a user whose stored parameters are exactly the given JSON.
	 */
	private function legacyUser(array $params): int
	{
		$user = $this->createUser();
		$id   = (int) $user->getId();
		$db   = $this->container->db;

		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__users') . ' SET ' . $db->quoteName('parameters') . ' = '
			. $db->quote(json_encode($params)) . ' WHERE ' . $db->quoteName('id') . ' = ' . $id
		)->execute();

		return $id;
	}

	/**
	 * Parameters for a user holding the given old privileges, written exactly as given.
	 */
	private function params(array $acl, array $extra = []): array
	{
		return array_merge(['acl' => ['panopticon' => $acl]], $extra);
	}

	private function userParams(int $id): array
	{
		$db = $this->container->db;

		return json_decode($db->setQuery(
			'SELECT ' . $db->quoteName('parameters') . ' FROM ' . $db->quoteName('#__users') . ' WHERE '
			. $db->quoteName('id') . ' = ' . $id
		)->loadResult(), true);
	}

	private function entryFor(int $userId): ?array
	{
		foreach ($this->getRecord()['users'] ?? [] as $entry)
		{
			if ((int) $entry['id'] === $userId)
			{
				return $entry;
			}
		}

		return null;
	}

	private function groupEntryFor(int $groupId): ?array
	{
		foreach ($this->getRecord()['groups'] ?? [] as $entry)
		{
			if ((int) $entry['id'] === $groupId)
			{
				return $entry;
			}
		}

		return null;
	}

	private function allSitesGroupId(string $which): ?int
	{
		$id = $this->getRecord()[$which . '_group_id'] ?? null;

		return $id === null ? null : (int) $id;
	}

	// ---- Users -------------------------------------------------------------------------------------------------

	public function testSuperKeepsSuperAndLosesTheOldKeys(): void
	{
		$id = $this->legacyUser($this->params([
			'super' => true, 'admin' => true, 'view' => true, 'run' => true, 'addown' => true, 'editown' => true,
		], ['language' => 'el-GR']));

		$this->migrate();

		$params = $this->userParams($id);
		$this->assertSame(['super' => true], $params['acl']['panopticon']);
		$this->assertSame('el-GR', $params['language']);
		$this->assertArrayNotHasKey('usergroups', $params);
		$this->assertNull($this->entryFor($id));
	}

	public function testAddOwnAndEditOwnMakeSelfServe(): void
	{
		$id = $this->legacyUser($this->params(['addown' => true, 'editown' => true]));

		$this->migrate();

		$acl = $this->userParams($id)['acl']['panopticon'];
		$this->assertSame(['selfserve' => true], $acl);
		$this->assertSame('none', $this->entryFor($id)['action']);
		$this->assertTrue($this->entryFor($id)['after']['selfserve']);
	}

	public function testAddOwnAloneGetsNothingAndIsRecorded(): void
	{
		$id = $this->legacyUser($this->params(['addown' => true]));

		$this->migrate();

		$this->assertSame([], (array) $this->userParams($id)['acl']['panopticon']);
		$this->assertSame('addown_only', $this->entryFor($id)['action']);
		$this->assertFalse($this->entryFor($id)['after']['selfserve']);
	}

	public function testEditOwnAloneGetsNothingAndIsRecorded(): void
	{
		$id = $this->legacyUser($this->params(['editown' => true]));

		$this->migrate();

		$this->assertSame([], (array) $this->userParams($id)['acl']['panopticon']);
		$this->assertSame('editown_only', $this->entryFor($id)['action']);
	}

	public function testViewOnlyGoesToTheViewersGroup(): void
	{
		$id = $this->legacyUser($this->params(['view' => true]));

		$this->migrate();

		$viewers = $this->allSitesGroupId('viewers');
		$this->assertNotNull($viewers);
		$this->assertNull($this->allSitesGroupId('managers'));
		$this->assertSame([$viewers], $this->userParams($id)['usergroups']);
		$this->assertSame('none', $this->entryFor($id)['action']);
		$this->assertSame([$viewers], $this->entryFor($id)['after']['groups']);
	}

	public function testRunOnlyGoesToTheManagersGroupAlone(): void
	{
		$id = $this->legacyUser($this->params(['run' => true]));

		$this->migrate();

		$managers = $this->allSitesGroupId('managers');
		$this->assertNotNull($managers);
		$this->assertNull($this->allSitesGroupId('viewers'));
		$this->assertSame([$managers], $this->userParams($id)['usergroups']);
		$this->assertSame('none', $this->entryFor($id)['action']);
	}

	public function testAdminOnlyBecomesManagerNotSelfServe(): void
	{
		$id = $this->legacyUser($this->params(['admin' => true]));

		$this->migrate();

		$managers = $this->allSitesGroupId('managers');
		$this->assertSame([$managers], $this->userParams($id)['usergroups']);
		$this->assertArrayNotHasKey('selfserve', $this->userParams($id)['acl']['panopticon']);
		$this->assertSame('admin_no_add', $this->entryFor($id)['action']);
	}

	public function testViewAndAdminGoToManagersOnly(): void
	{
		$id = $this->legacyUser($this->params(['view' => true, 'admin' => true]));

		$this->migrate();

		$managers = $this->allSitesGroupId('managers');
		$this->assertSame([$managers], $this->userParams($id)['usergroups']);
		$this->assertNull($this->allSitesGroupId('viewers'));
		$this->assertSame('admin_no_add', $this->entryFor($id)['action']);
	}

	public function testAdminWithSelfServeIsNotFlagged(): void
	{
		$id = $this->legacyUser($this->params(['admin' => true, 'addown' => true, 'editown' => true]));

		$this->migrate();

		$this->assertSame('none', $this->entryFor($id)['action']);
		$this->assertTrue($this->userParams($id)['acl']['panopticon']['selfserve']);
	}

	public function testViewAddOwnEditOwnCombine(): void
	{
		$id = $this->legacyUser($this->params(['view' => true, 'addown' => 1, 'editown' => '1']));

		$this->migrate();

		$params = $this->userParams($id);
		$this->assertSame([$this->allSitesGroupId('viewers')], $params['usergroups']);
		$this->assertSame(['selfserve' => true], $params['acl']['panopticon']);
		$this->assertSame(['view', 'addown', 'editown'], $this->entryFor($id)['before']);
	}

	public function testFalseyValuesAreNotHeldButTheKeysAreRemoved(): void
	{
		$id = $this->legacyUser($this->params([
			'view' => false, 'run' => 0, 'admin' => '0', 'addown' => '', 'editown' => false,
		]));

		$this->migrate();

		$this->assertSame([], (array) $this->userParams($id)['acl']['panopticon']);
		$this->assertArrayNotHasKey('usergroups', $this->userParams($id));
		$this->assertNull($this->entryFor($id));
	}

	public function testFalseLikeStringsAreNotHeld(): void
	{
		$id = $this->legacyUser($this->params([
			'view' => 'no', 'run' => 'off', 'admin' => 'FALSE', 'addown' => 'null', 'editown' => [1],
		]));

		$this->migrate();

		$this->assertSame([], (array) $this->userParams($id)['acl']['panopticon']);
		$this->assertArrayNotHasKey('usergroups', $this->userParams($id));
		$this->assertNull($this->entryFor($id));
	}

	public function testSuperSetToAFalseLikeStringIsNotASuperuser(): void
	{
		$id = $this->legacyUser($this->params(['super' => 'no', 'run' => true]));

		$this->migrate();

		$this->assertSame([$this->allSitesGroupId('managers')], $this->userParams($id)['usergroups']);
	}

	public function testTruthyIntegerAndStringValuesAreHeld(): void
	{
		$id = $this->legacyUser($this->params(['view' => 1, 'run' => '1']));

		$this->migrate();

		$this->assertSame([$this->allSitesGroupId('managers')], $this->userParams($id)['usergroups']);
	}

	public function testOtherParametersSurviveAndGroupsAreAppendedAsIntegers(): void
	{
		$existing = $this->legacyGroup(['panopticon.view'], 'Existing');
		$id       = $this->legacyUser($this->params(['run' => true, 'super' => false], [
			'language'    => 'de-DE',
			'usergroups'  => [(string) $existing],
			'mfa'         => ['x' => 1],
			'acl'         => ['panopticon' => ['run' => true, 'super' => false], 'other' => ['keep' => true]],
		]));

		$this->migrate();

		$params   = $this->userParams($id);
		$managers = $this->allSitesGroupId('managers');
		$this->assertSame([(string) $existing, $managers], $params['usergroups']);
		$this->assertSame('de-DE', $params['language']);
		$this->assertSame(['x' => 1], $params['mfa']);
		$this->assertSame(['keep' => true], $params['acl']['other']);
		$this->assertFalse($params['acl']['panopticon']['super']);
	}

	public function testUserAlreadyInTheGroupIsNotDuplicated(): void
	{
		$this->legacyUser($this->params(['view' => true]));
		$this->migrate();
		$viewers = $this->allSitesGroupId('viewers');

		$id = $this->legacyUser($this->params(['view' => true], ['usergroups' => [(string) $viewers]]));
		$this->migrate();

		$this->assertSame([(string) $viewers], $this->userParams($id)['usergroups']);
	}

	// ---- Groups ------------------------------------------------------------------------------------------------

	public static function groupCases(): array
	{
		// view, run, admin => role, site_emails, recorded
		$cases = [];

		foreach ([[0, 0, 0, 'none', 0, false], [1, 0, 0, 'viewer', 0, false], [0, 1, 0, 'manager', 1, true],
		          [0, 0, 1, 'manager', 1, true], [1, 1, 0, 'manager', 1, true], [1, 0, 1, 'manager', 1, true],
		          [0, 1, 1, 'manager', 1, true], [1, 1, 1, 'manager', 1, false]] as $c)
		{
			$cases[sprintf('view=%d run=%d admin=%d', $c[0], $c[1], $c[2])] = $c;
		}

		return $cases;
	}

	#[DataProvider('groupCases')]
	public function testGroupConversion(int $view, int $run, int $admin, string $role, int $emails, bool $recorded): void
	{
		$privileges = array_values(array_filter([
			$view ? 'panopticon.view' : null, $run ? 'panopticon.run' : null, $admin ? 'panopticon.admin' : null,
		]));
		$id         = $this->legacyGroup($privileges);

		$this->migrate();

		$row = $this->group($id);
		$this->assertSame($role, $row->role);
		$this->assertEquals($emails, $row->site_emails);
		$this->assertEquals(0, $row->all_sites);

		$entry = $recorded ? $this->groupEntryFor($id) : ($this->getRecord() ? $this->groupEntryFor($id) : null);

		if ($recorded)
		{
			$this->assertNotNull($entry);
			$this->assertSame($role, $entry['role']);
		}
		else
		{
			$this->assertNull($entry);
		}
	}

	public function testExistingSiteEmailsValueIsKept(): void
	{
		$id = $this->legacyGroup(['panopticon.view']);
		$db = $this->container->db;
		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__groups') . ' SET ' . $db->quoteName('site_emails') . ' = 1 WHERE '
			. $db->quoteName('id') . ' = ' . $id
		)->execute();

		$this->migrate();

		$this->assertEquals(1, $this->group($id)->site_emails);
	}

	public function testUsersSeedGroupBecomesNone(): void
	{
		$id = $this->legacyGroup([], 'Users seed copy');

		$this->migrate();

		$this->assertSame('none', $this->group($id)->role);
		$this->assertNull($this->groupEntryFor($id));
	}

	public function testMembersOfAWidenedGroupAreRecorded(): void
	{
		$group  = $this->legacyGroup(['panopticon.run']);
		$member = $this->legacyUser(['usergroups' => [(string) $group]]);
		$super  = $this->legacyUser(['usergroups' => [$group], 'acl' => ['panopticon' => ['super' => true]]]);
		$other  = $this->legacyUser(['usergroups' => [999999]]);

		$this->migrate();

		$this->assertSame('group_widened', $this->entryFor($member)['action']);
		$this->assertNull($this->entryFor($super));
		$this->assertNull($this->entryFor($other));
	}

	// ---- The All sites groups ----------------------------------------------------------------------------------

	public function testAllSitesGroupsAreCreatedOnlyWhenNeeded(): void
	{
		$before = $this->countGroups();
		$this->legacyUser($this->params(['addown' => true, 'editown' => true]));
		$this->migrate();

		$this->assertSame($before, $this->countGroups());
		$this->assertNull($this->allSitesGroupId('viewers'));
		$this->assertNull($this->allSitesGroupId('managers'));
	}

	public function testAllSitesGroupProperties(): void
	{
		$this->legacyUser($this->params(['view' => true]));
		$this->legacyUser($this->params(['admin' => true]));

		$this->migrate();

		$viewers  = $this->group($this->allSitesGroupId('viewers'));
		$managers = $this->group($this->allSitesGroupId('managers'));
		$language = $this->container->language;

		$this->assertSame('viewer', $viewers->role);
		$this->assertEquals(1, $viewers->all_sites);
		$this->assertEquals(0, $viewers->site_emails);
		$this->assertSame('[]', preg_replace('/\s+/', '', (string) $viewers->privileges));
		$this->assertSame($language->text('PANOPTICON_PERMISSIONS_MIGRATION_GROUP_ALLSITES_VIEWERS'), $viewers->title);

		$this->assertSame('manager', $managers->role);
		$this->assertEquals(1, $managers->all_sites);
		$this->assertEquals(1, $managers->site_emails);
		$this->assertSame($language->text('PANOPTICON_PERMISSIONS_MIGRATION_GROUP_ALLSITES_MANAGERS'), $managers->title);
	}

	private function countGroups(): int
	{
		$db = $this->container->db;

		return (int) $db->setQuery('SELECT COUNT(*) FROM ' . $db->quoteName('#__groups'))->loadResult();
	}

	public function testGroupTitlesWithoutALoadedLanguageAreNeverTheKey(): void
	{
		$bare = new class($this->container) extends Language {
			public function text(string $key, bool $jsSafe = false, bool $interpretBackSlashes = true): string
			{
				return strtoupper($key);
			}

			public function loadLanguage(
				?string $langCode = null, ?string $languagePath = null, bool $overwrite = true,
				bool $useDefault = true, $callbacks = []
			): void
			{
			}
		};

		$migration = new LegacyPermissionsMigration($this->container, $bare);

		$this->assertSame('All sites – viewers', $migration->groupTitle(SiteRole::VIEWER));
		$this->assertSame('All sites – managers', $migration->groupTitle(SiteRole::MANAGER));
	}

	public function testGroupTitlesLoadEnglishWhenNothingWasLoaded(): void
	{
		$fresh     = new Language($this->container);
		$migration = new LegacyPermissionsMigration($this->container, $fresh);

		$this->assertStringNotContainsString('PANOPTICON_', $migration->groupTitle(SiteRole::VIEWER));
		$this->assertNotSame('', $migration->groupTitle(SiteRole::MANAGER));
	}

	// ---- Idempotence and resuming ------------------------------------------------------------------------------

	public function testSecondRunChangesNothing(): void
	{
		$g = $this->legacyGroup(['panopticon.admin']);
		$u = $this->legacyUser($this->params(['view' => true, 'addown' => true]));
		$this->migrate();

		$record = $this->getRecord();
		$groups = $this->group($g);
		$params = $this->userParams($u);
		$count  = $this->countGroups();

		$this->migrate();

		$this->assertSame($record, $this->getRecord());
		$this->assertEquals($groups, $this->group($g));
		$this->assertSame($params, $this->userParams($u));
		$this->assertSame($count, $this->countGroups());
	}

	public function testRecordIsNotWrittenWhenNothingNeedsRecording(): void
	{
		$this->legacyUser($this->params(['view' => false]));
		$this->migrate();

		$this->assertNull($this->getRecord());
	}

	public function testResumeAfterAHalfFinishedRun(): void
	{
		// The first run recorded two users and created both groups, then stopped before converting anyone.
		$this->legacyUser($this->params(['view' => true]));
		$this->legacyUser($this->params(['run' => true]));
		$this->migrate();
		$viewers  = $this->allSitesGroupId('viewers');
		$managers = $this->allSitesGroupId('managers');

		// Simulate the crash: one user back to unconverted, the viewers group deleted
		$late = $this->legacyUser($this->params(['view' => true]));
		$db   = $this->container->db;
		$db->setQuery(
			'DELETE FROM ' . $db->quoteName('#__groups') . ' WHERE ' . $db->quoteName('id') . ' = ' . $viewers
		)->execute();

		$this->migrate();

		$newViewers = $this->allSitesGroupId('viewers');
		$this->assertNotSame($viewers, $newViewers);
		$this->assertNotNull($this->group($newViewers));
		$this->assertSame($managers, $this->allSitesGroupId('managers'));
		$this->assertSame([$newViewers], $this->userParams($late)['usergroups']);
		$this->assertNotNull($this->entryFor($late));
	}

	public function testResumeKeepsAnExistingRecordAndGroups(): void
	{
		$existing = $this->legacyGroup([], 'Existing viewers');
		$db       = $this->container->db;
		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__groups') . ' SET ' . $db->quoteName('role') . ' = ' . $db->quote('viewer')
			. ', ' . $db->quoteName('all_sites') . ' = 1 WHERE ' . $db->quoteName('id') . ' = ' . $existing
		)->execute();
		$this->setRecord([
			'viewers_group_id' => $existing, 'managers_group_id' => null, 'users' => [], 'groups' => [],
			'created_on' => '2026-01-01 00:00:00', 'dismissed' => true,
		]);
		$count = $this->countGroups();

		$u = $this->legacyUser($this->params(['view' => true]));
		$this->migrate();

		$this->assertSame($count, $this->countGroups());
		$this->assertSame($existing, $this->allSitesGroupId('viewers'));
		$this->assertSame([$existing], $this->userParams($u)['usergroups']);
		$this->assertSame('2026-01-01 00:00:00', $this->getRecord()['created_on']);
	}

	public function testDismissedFlipsBackOnlyWhenARunAddsEntries(): void
	{
		$this->legacyUser($this->params(['view' => true]));
		$this->migrate();

		$record              = $this->getRecord();
		$record['dismissed'] = true;
		$this->setRecord($record);

		$this->migrate();
		$this->assertTrue($this->getRecord()['dismissed']);

		$this->legacyUser($this->params(['addown' => true]));
		$this->migrate();
		$this->assertFalse($this->getRecord()['dismissed']);
	}

	public function testInvalidParametersJsonDoesNotBreakTheRun(): void
	{
		$user = $this->createUser();
		$db   = $this->container->db;
		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__users') . ' SET ' . $db->quoteName('parameters') . ' = '
			. $db->quote('not json panopticon') . ' WHERE ' . $db->quoteName('id') . ' = ' . (int) $user->getId()
		)->execute();

		$this->migrate();

		$this->assertTrue(true);
	}
}
