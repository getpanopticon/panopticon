# Browser tests (Playwright)

Real Chromium driving a throwaway copy of the **working tree** (Apache 2.4 + PHP-FPM, built the way `tests/WebServer`
builds it, plus an ephemeral MySQL / MariaDB). They cover what PHPUnit cannot: the `fetch()`-driven actions of the site
page (GitHub #1106, tracked by #1107), and that every main view opens without a PHP error or a JavaScript error.

```bash
composer test:browser                           # PHP 8.4, MySQL 8.0
composer test:browser -- --matrix               # floor / middle / ceiling pairs, one after the other
composer test:browser -- --php=8.3 --db=mariadb:11.8 --grep=smoke
phing test-browser
```

Not part of `composer test` or `phing test`: it builds an image and takes minutes.

## Where it runs

`run.sh` sources `../buildfiles/docker/e2e/remote.sh`: with `e2e.docker.host` (or `--host=NAME`) configured, the whole
run happens on the test host and the results come back to `tests/browser/remote-results/`; otherwise, or when the host
cannot be used, it runs on this machine. Secrets are never involved: the admin password is a throwaway literal.

Requirements: Docker with Compose v2, `node`, `curl`, and `../buildfiles` with `npm install` done in it. The browser
is installed by `node ../buildfiles/playwright/run.mjs install`, which `run.sh` calls.

## What is in here

| Path | Purpose |
|------|---------|
| `run.sh` | Orchestrator: stack up, collector probe, Playwright, notice report, teardown. `--help` lists the options. |
| `docker/compose.yml`, `docker/Dockerfile.php` | The stack. The Dockerfile differs from `tests/WebServer/docker/Dockerfile.fpm` only in taking the vhost and entrypoint from an additional build context, because the root `.dockerignore` excludes `/tests`. |
| `docker/e2e-prepend.php`, `e2e.ini`, `notices-report.php`, `e2e-probe.php` | PHP notice collector (see below). |
| `fixtures.mjs` | `sql()`, `cli()`, `provision()`, `resetSites()`, `login()`, `watchPage()`. |
| `specs/setup.spec.mjs` | Provisions users and sites, logs in, saves `.auth/admin.json`. |
| `specs/site-actions.spec.mjs` | No navigation, toasts, sticky error toasts, busy state, double click, network failures. |
| `specs/site-state.spec.mjs` | Filters, search text and collapsed cards across a section re-render. |
| `specs/site-links.spec.mjs` | Edit, notes, frontend/backend links; the view-only user. |
| `specs/smoke.spec.mjs` | Opens every view found in `src/View/*/Html.php`; `overrides` gives a reason for each exception. |

## Fixtures

State is set up programmatically, never by clicking. Users and groups go through the application's CLI (`user:add`,
`group:add`); the site records are inserted with SQL because their `config` JSON is what the site page renders. Both
sites point at `http://panopticon-e2e.invalid/` (never resolves), so an action which contacts the remote fails fast. The
Joomla site is visible to the `e2eviewer` user through a Viewer group; the WordPress site is not.
`resetSites()` puts the sites back (config, tasks, update queue) before specs which change them.

Not seeded: Akeeba Backup and Admin Tools information (needs a live remote), so those sections show "not found" and
`view=backuptasks` / `view=overrides` are skipped in the smoke spec.

## PHP notices

`auto_prepend_file` loads `docker/e2e-prepend.php`, which appends every notice, warning and deprecation (with request URI
and stack trace) to `/e2e-log/notices.jsonl` in the php container. It re-installs its handler from an autoloader in case
the application replaces it. `run.sh` requests `e2e-probe.php` before the tests and warns loudly if the probe was not
recorded. After the tests `notices-report.php` writes `notices-report.md`, grouped OURS (raised in application code),
CALLED (raised in `vendor/` with our code in the stack, which includes compiled templates) and EXTERNAL. They never fail
the run. The raw log, the report and the server logs are kept under `results/<php>-<db>/`.

## Known bugs, marked `test.fail()`

A spec which exposes a product bug is marked `test.fail()` with a comment naming the bug, so the run stays green; remove
the marker when the bug is fixed. Each is listed in `.claude/memory/browser-tests.md`.
