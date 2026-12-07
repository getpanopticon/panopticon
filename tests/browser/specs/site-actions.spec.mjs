/**
 * The fetch()-driven actions of the site page (GitHub #1106): no navigation, toasts, busy state, error handling.
 * See the MARKUP CONTRACT comment in media/js/site-read.js.
 *
 * The seeded sites point at an unreachable host, so an action which contacts the remote site fails server-side,
 * which is exactly the error path these specs want.
 */
import {test, expect} from "../../../../buildfiles/playwright/lib/index.mjs";
import {fixtures, resetSites, sitePath, watchPage} from "../fixtures.mjs";

const TOAST   = "#pnpToastContainer .toast";
// The "reload extension information" button of the extensions card header (the alert of a failed refresh has another).
const REFRESH = "#siteSection-extensions a.btn-outline-secondary[data-pnp-ajax=action][href*='task=refreshExtensionsInformation']";
const SCHEDULE = "#siteSection-extensions [data-pnp-ajax=action][href*='task=scheduleExtensionUpdate']";

/** Open a site page and plant a marker which survives only if the document is never reloaded. */
async function openSite(page, id)
{
	await page.goto(sitePath(id));
	await expect(page.locator("#siteSection-extensions")).toBeVisible();
	await page.evaluate(() => {
		window.__e2eMarker = "same-document";
	});

	const navigations = [];
	page.on("framenavigated", (frame) => {
		if (frame === page.mainFrame())
		{
			navigations.push(frame.url());
		}
	});

	return navigations;
}

const stillSameDocument = async (page) => expect(await page.evaluate(() => window.__e2eMarker)).toBe("same-document");

test.describe("site page actions", () => {
	test.beforeEach(() => resetSites());

	test("scheduling an extension update does not navigate and re-renders the extensions section", async ({page}) => {
		const watch = watchPage(page);
		const {joomla} = fixtures();
		const navigations = await openSite(page, joomla);
		const url = page.url();

		// Mark the section's content: a re-render replaces it and the mark disappears.
		await page.evaluate(() => document.querySelector("#siteSection-extensions").firstElementChild.setAttribute("data-e2e-old", "1"));
		await expect(page.locator(SCHEDULE)).toHaveCount(1);
		await expect(page.locator(SCHEDULE).locator(".fa-bolt")).toHaveCount(1);

		await page.locator(SCHEDULE).click();

		await expect(page.locator(TOAST).first()).toBeVisible();
		await expect(page.locator("#siteSection-extensions [data-e2e-old]")).toHaveCount(0);

		expect(page.url()).toBe(url);
		expect(navigations).toEqual([]);
		await stillSameDocument(page);
		await watch.check();
	});

	test("a server-side failure shows an error toast which stays until it is closed", async ({page}) => {
		const watch = watchPage(page);
		const {joomla} = fixtures();
		const navigations = await openSite(page, joomla);

		// An action the server refuses: relink Akeeba Backup of a site which does not exist (the real schedule link, with the
		// task and the id replaced; its CSRF token stays valid). Contacting the unreachable remote site is not an error in
		// Panopticon (see the busy-state spec), and scheduling the update of an unknown extension succeeds, so neither can
		// be used to provoke one.
		await page.evaluate(() => {
			const real = document.querySelector("#siteSection-extensions [data-pnp-ajax=action][href*='task=scheduleExtensionUpdate']");
			const a    = document.createElement("a");
			a.id       = "e2eFailingAction";
			a.href     = real.getAttribute("href")
				.replace(/task=[^&]+/, "task=akeebaBackupRelink")
				.replace(/&site_id=\d+/, "")
				.replace(/([?&])id=\d+/, "$1id=999999");
			a.textContent = "fail";
			a.dataset.pnpAjax = "action";
			document.querySelector("main").appendChild(a);
		});

		// Since 2.6.0 the access policy refuses a site which does not exist, even to a Superuser, before the controller
		// looks it up: the answer is HTTP 500 (AccessDenied) with the error message the toast shows.
		watch.expect(/HTTP 500: .*task=akeebaBackupRelink/);
		watch.expect(/console\.error: Failed to load resource: the server responded with a status of 500/);

		await page.locator("#e2eFailingAction").click();

		const toast = page.locator(`${TOAST}.text-bg-danger`);
		await expect(toast).toBeVisible();
		await expect(toast.locator(".toast-body")).not.toHaveText("");

		// Bootstrap's autohide delay is 5 s: an error toast must still be there well after it.
		await page.waitForTimeout(6500);
		await expect(toast).toBeVisible();

		await toast.locator(".btn-close").click();
		await expect(toast).toHaveCount(0);

		expect(navigations).toEqual([]);
		await stillSameDocument(page);
		await watch.check();
	});

	test("while a request is in flight the button is busy, and a double click sends one request", async ({page}) => {
		const watch = watchPage(page);
		const {joomla} = fixtures();
		await openSite(page, joomla);

		let requests = 0;
		let release;
		const gate = new Promise((resolve) => (release = resolve));

		await page.route(/task=refreshExtensionsInformation/, async (route) => {
			requests++;
			await gate;
			await route.continue();
		});

		const button = page.locator(REFRESH);

		await button.dblclick({force: true});

		await expect(button).toHaveAttribute("data-pnp-busy", "1");
		await expect(button).toHaveClass(/disabled/);
		await expect(button).toHaveAttribute("aria-disabled", "true");
		await expect(button.locator(".spinner-border")).toHaveCount(1);
		await expect(button.locator(".fa-refresh")).toHaveCount(0);

		// A third click while busy is ignored too.
		await button.click({force: true});
		expect(requests).toBe(1);

		release();

		// The section is re-rendered: a fresh button, no longer busy. (The unreachable remote site is not an error as far as
		// Panopticon is concerned: the outcome is a toast of some type.)
		await expect(page.locator(TOAST).first()).toBeVisible();
		test.info().annotations.push({type: "toast of refreshing the unreachable site's extensions", description: await page.locator(TOAST).first().getAttribute("class")});
		await expect(page.locator(REFRESH)).not.toHaveAttribute("data-pnp-busy", /.*/);
		await expect(page.locator(REFRESH).locator(".spinner-border")).toHaveCount(0);
		expect(requests).toBe(1);
		await watch.check();
	});

	test("a network failure of an action shows an error toast and does not navigate", async ({page}) => {
		// The aborted request is logged by Chromium as a console error: that one is deliberate.
		const watch = watchPage(page, [/net::ERR_FAILED/, /Failed to load resource/]);
		const {joomla} = fixtures();
		const navigations = await openSite(page, joomla);
		const url = page.url();

		await page.route(/task=refreshExtensionsInformation/, (route) => route.abort());
		await page.locator(REFRESH).click();

		await expect(page.locator(`${TOAST}.text-bg-danger`)).toBeVisible();
		await expect(page.locator(REFRESH)).not.toHaveAttribute("data-pnp-busy", /.*/);

		// Give a wrongly scheduled navigation the time to happen.
		await page.waitForTimeout(500);
		expect(page.url()).toBe(url);
		expect(navigations).toEqual([]);
		await stillSameDocument(page);
		await watch.check();
	});

	test("a network failure of a refresh link navigates to its href", async ({page}) => {
		const watch = watchPage(page, [/net::ERR_FAILED/, /Failed to load resource/]);
		const {joomla} = fixtures();
		await openSite(page, joomla);

		const refreshUrl = await page.evaluate(() => akeeba.System.getOptions("panopticon.siteRefresh", {}).url);
		expect(refreshUrl).toBeTruthy();

		// Refresh links only exist where there is Akeeba Backup / Admin Tools data, which the fixtures lack: inject one.
		// The listener is delegated, so it picks it up like it does after a section re-render.
		const href = `/index.php?view=site&task=read&id=${joomla}&akeebaBackupForce=1`;
		await page.evaluate((href) => {
			const a = document.createElement("a");
			a.id = "e2eRefreshLink";
			a.href = href;
			a.textContent = "refresh";
			a.dataset.pnpAjax = "refresh";
			a.dataset.pnpForce = "akeebaBackupForce";
			document.querySelector("main").appendChild(a);
		}, href);

		const endpoint = new URL(refreshUrl, page.url());
		await page.route(
			(url) => url.pathname === endpoint.pathname && url.searchParams.get("task") === endpoint.searchParams.get("task")
				&& url.searchParams.has("akeebaBackupForce"),
			(route) => route.abort()
		);

		await Promise.all([
			page.waitForURL((url) => url.search.includes("akeebaBackupForce=1")),
			page.locator("#e2eRefreshLink").click(),
		]);

		expect(page.url()).toContain(`task=read&id=${joomla}`);
		await expect(page.locator("#siteSection-extensions")).toBeVisible();
		await watch.check();
	});

	test("a successful refresh link applies the sections without a toast", async ({page}) => {
		const watch = watchPage(page);
		const {joomla} = fixtures();
		const navigations = await openSite(page, joomla);

		await page.evaluate((id) => {
			document.querySelector("#siteSection-extensions").firstElementChild.setAttribute("data-e2e-old", "1");
			const a = document.createElement("a");
			a.id = "e2eRefreshLink";
			a.href = `/index.php?view=site&task=read&id=${id}`;
			a.textContent = "refresh";
			a.dataset.pnpAjax = "refresh";
			document.querySelector("main").appendChild(a);
		}, joomla);

		await page.locator("#e2eRefreshLink").click();

		await expect(page.locator("#siteSection-extensions [data-e2e-old]")).toHaveCount(0);
		await expect(page.locator(TOAST)).toHaveCount(0);
		expect(navigations).toEqual([]);
		await stillSameDocument(page);
		await watch.check();
	});
});
