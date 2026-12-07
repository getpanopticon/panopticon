# Task params authority

Task `params` are stored data, written by whoever created the task. A task type that acts on sites or users named in its
params must not trust them.

## The two layers (gh-1089)

1. **Creation, JSON API:** `AbstractApiHandler::guardTaskParams()`, called by `Api\V1\Task\Add` and `Modify`. Non-super
   users must be able to manage (`canManageSite()`) the task's site and every ID in `params.sites`, and `initiating_user` is
   overwritten with the caller's ID. Super users are unrestricted.
2. **Execution, in the task:** `ExtensionInstall` re-checks, per site, that `initiating_user` may manage the site
   (`canManageSite()`; the same rule as `Controller\Extensioninstall`, see `userMayInstallOnSite()`, which uses the access policy). A site that fails is
   marked `failed` in the results and skipped. An `initiating_user` of 0 or missing is a system task and is trusted.

**Why:** the API used to store `params` as NULL, so they never took effect. Fixing that made API-supplied `sites`, `url`
and `initiating_user` live and opened a privilege escalation for non-super site managers. The task-level re-check is what
still protects you if some creation route skips the guard.

**How to apply:** when adding a task type that takes site IDs or a user from its params, put a per-site check like
`userMayInstallOnSite()` in the task, and make `guardTaskParams()` validate the new key if it selects sites.

**Server paths:** `params.file` of `extensioninstall` is sent to the sites and deleted afterwards. The API refuses it from
non-super users, and the task only accepts files inside `APATH_CACHE/extension_install`. Never act on a path from task
params without confining it to the folder your own code writes to.

**Task types:** non-super users may only add or change the types listed in `guardTaskType()`, which act on the task's own
site. Directors, refreshers and system tasks take their sites from `params.ids` (all sites when empty) or act on
Panopticon itself. Add a new type to that list only if it cannot reach beyond `site_id`.

## Decided on purpose

- `Task\Modify` guards the **stored** params too when the request sends none: re-enabling or rescheduling a task runs
  them just the same.
- `guardTaskParams()` forces `initiating_user` only when `sites` or `initiating_user` is present. Forcing it for every
  non-super payload adds nothing: without `sites`, `extensioninstall` does nothing, and a future parameter with another
  name would bypass it anyway.
- "`initiating_user` 0 means system task" is a fail-open default. Only super users can create such a task, and anyone else
  changing it replaces the 0 with their own ID. A server-side system-task marker (a new DB column) was judged disproportionate.

## Tests

`tests/Integration/Api/V1/Tasks/ParamsAuthorityTest.php` and `tests/Integration/Task/ExtensionInstallAuthorityTest.php`
build a real non-super site Manager through a group with the Manager role and two sites (`tests/Integration/AccessFixtures.php`). Copy their fixtures.
