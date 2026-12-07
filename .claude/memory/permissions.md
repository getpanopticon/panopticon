# Permissions: what each one means

Do not change what a privilege means, or what an action needs, without asking the maintainer.

**Decided** below means the maintainer confirmed the rule (2026-12-07). **Current** means it is only what the code does
today: follow it, but do not cite it as intended, and ask when it gets in the way.

**Why:** the meanings were never written down, so different pages, the API and tasks each guessed. Actions accepted the
wrong privilege, Edit Own worked on other people's sites, users could grant themselves privileges, and the task API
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
| `editown` | Edit Own       | See below                                  | globally               |

- Only `super` implies other privileges. **`admin` does not include `run`**, nor the other way around.
- **Edit Own** applies only to sites the user created (`created_by`), and only if they hold the privilege. On those sites
  it allows **editing the site** and includes **`run`**. It does not include `admin`, so no deleting, publishing or
  unpublishing. It gives nothing on anyone else's site. (Stored data may grant it through a group; same limits.)
- Current: a site's **creator** may always read it, with or without `view`.
- Global privileges apply to every site; group privileges only to the sites the group is attached to.

## Checking

- Per site: `$user->authorise('panopticon.<priv>', $site)`. It already handles `super`, groups, and Edit Own including
  `run`; never add `|| editown` next to a `run` check.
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
| Edit a site | `admin`, or Edit Own | Decided | `Sites::canAddEditOrSave()`, `Api\V1\Site\Modify`, `Site::canEdit()` |
| Configure a site's automatic updates | as editing | Decided | same |
| Change a site's groups, Batch | global `admin` | Decided | `Sites::applySave()`, `Sites::batch()`, `Site::restoreGroups()` |
| Delete a site | `admin`, never through Edit Own | Decided | `ACLTrait` (`sites` `*` default) |
| Which task types non-super users may manage through the API | those confined to their site | Current | `guardTaskType()` |
| Read tasks through the API or MCP | `admin` | Decided | `Api\V1\Task\Get`, `GetList` |
| Application settings, users, groups, all tasks, reports, self-update | `super` | Current | `ACLTrait::$aclChecks` |
| Add a site | global `addown` or `admin` | Current | `ACLTrait`, `Api\V1\Site\Add` |
| Publish, unpublish a site | `admin` | Current | `ACLTrait` (`sites` `*` default) |
| Delete or relink backups, Admin Tools actions other than a scan | `admin` | Current | `ACLTrait` (`sites` `*` default) |
| Reload site or extension information | `view` | Current | `ACLTrait`, `Api\V1\Site\Refresh` |
| Download keys | web: as editing; API: `admin` | Current | `Sites::dlkey()`, `Api\V1\Site\ExtensionDownloadKey*` |
| Read a site's configuration and secrets in the API / MCP | `admin` | Current | `SiteSecretsFilter` |

Current: notification emails about a site go to those with `admin` or Edit Own
(`Library\Notification\RecipientResolver`).

Related: `security-self-review.md`, `task-params-authority.md`.
