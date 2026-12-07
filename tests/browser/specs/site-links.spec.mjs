/**
 * What must still load a page, or open a new tab, on the site page (GitHub #1106): editing the site, editing its notes,
 * and the frontend and backend links. Also: a user who may only view a site.
 */
import {test, expect} from "../../../../buildfiles/playwright/lib/index.mjs";
import {fixtures, login, sitePath, viewer, watchPage} from "../fixtures.mjs";

test.describe("site page links", () => {
	test("the edit button loads the edit page", async ({page}) => {
		const watch = watchPage(page);
		const {joomla} = fixtures();

		await page.goto(sitePath(joomla));
		const edit = page.locator("main h3 a.btn:has(.fa-pencil-alt)");
		await expect(edit).toHaveCount(1);
		expect(await edit.getAttribute("data-pnp-ajax")).toBeNull();

		await Promise.all([page.waitForURL(/view=site&id=\d+/), edit.click()]);
		await expect(page.locator("form")).not.toHaveCount(0);
		expect(page.url()).toContain(`id=${joomla}`);
		expect(page.url()).not.toContain("task=read");
		await watch.check();
	});

	test("the notes link loads the notes tab of the edit page", async ({page}) => {
		const watch = watchPage(page);
		const {joomla} = fixtures();

		await page.goto(sitePath(joomla));
		const notes = page.locator("main a[href*='task=edit'][href*='siteTabContentNotes']");
		await expect(notes).toHaveCount(1);
		expect(await notes.getAttribute("data-pnp-ajax")).toBeNull();

		await Promise.all([page.waitForURL(/task=edit/), notes.click()]);
		expect(page.url()).toContain(`id=${joomla}`);
		expect(new URL(page.url()).hash).toBe("#siteTabContentNotes");
		await watch.check();
	});

	test("the frontend and backend links open the site in a new tab", async ({page, context}) => {
		const watch = watchPage(page);
		const {joomla} = fixtures();

		// Nothing leaves the stack: the unreachable site is answered locally.
		await context.route(/panopticon-e2e\.invalid/, (route) =>
			route.fulfill({status: 200, contentType: "text/html", body: "<html><body>remote site</body></html>"})
		);

		await page.goto(sitePath(joomla));
		const links = page.locator("main a[target=_blank][href*='panopticon-e2e.invalid']");
		await expect(links).toHaveCount(2);

		for (let i = 0; i < 2; i++)
		{
			expect(await links.nth(i).getAttribute("data-pnp-ajax")).toBeNull();

			const [popup] = await Promise.all([context.waitForEvent("page"), links.nth(i).click()]);
			await popup.waitForLoadState();
			expect(new URL(popup.url()).hostname).toBe("panopticon-e2e.invalid");
			await popup.close();
		}

		// The site page itself did not navigate.
		expect(page.url()).toContain("task=read");
		await watch.check();
	});

	test("a viewer sees the site page of a site shared with their group, and is refused the others", async ({browser}) => {
		const context = await browser.newContext({storageState: undefined, baseURL: process.env.BROWSERTEST_BASE_URL});
		const page    = await context.newPage();
		const watch   = watchPage(page);
		const {joomla, wordpress} = fixtures();

		await login(page, viewer);

		const allowed = await page.goto(sitePath(joomla));
		expect(allowed.status()).toBeLessThan(400);
		await expect(page.locator("#siteSection-extensions")).toBeVisible();
		// No edit button for a Viewer.
		await expect(page.locator("main h3 a.btn:has(.fa-pencil-alt)")).toHaveCount(0);

		await watch.check();
		await context.close();
	});

	// Regression guard: the `read` task used to open any site's page to every logged-in user, whatever their access
	// to that site.
	test("a viewer is refused the site page of a site outside their groups", async ({browser}) => {
		const context = await browser.newContext({storageState: undefined, baseURL: process.env.BROWSERTEST_BASE_URL});
		const page    = await context.newPage();
		const {wordpress} = fixtures();

		await login(page, viewer);
		await page.goto(sitePath(wordpress));
		await expect(page.locator("#siteSection-extensions")).toHaveCount(0);
		await context.close();
	});
});
