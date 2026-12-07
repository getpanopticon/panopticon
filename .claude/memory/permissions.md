# Permissions: what each one means

Do not change what a privilege means, or what an action needs, without asking the maintainer.

This describes what the code does now. Version 2.6.0 replaces this model: see `permissions-2.6.0.md`, and read it before
any work on permissions which is meant to last past 2.6.0.

**Decided** below means the maintainer confirmed the rule (2026-12-07). **Current** means it is only what the code does
today: follow it, but do not cite it as intended, and ask when it gets in the way.

**Why:** the meanings were never written down, so different pages, the API and tasks each guessed. Actions accepted the
wrong privilege, Self-Manage worked on other people's sites, users could grant themselves privileges, and the task API
could reach other sites and server files.

**How to apply:** find the action below and use the same check. For an action which is not listed, ask, then add it.

## The privileges

Valid names: `super`, `admin`, `view`, `run`, `addown`, `editown` (prefixed `panopticon.`). There is no `read`.

| Privilege | UI name        | Means                                      | Granted                |
|-----------|----------------|--------------------------------------------|------------------------|
| `super`   | Superuser      | Everything, including application settings | globally               |
| `admin`   | Administration | (Re)configuring a site                     | globally or by a group |
| `view`    | View           | Seeing a site                              | globally or by a group |
| `run`     | Execute        | Scheduling updates, taking backups, etc.   | globally or by a group |
| `addown`  | Add Own        | Adding sites, which the user then owns     | globally               |
| `editown` | Self-Manage    | See below                                  | globally               |

- Only `super` implies other privileges. **`admin` does not include `run`**, nor the other way around.
- The UI name was "Edit Own" up to 2.5.0. The identifier stays `panopticon.editown`: it is stored in user records and
  used by CLI scripts and API clients.
- **Self-Manage** applies only to sites the user created (`created_by`), and only if they hold the privilege. On those sites
  it allows **editing the site** and includes **`view`** and **`run`**. It does not include `admin`, so no deleting, publishing or
  unpublishing, also not through the edit form or the site payload of the API. It gives nothing on anyone else's site. (Stored data may grant it through a group; same limits.)
- Decided: a site's **creator** may always see it, with or without `view`. Otherwise someone with Add Own would have to
  ask an administrator for View on each site they add, before carrying on. Do not "fix" this.
  This is reading only (`canReadSite()`): without Self-Manage, reloading its information still takes `view`.
- Global privileges apply to every site; group privileges only to the sites the group is attached to.

## Checking

- Per site: `$user->authorise('panopticon.<priv>', $site)`. It already handles `super`, groups, and Self-Manage including
  `view` and `run`; never add `|| editown` next to those checks.
- `$user->getPrivilege()` only looks at global privileges. Use it alone only when there is no site (e.g. adding one), or
  when the rule says "global".
- To read: `$user->canReadSite($site)` (API: `getReadableSite()`).

## What each action needs

| Action | Needs | Status | Enforced by |
|---|---|---|---|
| Schedule, cancel or reset CMS and extension updates; fix the core update site | `run` | Decided | `ACLTrait`, `Coreupdates`, `Extupdates`, API and MCP |
| Take a backup, run the file scanner, check core files | `run` | Decided | `ACLTrait`, the integration traits |
| Scheduled task pages of a site (backups, scans, checksums, summaries) | `run` | Decided | `*tasks` controllers, `SiteTaskGuardTrait` |
| Add or change a task through the API | `run` | Decided | `Api\V1\Task\Add`, `Modify` |
| Install extensions | `admin` **or** `run` | Decided | `Extensioninstall`, `Task\ExtensionInstall`, `guardTaskParams()` |
| Edit a site | `admin`, or Self-Manage | Decided | `Sites::canAddEditOrSave()`, `Api\V1\Site\Modify`, `Site::canEdit()` |
| Configure a site's automatic updates | as editing | Decided | same |
| Change a site's groups, Batch | global `admin` | Decided | `Sites::applySave()`, `Sites::batch()`, `Site::restoreGroups()` |
| Delete a site | `admin`, never through Self-Manage | Decided | `ACLTrait` (`sites` `*` default) |
| Read tasks through the API or MCP | `run`, like the web pages | Decided | `Api\V1\Task\Get`, `GetList`, MCP |
| See a task's `storage` (internal state, may hold secrets) | `admin` as well | Current | `Task::toApiArrayFor()` |
| Which task types non-super users may manage through the API | those confined to their site | Current | `guardTaskType()` |
| Application settings, users, groups, all tasks, reports, self-update | `super` | Current | `ACLTrait::$aclChecks` |
| Add a site | global `addown` or `admin` | Current | `ACLTrait`, `Api\V1\Site\Add` |
| Publish, unpublish a site, by any route | `admin`, never through Self-Manage | Decided | `ACLTrait`, `Sites::applySave()`, `Site::applyApiPayload()` |
| Delete or relink backups, Admin Tools actions other than a scan | `admin` | Current | `ACLTrait` (`sites` `*` default) |
| Reload site or extension information | `view`, which Self-Manage includes | Decided | `ACLTrait`, `Api\V1\Site\Refresh` |
| Read and set download keys, web and API | as editing | Decided | `Sites::dlkey()`, `getEditableSite()` |
| Read a site's configuration and secrets in the API / MCP | `admin` | Current | `SiteSecretsFilter` |

Current: notification emails about a site go to those with `admin` or Self-Manage
(`Library\Notification\RecipientResolver`).

Related: `security-self-review.md`, `task-params-authority.md`.
