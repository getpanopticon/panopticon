# Testing

PHPUnit suite in `tests/` — `composer test`, `composer test:unit`, `composer test:integration`.

New-installation release gate (setup wizard in a browser, all languages, PHP/DB edges): `composer test:install`, see `tests/Installation/README.md`.

Browser tests of the site page and every main view (Playwright, Docker): `composer test:browser`, see `browser-tests.md`.

Writing or debugging tests: see `tests/AGENTS.md` for the test database setup and the transaction constraints.

## PHPUnit missing from vendor/

When PHPUnit is not found at `vendor/bin/phpunit` or `vendor/phpunit/phpunit/phpunit`, it means `composer install --no-dev` was run (the default build action), which strips dev dependencies including PHPUnit.

**Fix:** Run `composer install` (without `--no-dev`) to restore dev dependencies before running tests.

**Why:** The production build uses `composer install --no-dev`, so PHPUnit will often be absent in the working copy. Never assume PHPUnit is present — check first, and install if missing.

**How to apply:** Before running tests, check for PHPUnit with `ls vendor/bin/phpunit 2>/dev/null`. If absent, run `composer install` first.

## Compiled Blade templates are cached by file mtime

The compiled template is reused while the `.blade.php` file's modification time is unchanged.

**Why:** reverting and restoring a template within the same second, e.g. a `git stash push` / `pop` for a red/green
run, leaves the stale compiled version in use, and the test result is misleading.

**How to apply:** after temporarily changing or restoring a `.blade.php` file for a test run, `touch` it before
running the tests again.

## Some code paths commit, escaping the per-test rollback

Integration tests run inside a transaction that is rolled back, but code which goes through `saveSite()` (e.g.
Akeeba Backup relink) issues `SET autocommit=0` / `LOCK TABLES` / `COMMIT`. A test that errors before its cleanup can
also leave rows behind.

**Why:** leaked `#__sites` / user rows in the test database broke unrelated tests (`GetListTest`,
`TableBodyReturnUrlTest`, `McpServerTest`) until they were deleted by hand.

**How to apply:** when a test exercises a path that commits, record the ids it creates and delete them in
`tearDown()` (see `tests/Integration/Controller/Sites/AkeebaBackupRelinkTest.php`). If unrelated list or count tests
start failing after a run that aborted, look for leftover rows first.

A queued email or push notification (`MySQLQueue::push()`) commits its own transaction too, so it escapes the
rollback. Delete the test sites' queue items in `tearDown()` by `JSON_EXTRACT(item, '$.siteId')`; Site Reports rows go
with their site (`ON DELETE CASCADE`). See `tests/Integration/Task/AbstractUptimeMonitorTestCase.php`.

## Keep the test's current user from outliving it

`AbstractIntegrationTestCase::tearDown()` logs out whoever a test logged in (`loginAs()`, or setting the user manager's
`currentUser` through reflection). Keep that reset. Without it, after the rollback deletes the user's row, later tests
run as a user which does not exist: `Site::check()` stamps `modified_by` with its ID, the foreign key rejects the save,
and `saveSite()` swallows the error.

**Why:** four uptime monitor tests passed on their own and failed in the full suite after `SecurityLevelReportingTest`;
tests asserting "unchanged" passed without the code under test having saved anything.

**How to apply:** don't remove the reset, and don't log a user in from `setUpBeforeClass()` or anything else outliving
one test. Task tests run as a guest (`$this->loginAs(0)`), as tasks do from the CLI. Make each assertion depend on the
code having run: start from the opposite of the expected state.

## Integration tests: assert translated text, and build views and models directly

Assert against text translated through `$this->container->language`, not English literals. When rendering a view, build the model and view directly (`makeTempModel()`, `setIgnoreRequest(true)`, set the state, `onBeforeMain()`) instead of going through `dispatch()`.

**Why:** the full suite shares one container, and tests that switch the mail or UI language (e.g. to `de-DE`) can leave it switched, so English literals pass alone and fail in `composer test`. A `dispatch()` run after Controller tests can see request or session state, or model state, left behind by them, so a list renders empty or stale.

**How to apply:** compute expected strings with `$language->text()` / `plural()`; see `tests/Integration/View/Extensions/SecurityFilterRenderTest.php` and `tests/Integration/View/Main/SecurityHighlightTest.php`. Run the new test alone and inside the full suite.

## Running the PHPUnit suite on the remote test host

Run it by hand on the host named by `e2e.docker.host`.

**Why:** tests run remotely first, but only the browser tests have a harness (`remote.sh`); PHPUnit has none.

**How to apply:** resolve that one property without opening the shared properties files:

```bash
. ../buildfiles/docker/e2e/remote/config.sh
e2e_prop_lookup e2e.docker.host "$PWD" "$PWD"; echo "$E2E_PROP_VALUE"
```

1. Make a temporary directory on the host with `mktemp -d`.
2. Send it `git ls-files`, the git-ignored files under `languages/` and `media/`, `version.php` and `vendor/` (with dev
   dependencies), using `tar -czhf -` over SSH. Don't send `.env*` or `config.php`.
3. On the host, create `tmp/`, `log/`, `cache/` and an `.env.test` with throwaway values (`.env.test.example` lists the
   keys; `PANOPTICON_DBHOST` is the database container's network alias).
4. Create a Docker network and start a `mariadb:11.4` container on it; wait until `healthcheck.sh --connect` succeeds.
   The test bootstrap creates the schema.
5. Run `docker run --rm --network … -v "$DIR:/w" -w /w --entrypoint php akeeba-e2e/php:8.3 vendor/bin/phpunit`.
6. Remove the container, the network and the directory.

Don't pass `-u` to `docker run`: Docker there is rootless, so the container's root is the host user, and any other UID
gets "Could not open input file".

Use `PANOPTICON_DBDRIVER=mysqli`, as `.env.test.example` does. A run with `pdomysql` is a useful extra check after
changing code which compares database values (see `coding-conventions.md`).
