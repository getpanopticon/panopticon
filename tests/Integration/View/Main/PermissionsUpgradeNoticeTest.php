<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Main;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Controller\Main as MainController;
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\Permissions\LegacyPermissionsMigration;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\View\Main\Html as MainHtml;
use Awf\Application\ApplicationServiceProvider;

/**
 * The dashboard notice which tells Superusers whose access the 2.6.0 permissions upgrade changed.
 *
 * Every test writes (or deletes) the migration record itself: the suite bootstrap runs the migration outside any
 * transaction and may have left a record behind.
 */
class PermissionsUpgradeNoticeTest extends AbstractControllerIntegrationTestCase
{
	private const KEY = 'permissions_migration_260';

	protected function setUp(): void
	{
		parent::setUp();

		// The API tests leave a stub application in the shared container. Rendering the templates needs the real one.
		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}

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

	private function userEntry(int $id, string $name, string $username, array $actions, array $before = ['view']): array
	{
		return [
			'id'       => $id,
			'username' => $username,
			'name'     => $name,
			'before'   => $before,
			'after'    => ['selfserve' => false, 'groups' => []],
			'actions'  => $actions,
			'action'   => $actions[0],
		];
	}

	private function record(array $users, array $groups = [], bool $dismissed = false): array
	{
		return [
			'viewers_group_id'  => null,
			'managers_group_id' => null,
			'users'             => $users,
			'groups'            => $groups,
			'created_on'        => '2026-12-07 10:00:00',
			'dismissed'         => $dismissed,
		];
	}

	private function loginSuper(): int
	{
		$id = (int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId();
		$this->loginAs($id);

		return $id;
	}

	private function render(): string
	{
		$view = new MainHtml($this->container);
		$view->preparePermissionsNotice();

		return $view->loadAnyTemplate('Main/permissions_upgrade');
	}

	private function text(string $key): string
	{
		return $this->container->language->text($key);
	}

	public function testSuperuserSeesEveryUserRowWithEveryReason(): void
	{
		$this->loginSuper();
		$real = $this->createUser();

		$this->setRecord($this->record([
			$this->userEntry((int) $real->getId(), 'Alice Real', 'alice_real', ['addown_only'], ['addown']),
			$this->userEntry(900001, 'Bob Gone', 'bob_gone', ['editown_only'], ['editown']),
			$this->userEntry(900002, 'Carol', 'carol', ['admin_no_add', 'addown_only'], ['admin', 'addown']),
			$this->userEntry(900003, 'Dave', 'dave', ['group_widened'], []),
			$this->userEntry(900004, 'Erin', 'erin', ['none'], ['view']),
		], [
			['id' => 7, 'title' => 'Legacy group', 'before' => ['run'], 'role' => 'manager'],
		]));

		$html = $this->render();

		$this->assertStringContainsString('permissionsUpgradeNotice', $html);

		foreach (['Alice Real', 'alice_real', 'Bob Gone', 'bob_gone', 'Carol', 'Dave', 'Erin', 'Legacy group'] as $needle)
		{
			$this->assertStringContainsString($needle, $html);
		}

		$this->assertStringContainsString($this->text('PANOPTICON_MAIN_PERMNOTICE_TODO_ADDOWN_ONLY'), $html);
		$this->assertStringContainsString($this->text('PANOPTICON_MAIN_PERMNOTICE_TODO_EDITOWN_ONLY'), $html);
		$this->assertStringContainsString($this->text('PANOPTICON_MAIN_PERMNOTICE_TODO_GROUP_WIDENED'), $html);
		// Carol has two reasons: both are shown.
		$this->assertStringContainsString($this->text('PANOPTICON_MAIN_PERMNOTICE_TODO_ADMIN_NO_ADD'), $html);
		$this->assertStringContainsString($this->text('PANOPTICON_MAIN_PERMNOTICE_BTN_DISMISS'), $html);
		$this->assertStringContainsString('dismissPermissionsNotice', $html);
		$this->assertStringContainsString('Permissions-in-Panopticon-2.6.0', $html);
	}

	public function testUsersWhoStillExistLinkAndDeletedOnesDoNot(): void
	{
		$this->loginSuper();
		$real = $this->createUser();
		$id   = (int) $real->getId();

		$this->setRecord($this->record([
			$this->userEntry($id, 'Alice Real', 'alice_real', ['none']),
			$this->userEntry(900001, 'Bob Gone', 'bob_gone', ['none']),
		]));

		$html = $this->render();

		$this->assertMatchesRegularExpression('#<a href="[^"]*task=edit&(amp;)?id=' . $id . '"#', $html);
		$this->assertDoesNotMatchRegularExpression('#id=900001#', $html);
		$this->assertStringContainsString('Bob Gone', $html);
		$this->assertStringContainsString('bob_gone', $html);
	}

	public function testDismissedRecordShowsNothing(): void
	{
		$this->loginSuper();
		$this->setRecord($this->record([$this->userEntry(900001, 'Bob', 'bob', ['none'])], [], true));

		$this->assertStringNotContainsString('permissionsUpgradeNotice', $this->render());
	}

	public function testNoRecordOrEmptyRecordShowsNothing(): void
	{
		$this->loginSuper();

		$this->assertStringNotContainsString('permissionsUpgradeNotice', $this->render());

		$this->setRecord($this->record([]));

		$this->assertStringNotContainsString('permissionsUpgradeNotice', $this->render());
	}

	public function testNonSuperuserSeesNothing(): void
	{
		$this->loginAs((int) $this->createUser()->getId());
		$this->setRecord($this->record([$this->userEntry(900001, 'Bob', 'bob', ['none'])]));

		$this->assertStringNotContainsString('permissionsUpgradeNotice', $this->render());
		$this->assertStringNotContainsString('Bob', $this->render());
	}

	public function testNamesAreEscaped(): void
	{
		$this->loginSuper();
		$this->setRecord($this->record([
			$this->userEntry(900001, '<script>alert(1)</script>', '<b>evil</b>', ['none']),
		], [
			['id' => 7, 'title' => '<script>alert(2)</script>', 'before' => ['run'], 'role' => 'manager'],
		]));

		$html = $this->render();

		$this->assertStringNotContainsString('<script>', $html);
		$this->assertStringNotContainsString('<b>evil', $html);
		$this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
		$this->assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $html);
	}

	public function testGroupTitlesAreEscapedInTheNowColumn(): void
	{
		$this->loginSuper();
		$db = $this->container->db;
		$db->setQuery(
			'INSERT INTO ' . $db->quoteName('#__groups') . ' (' . $db->quoteName('title') . ',' . $db->quoteName('privileges')
			. ') VALUES (' . $db->quote('<i>grp</i>') . ',' . $db->quote('[]') . ')'
		)->execute();
		$groupId = (int) $db->insertid();

		$entry                   = $this->userEntry(900001, 'Bob', 'bob', ['none']);
		$entry['after']['groups'] = [$groupId];
		$this->setRecord($this->record([$entry]));

		$html = $this->render();

		$this->assertStringNotContainsString('<i>grp</i>', $html);
		$this->assertStringContainsString('&lt;i&gt;grp&lt;/i&gt;', $html);
	}

	public function testNoticeReappearsWhenARunAddsEntries(): void
	{
		$this->loginSuper();
		$this->setRecord($this->record([$this->userEntry(900001, 'Bob', 'bob', ['none'])], [], true));

		$this->assertStringNotContainsString('permissionsUpgradeNotice', $this->render());

		// A user with a legacy privilege is converted by a new run; the record is un-dismissed.
		$db = $this->container->db;
		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__users') . ' SET ' . $db->quoteName('parameters') . ' = ' . $db->quote('{}')
			. ' WHERE ' . $db->quoteName('parameters') . ' LIKE ' . $db->quote('%panopticon.view%')
		)->execute();
		$legacy = $this->createUser();
		$params = ['acl' => ['panopticon' => ['view' => true, 'addown' => true]]];
		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__users') . ' SET ' . $db->quoteName('parameters') . ' = ' . $db->quote(json_encode($params))
			. ' WHERE ' . $db->quoteName('id') . ' = ' . (int) $legacy->getId()
		)->execute();

		(new LegacyPermissionsMigration($this->container))->migrate();

		$this->assertFalse($this->getRecord()['dismissed']);
		$this->assertStringContainsString('permissionsUpgradeNotice', $this->render());
	}

	public function testDismissWithoutTokenIsRefused(): void
	{
		$this->loginSuper();
		$this->setRecord($this->record([$this->userEntry(900001, 'Bob', 'bob', ['none'])]));

		try
		{
			$this->dispatch(MainController::class, 'dismissPermissionsNotice', [], false);
			$this->fail('A missing token must be refused');
		}
		catch (\Exception $e)
		{
			$this->assertStringContainsString('Invalid security token', $e->getMessage());
		}

		$this->assertFalse($this->getRecord()['dismissed']);
	}

	public function testNonSuperuserCannotDismiss(): void
	{
		$this->loginAs((int) $this->createUser()->getId());
		$this->setRecord($this->record([$this->userEntry(900001, 'Bob', 'bob', ['none'])]));

		try
		{
			$this->dispatch(MainController::class, 'dismissPermissionsNotice');
			$this->fail('A non-Superuser must be refused');
		}
		catch (AccessDenied)
		{
			$this->addToAssertionCount(1);
		}

		$this->assertFalse($this->getRecord()['dismissed']);
	}

	public function testSuperuserWithTokenDismissesAndTheDataIsKept(): void
	{
		$this->loginSuper();
		$this->setRecord($this->record([$this->userEntry(900001, 'Bob', 'bob', ['none'])]));

		$this->dispatch(MainController::class, 'dismissPermissionsNotice');

		$record = $this->getRecord();

		$this->assertTrue($record['dismissed']);
		$this->assertCount(1, $record['users']);
		$this->assertStringNotContainsString('permissionsUpgradeNotice', $this->render());
	}
}
