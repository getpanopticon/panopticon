<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

/** @var \Akeeba\Panopticon\View\Main\Html $this */

defined('AKEEBA') || die;

// Superusers only, and only while there is an undismissed upgrade record.
if (empty($this->permissionsNotice) || !$this->container->userManager->getUser()->isSuperUser())
{
	return;
}

$lang      = $this->getLanguage();
$notice    = $this->permissionsNotice;
$titles    = $this->permissionsNoticeGroupTitles;
$existing  = $this->permissionsNoticeExistingUsers;
$oldNames  = [
	'admin'   => 'PANOPTICON_MAIN_PERMNOTICE_OLD_ADMIN',
	'view'    => 'PANOPTICON_MAIN_PERMNOTICE_OLD_VIEW',
	'run'     => 'PANOPTICON_MAIN_PERMNOTICE_OLD_RUN',
	'addown'  => 'PANOPTICON_MAIN_PERMNOTICE_OLD_ADDOWN',
	'editown' => 'PANOPTICON_MAIN_PERMNOTICE_OLD_EDITOWN',
];
$todoKeys  = [
	'addown_only'   => 'PANOPTICON_MAIN_PERMNOTICE_TODO_ADDOWN_ONLY',
	'editown_only'  => 'PANOPTICON_MAIN_PERMNOTICE_TODO_EDITOWN_ONLY',
	'admin_no_add'  => 'PANOPTICON_MAIN_PERMNOTICE_TODO_ADMIN_NO_ADD',
	'group_widened' => 'PANOPTICON_MAIN_PERMNOTICE_TODO_GROUP_WIDENED',
];
$roleKeys  = [
	'viewer'  => 'PANOPTICON_GROUPS_ROLE_VIEWER',
	'manager' => 'PANOPTICON_GROUPS_ROLE_MANAGER',
	'none'    => 'PANOPTICON_GROUPS_ROLE_NONE',
];

/**
 * Translates a list of old privilege names. The result is plain text: escape it on output.
 */
$oldList = function (array $before) use ($lang, $oldNames): string
{
	$names = [];

	foreach ($before as $name)
	{
		$names[] = isset($oldNames[$name]) ? $lang->text($oldNames[$name]) : (string) $name;
	}

	return $names ? implode(', ', $names) : $lang->text('PANOPTICON_MAIN_PERMNOTICE_NOTHING');
};

/**
 * What the user has now, as plain text. Escape it on output.
 */
$nowList = function (array $after) use ($lang, $titles): array
{
	$parts = [];

	if (!empty($after['selfserve']))
	{
		$parts[] = $lang->text('PANOPTICON_PRIVILEGE_SELFSERVE');
	}

	$groupTitles = [];

	foreach ((array) ($after['groups'] ?? []) as $groupId)
	{
		$groupTitles[] = $titles[(int) $groupId] ?? ('#' . (int) $groupId);
	}

	if ($groupTitles)
	{
		$parts[] = $lang->sprintf('PANOPTICON_MAIN_PERMNOTICE_NOW_GROUPS', implode(', ', $groupTitles));
	}

	return $parts ?: [$lang->text('PANOPTICON_MAIN_PERMNOTICE_NOTHING')];
};

$users  = array_values((array) ($notice['users'] ?? []));
$groups = array_values((array) ($notice['groups'] ?? []));
?>
<div class="card border-info mb-3" id="permissionsUpgradeNotice">
    <h3 class="card-header h5 text-bg-info">
        <span class="fa fa-fw fa-user-shield" aria-hidden="true"></span>
        @lang('PANOPTICON_MAIN_PERMNOTICE_HEAD')
    </h3>
    <div class="card-body">
        <p>
            @sprintf('PANOPTICON_MAIN_PERMNOTICE_BODY', 'https://github.com/getpanopticon/panopticon/wiki/Permissions-in-Panopticon-2.6.0')
        </p>
        <p>
            @lang('PANOPTICON_MAIN_PERMNOTICE_REPORTS')
        </p>

        @if (count($users))
            <h4 class="h6">@lang('PANOPTICON_MAIN_PERMNOTICE_USERS_HEAD')</h4>
            <div class="table-responsive">
                <table class="table table-sm table-striped align-middle">
                    <thead>
                    <tr>
                        <th>@lang('PANOPTICON_MAIN_PERMNOTICE_TH_USER')</th>
                        <th>@lang('PANOPTICON_MAIN_PERMNOTICE_TH_BEFORE')</th>
                        <th>@lang('PANOPTICON_MAIN_PERMNOTICE_TH_NOW')</th>
                        <th>@lang('PANOPTICON_MAIN_PERMNOTICE_TH_TODO')</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($users as $entry)
                        <?php
                        $userId  = (int) ($entry['id'] ?? 0);
                        $actions = (array) ($entry['actions'] ?? [($entry['action'] ?? 'none')]);
                        ?>
                        <tr>
                            <td>
                                @if (in_array($userId, $existing, true))
                                    <a href="@route(sprintf('index.php?view=users&task=edit&id=%d', $userId))">
                                        {{{ (string) ($entry['name'] ?? '') }}}
                                    </a>
                                @else
                                    {{{ (string) ($entry['name'] ?? '') }}}
                                @endif
                                <div class="small text-muted">{{{ (string) ($entry['username'] ?? '') }}}</div>
                            </td>
                            <td>{{{ $oldList((array) ($entry['before'] ?? [])) }}}</td>
                            <td>
                                @foreach ($nowList((array) ($entry['after'] ?? [])) as $part)
                                    <div>{{{ $part }}}</div>
                                @endforeach
                            </td>
                            <td>
                                @foreach ($actions as $action)
                                    @if (isset($todoKeys[$action]))
                                        <div>@lang($todoKeys[$action])</div>
                                    @endif
                                @endforeach
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if (count($groups))
            <h4 class="h6">@lang('PANOPTICON_MAIN_PERMNOTICE_GROUPS_HEAD')</h4>
            <div class="table-responsive">
                <table class="table table-sm table-striped align-middle">
                    <thead>
                    <tr>
                        <th>@lang('PANOPTICON_MAIN_PERMNOTICE_TH_GROUP')</th>
                        <th>@lang('PANOPTICON_MAIN_PERMNOTICE_TH_BEFORE')</th>
                        <th>@lang('PANOPTICON_MAIN_PERMNOTICE_TH_NOW')</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($groups as $entry)
                        <?php $role = (string) ($entry['role'] ?? 'manager'); ?>
                        <tr>
                            <td>{{{ (string) ($entry['title'] ?? '') }}}</td>
                            <td>{{{ $oldList((array) ($entry['before'] ?? [])) }}}</td>
                            <td>{{{ $lang->text($roleKeys[$role] ?? 'PANOPTICON_GROUPS_ROLE_MANAGER') }}}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <form action="@route('index.php?view=main&task=dismissPermissionsNotice')" method="post">
            <input type="hidden" name="token" value="@token()">
            <button type="submit" class="btn btn-primary">
                <span class="fa fa-fw fa-check" aria-hidden="true"></span>
                @lang('PANOPTICON_MAIN_PERMNOTICE_BTN_DISMISS')
            </button>
        </form>
    </div>
</div>
