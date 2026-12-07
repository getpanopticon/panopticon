/**
 * The dashboard notice of the 2.6.0 permissions upgrade (gh-1131): shown to Superusers only, lists the users and groups
 * the upgrade changed, escapes what it prints, and goes away for good when dismissed.
 *
 * The migration record is written straight into #__akeeba_common, as the upgrade would have done.
 */
import {test, expect} from "../../../../buildfiles/playwright/lib/index.mjs";
import {fixtures, login, q, sql, viewer, watchPage} from "../fixtures.mjs";

const NOTICE      = "#permissionsUpgradeNotice";
const RECORD_KEY  = "permissions_migration_260";
const GROUP_TITLE = "Legacy <i>Admins</i>";
const USER_NAME   = "Legacy <b>User</b>";

function writeRecord(dismissed = false)
{
	const {viewerGroup} = fixtures();
	const viewerId      = Number(sql(`SELECT id FROM #__users WHERE username = ${q(viewer.username)}`));

	const record = {
		viewers_group_id:  null,
		managers_group_id: null,
		users:             [
			{
				id:       viewerId,
				username: viewer.username,
				name:     USER_NAME,
				before:   ["view", "addown"],
				after:    {selfserve: true, groups: [viewerGroup]},
				actions:  ["group_widened"],
				action:   "group_widened",
			},
		],
		groups:            [
			{id: viewerGroup, title: GROUP_TITLE, before: ["admin"], role: "manager"},
		],
		created_on:        "2026-12-07 00:00:00",
		dismissed,
	};

	sql(`DELETE FROM #__akeeba_common WHERE \`key\` = ${q(RECORD_KEY)}`);
	sql(`INSERT INTO #__akeeba_common (\`key\`, \`value\`) VALUES (${q(RECORD_KEY)}, ${q(JSON.stringify(record))})`);
}

const isDismissed = () => JSON.parse(sql(`SELECT \`value\` FROM #__akeeba_common WHERE \`key\` = ${q(RECORD_KEY)}`)).dismissed === true;

test.describe("2.6.0 permissions upgrade notice", () => {
	test.beforeEach(() => writeRecord());
	test.afterAll(() => sql(`DELETE FROM #__akeeba_common WHERE \`key\` = ${q(RECORD_KEY)}`));

	test("a Superuser sees both tables, escaped, and can dismiss the notice for good", async ({page}) => {
		const watch = watchPage(page);

		await page.goto("/index.php");
		const notice = page.locator(NOTICE);
		await expect(notice).toBeVisible();
		await expect(notice.locator("table")).toHaveCount(2);
		await expect(notice.locator("table").first().locator("tbody tr")).toHaveCount(1);
		await expect(notice.locator("table").nth(1).locator("tbody tr")).toHaveCount(1);

		// What the record holds is printed as text, never as markup.
		await expect(notice).toContainText(GROUP_TITLE);
		await expect(notice).toContainText(USER_NAME);
		await expect(notice.locator("b, i")).toHaveCount(0);
		// The user exists, so their name links to the edit page.
		await expect(notice.locator("table").first().locator("a[href*='view=users']")).toHaveCount(1);
		await watch.check();

		await notice.locator("button[type=submit]").click();
		await expect(page.locator(NOTICE)).toHaveCount(0);
		expect(isDismissed()).toBe(true);

		await page.reload();
		await expect(page.locator(NOTICE)).toHaveCount(0);
		await watch.check();
	});

	test("a user who is not a Superuser never sees the notice", async ({browser}) => {
		const context = await browser.newContext({storageState: undefined, baseURL: process.env.BROWSERTEST_BASE_URL});
		const page    = await context.newPage();
		const watch   = watchPage(page);

		await login(page, viewer);
		await page.goto("/index.php");
		await expect(page.locator(NOTICE)).toHaveCount(0);
		await expect(page.locator("body")).not.toContainText(GROUP_TITLE);
		await watch.check();
		await context.close();
	});
});
