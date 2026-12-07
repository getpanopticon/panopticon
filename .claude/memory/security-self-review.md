# Security self-review

When creating a new feature or improving an existing one in Panopticon, apply this repo's security conventions, then self-evaluate the code I touched for the two vulnerability classes audited in the `security/authz-csrf-audit` work.

**Why:** Panopticon is multi-user with per-site privileges; the common defects here are missing anti-CSRF checks and authentication-vs-authority bugs (IDOR / missing / inverted / wrong-object privilege checks). A prior audit found several (Apitokens IDOR, Coreupdates inverted check, Sites batch, Logs/Phpinfo/Usagestats/Reports missing authz, Selfupdate CSRF).

**How to apply:**
- **CSRF:** every state-changing controller task must call `$this->csrfProtection()`. AWF `DataController` self-protects standard CRUD tasks; raw `Controller` subclasses and any *custom* tasks on a `DataController` must call it themselves. GET links that trigger a protected task must carry the token (`&<token>=1` alt form, or `token=<value>`).
- **Authority:** a controller must `use ACLTrait` + override `execute()` to call `$this->aclCheck($task)` — there is no central ACL. `$aclChecks` task keys MUST be lower-case (`hasAccess()` lower-cases the task). The per-site ACL block only applies to the `sites`/`site` views; other views get a *global* privilege check, so per-site enforcement for them must be done in-controller via `$user->authorise('panopticon.<priv>', $site)`. Verify the object being authorised is the real target (watch `id` vs `site_id`). Valid privileges: `super, admin, run, view, addown, editown` — there is **no `read`**. A logged-in check alone is never sufficient authority.
- **Edit Own:** it needs the privilege **and** the user having created the site. `$user->authorise('panopticon.editown', $site)` checks both; `getPrivilege('panopticon.editown')` checks only the former, so use it alone only where there is no site yet (e.g. adding one).
- **Loading by ID:** AWF `DataModel::find()` ignores `where()` filters, so filtering the model in `getModel()` does **not** confine `edit`/`save`/`remove`/`publish`/`copy` to those records. Check the requested IDs themselves, e.g. `SiteTaskGuardTrait`.
- **Every ID:** authorise each ID a task can act on, not one of them. `DataController` prefers `cid` over `id`, and `$this->input->get` (the URL alone) can differ from `$this->input` (form data wins). `ACLTrait::hasAccessToSites()` covers all three for the `sites` view.
- **Which privilege:** scheduling updates, taking backups, running scans and managing a site's scheduled tasks need `run`; `admin` is for (re)configuring; `editown` only edits the user's own site. Neither `admin` nor `editown` stands in for `run`. Hide the matching buttons with the view's `canRun`.
- **Site groups** grant privileges on the site: only global `admin` may change them (form, API, Batch). Any new path writing site config from request data must call `Site::restoreGroups()` for everyone else.
- **Reading a site in the API / MCP:** use `getReadableSite()` (`view` or creator; read-only data only). Without `admin` on the site, never return its configuration or extension records except through `SiteSecretsFilter`, whose allow-lists decide what is public.
- After finishing the work, run a **self-evaluation** over the touched files for these issues. Prefer launching a subagent (Opus model, medium/high thinking effort) to review.
- If any security issue is found, **notify me immediately** with its existence and severity, and offer to fix it. Do not bury it in a summary.

## Not a finding: Admin Tools secret word in the admin login link

The admin login link (`Site::getAdminUrl()`) shown to users with `view` on a site contains the Admin Tools secret word.
This is intended.

**Why:** whoever is authorised to view a site is authorised to visit its backend, so they already know the secret word.

**How to apply:** do not report it as a security issue, and do not hide the link or the word from `view` users. This is
about that link only; it does not change what `SiteSecretsFilter` removes from API and MCP responses.

Related: `list-view-conventions.md`, `task-params-authority.md`.
