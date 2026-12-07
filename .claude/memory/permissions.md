# Permissions

Do not change who may do what without asking the maintainer. The model below was decided on 2026-12-07 (gh-1131) and
ships in 2.6.0. Do not reopen a decision here without asking.

**Why:** 2.5.x had six independent privileges, three of them grantable globally or through a group, plus special rules
for a site's creator, which made combinations nobody could reason about. Most permission fixes made for 2.6.0 were one
page, the API or a task deciding differently from another.

**How to apply:** read this file before writing any privilege check, or any action, button or API route which needs
one. Ask the policy (see "Checking"); never test group membership or flags by hand.

## The model

There are two levels of access to a site: **view** and **manage**. Manage includes view. Access only adds up: no
denials, no partial grants.

| Action                                                                           | Superuser | Self-serve | Viewer group | Manager group |
|----------------------------------------------------------------------------------|-----------|------------|--------------|---------------|
| Configuration, users, groups, mail templates, logs, all scheduled tasks, update  | yes       |            |              |               |
| See a site, its extensions and Site Reports; reload its information             | all       | own sites  | group's      | group's       |
| Edit a site; updates, backups, scans, its scheduled tasks, ext. install, DL keys | all       | own sites  |              | group's       |
| Delete a site                                                                    | all       | own sites  |              | group's       |
| Publish or unpublish a site                                                      | all       |            |              | group's       |
| Add a site                                                                       | yes       | yes        |              |               |
| Change a site's groups or owner (also through Batch)                             | yes       |            |              |               |

- **Superuser** (`panopticon.super`, stored at `$.acl.panopticon.super` in `#__users.parameters`): everything.
- **Self-serve** (`panopticon.selfserve`, `$.acl.panopticon.selfserve`): may add sites and manage the sites they created
  (`#__sites.created_by`), except publishing and unpublishing them. "Own sites" needs the flag **and** ownership.
- **Group role**: `#__groups.role` is `none`, `viewer` or `manager` (`SiteRole`; NULL only until the upgrade migration
  has run). It applies to members on the sites attached to the group (`$.config.groups` of the site) **or** on every
  site if the group's `all_sites` is on. A group with role `none` gives no access; it still organises sites, selects
  email recipients, sets API token limits and MCP tool restrictions, and can be the registration default group.
- Managers cannot add sites; Viewers cannot do anything but look and reload.
- The only global privilege flags are `super` and `selfserve`. `tests/Integration/Permissions/AccessMatrix.php` is the
  single source of truth for who may do what: 73 hand-written rows, user kind x ownership x group role x action. Add a
  row there when you add an action; never edit a row to make a test pass.

## Decisions and their reasons (do not "fix" them)

1. **The role is on the group**, not on each membership. Reason: the upgrade then maps a group's old switches to one
   role. A client's viewers and managers are two groups, both attached to its sites.
2. **Only Superusers change a site's groups or owner**, Batch included. Reason: otherwise one manager could lock the
   other managers out of a site, very likely by accident.
3. **Self-serve users may delete their sites, but not publish or unpublish them.** Reason: publishing affects server
   resources; a Superuser who unpublishes a misbehaving site must not be undone by its owner. Deleting lets an owner
   drop a site they handed over, without a Superuser.
4. **Creating a site gives no access without the Self-serve flag.** Reason: the intent of the old setups which allowed
   it is unknowable. This ended the 2.5.x "the creator may always see it" rule; do not bring it back.
5. **Groups can apply to all sites.** Reason: agency staff who are not the owner can manage every site without becoming
   Superusers. It is an option of any group, because a group has one role.
6. **Viewers may reload a site's information.** Reason: not a privileged operation; viewers know when a site changed.
7. **Managers cannot add sites.** Reason: managing and adding are different jobs; adding makes the server request
   URLs of the user's choosing.
8. **Reports are open to everyone who can view the site**, limited to those sites. Reason: a client in a viewer group
   gets a live picture of the work done. Reports without a site (`default_misc_action`) stay Superuser-only.
9. **Site emails** go to one audience: Superusers (only if `superuser_site_emails` is on, default on; `.env`
   `PANOPTICON_SUPERUSER_SITE_EMAILS`), members of Viewer/Manager groups of the site whose `site_emails` is on, and the
   site's Self-serve owner; plus the explicit email groups and `recipient_id`. A new group's `site_emails` defaults to
   its role (Manager yes, Viewer and none no); a role-none group never gives emails whatever `site_emails` says.
   System emails (self-update found, registration awaiting approval) go to all Superusers regardless of the switch.
   Reason: a self-service service wants only owners emailed and its Superuser not flooded; an agency may want clients
   emailed. Panopticon cannot know, so each group chooses.
10. **A group which had only Execute, or only Administration, became a Manager group.** 2.6.0 deliberately has no role
    which can act on a site without being able to configure it: it made no sense. The documentation says so.
11. **Edit Own without Add Own got nothing on upgrade**, and Add Own alone got nothing (decisions 4 and 11): a
    Superuser decides. Making them Self-serve would quietly let them add sites.
12. **Global Administrators became managers of all sites, not Self-serve** (decision 7). Superusers converted by the
    migration only lose their old keys; they are not put in the All-sites groups and not made Self-serve.
13. **The security options which named "Administrators"** (`mfa_admin`, `passkey_login_force_admin`, `pwreset_admin`)
    mean **Managers**: members of any group whose role is Manager, all-sites groups included. Config keys and `.env`
    names are unchanged; no config migration was needed.
14. **Connection Doctor access** (`connection_doctor_access`) is `super`, `manager` (default) or `selfserve`. Stored
    legacy values keep working when read: `admin` is `manager`, `own` is `selfserve`, anything unknown is `manager`
    (`AccessPolicy::normaliseConnectionDoctorMode()`). Reason: `config.php` and `.env` files cannot all be rewritten.

## Checking

- One policy answers both PHP and SQL, so they cannot drift: `Library\Permissions\AccessPolicy`, `$container->accessPolicy`.
  The `User` wrappers are thin: `isSuperUser()`, `isSelfServe()`, `canAddSites()`, `canViewSite()`, `canManageSite()`,
  `canPublishSite()`, `canChangeSiteGroupsOrOwner()`, `canManageAnySite()`, `isInManagerGroup()`. Site arguments take a
  `Site` or an ID. Never write `|| isSelfServe()` next to them.
- Lists, reports and counters: `AccessPolicy::scopeSites($query, $user, SiteRole::VIEWER|MANAGER, $alias)` (a minimum
  of NONE is treated as VIEWER). There is no model alias for `#__sites`: pass the alias you used.
- Email audiences: `AccessPolicy::siteAudienceUserIds()` and `RecipientResolver`; the per-group rule is
  `Groups::siteEmailsFor()`. `superuserCondition()` / `superuserIds()` match the stored flag as `true`, `1` and `"1"`.
- ACL tokens in controllers' `$aclChecks` (`ACLTrait`): `super`, `addsites`, `view`, `manage`, `publish`; `manageany`
  in the menu. `'#'` (any logged-in user) is true only for Superusers; that is on purpose (`ReadOnlyConfigTest`).
- API and MCP: `getSiteWithPermission($id, 'view'|'manage')` accepts only those two (anything else throws
  `LogicException`); `getReadableSite()` is view, `getEditableSite()` is manage. The `enabled` flag needs
  `canPublishSite()` (on Add, only a Superuser may send `enabled: false`); groups need
  `canChangeSiteGroupsOrOwner()`. A task's `storage` is shown only to Superusers and those who manage its site
  (`Task::toApiArrayFor()`). Without manage access never return a site's configuration except through
  `SiteSecretsFilter`.
- View templates still call the flag `canRun`; it now means `canManageSite()`.
- An action on a site ID which does not exist is refused by the ACL (`AccessDenied`), even for a Superuser; the AJAX
  path answers HTTP 500.
- Checking membership in a Manager group without a site: `isInManagerGroup()` (false for a Superuser in no such group).

## Removed names

`panopticon.view`, `.run`, `.admin`, `.addown`, `.editown` and the methods `User::authorise()`, `User::canReadSite()`,
`getGroupPrivileges()` and `Groups::setPrivileges()/getPrivileges()` no longer exist. Their data is converted on upgrade.
`Groups::normalisePrivileges()` remains for the migration alone, which reads the old `#__groups.privileges` column with it;
nothing else may read that column. `Library\Permissions\RemovedPrivileges` lists the names and their replacements: `User::getPrivilege()`
returns false for a removed name, for everybody including Superusers, and logs one warning naming the replacement; the
CLI refuses them with an error. The architecture scan `tests/Unit/Architecture/RemovedPrivilegeNamesTest.php` fails the
build if code outside its allow-list mentions one; `tests/Integration/Permissions/StaleLegacyDataTest.php` covers old data.

**Why:** old names must fail closed, never grant: a script written for 2.5.x which still asks for `panopticon.admin`
gets "no", not "yes".

**How to apply:** never add an alias for an old name. New code that needs a replacement uses the policy, not a flag.

## The upgrade migration

`Library\Permissions\LegacyPermissionsMigration` converts users and groups. It runs on every upgrade route (self-update,
Docker, CLI) through `Setup::runPostSchemaMigrations(Container)`, is idempotent, and leaves a record in `#__akeeba_common`
(key `permissions_migration_260`) listing, per user, what they had and what they have now. A clean install has no record.
It creates "All sites – viewers" and "All sites – managers" (en dash; titles from language strings) only if someone needs
them. Mapping: `super` stays; `addown`+`editown` become Self-serve; either alone gives nothing; global `view` joins the
viewers group; global `run`/`admin` join the managers group; a group with `view` only is a viewer, with `run` and/or
`admin` a manager, with nothing role none. The record drives the dashboard notice for Superusers
(`ViewTemplates/Main/permissions_upgrade.blade.php`, task `main.dismissPermissionsNotice`, `['super']`, CSRF) which links
to the wiki page `Permissions-in-Panopticon-2.6.0`; keep that page name.

## Things the code does not say

- AWF's `Privilege::getPrivilege()` **remembers unknown names** and `onBeforeSave()` writes them back to the user's
  parameters, so reading a removed name would have re-stored it. `Application\UserPrivileges` overrides it: unknown
  names get the default and are never stored. Do not drop that override.
- `User::getPrivilege()` is true for every name when the user is a Superuser, unknown names included; only the removed
  names are false for them too.
- Tests which commit (the task queue on the CMS-update path) leak rows the transaction rollback cannot undo. A matrix
  test which can commit must call `AccessFixtures::purgeCommittedAccessFixtures()` from `tearDown()` (it deletes "Access
  site %" / "Access group %" rows). Tests which swap the Application must restore it in `tearDown()`, or the language
  leaks into later tests.
- Web input already strips tags from names and usernames; escaping them in templates is defence in depth, and still
  required.

Related: `security-self-review.md`, `task-params-authority.md`, `testing.md`.
