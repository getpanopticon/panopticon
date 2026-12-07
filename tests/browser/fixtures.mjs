/**
 * Host-side fixtures for the browser tests.
 *
 * The stack is the throwaway one of docker/compose.yml. State is set up programmatically, never by clicking: users and
 * groups through the application's own CLI, the site records through SQL in the db container (their `config` JSON is
 * the only thing the CLI cannot give us without a live remote site).
 *
 * Every site points at http://panopticon-e2e.invalid/ (the .invalid TLD never resolves), so an action which contacts the
 * remote site fails fast and exercises the error path.
 *
 * Environment (set by run.sh):
 *   BROWSERTEST_BASE_URL, BROWSERTEST_ADMIN_USER, BROWSERTEST_ADMIN_PASSWORD, BROWSERTEST_COMPOSE_FILE,
 *   BROWSERTEST_PROJECT
 */
import {execFileSync} from "node:child_process";
import {mkdirSync, readFileSync, writeFileSync} from "node:fs";
import {resolve} from "node:path";
import {collectPageProblems, expect, PHP_ERROR_PATTERN} from "../../../buildfiles/playwright/lib/index.mjs";

export const admin = {
	username: process.env.BROWSERTEST_ADMIN_USER ?? "admin",
	password: process.env.BROWSERTEST_ADMIN_PASSWORD ?? "Adm1n-P@ssw0rd!",
};

export const viewer = {username: "e2eviewer", password: "V1ewer-P@ssw0rd-e2e!", email: "e2eviewer@example.com"};

export const REMOTE_URL = "http://panopticon-e2e.invalid/";

const composeFile = process.env.BROWSERTEST_COMPOSE_FILE ?? resolve("docker", "compose.yml");
const project     = process.env.BROWSERTEST_PROJECT ?? "panopticon_browsertest";
const fixturesFile = resolve(".auth", "fixtures.json");

function compose(args, input)
{
	return execFileSync("docker", ["compose", "-f", composeFile, "-p", project, ...args], {
		encoding: "utf8",
		input,
		stdio:    ["pipe", "pipe", "pipe"],
	});
}

/**
 * Run SQL in the db container. Table names are written as #__name and get the application's prefix. The statement is
 * sent on stdin, so no quoting of it is needed. Returns the raw output (tab separated, no header).
 */
export function sql(statement)
{
	return compose(
		["exec", "-T", "db", "sh", "-c", "exec $(command -v mysql || command -v mariadb) -N -B -uroot -pbrowsertest panopticon"],
		statement.replaceAll("#__", "pnptc_")
	).trim();
}

/** Quote a value as an SQL string literal. */
export function q(value)
{
	return "'" + String(value).replaceAll("\\", "\\\\").replaceAll("'", "''") + "'";
}

/** Run a command of the application's CLI in the php container, as the web server user (so the files it creates stay writable). */
export function cli(...args)
{
	return compose(["exec", "-T", "-u", "www-data", "php", "php", "cli/panopticon.php", ...args]);
}

function joomlaConfig(groupIds)
{
	const ext = (id, name, element, current, next, extra = {}) => ({
		extension_id:   id,
		name,
		type:           "component",
		element,
		folder:         "",
		client_id:      1,
		author:         "E2E Author",
		authorUrl:      "https://example.com",
		authorEmail:    "author@example.com",
		naughtyUpdates: false,
		description:    name,
		version:        {current, new: next, compat: null},
		hasUpdateSites: true,
		downloadkey:    {supported: false, valid: false},
		...extra,
	});

	return {
		cmsType:    "joomla",
		config:     {apiKey: "ZTJlLXRva2Vu", groups: groupIds},
		core:       {
			current:             {version: "5.2.0", stability: "stable"},
			latest:              {version: "5.4.0", stability: "stable"},
			canUpgrade:          true,
			php:                 "8.3.0",
			updateSiteAvailable: true,
			extensionAvailable:  true,
			lastAttempt:         Math.floor(Date.now() / 1000),
		},
		extensions: {
			lastAttempt: Math.floor(Date.now() / 1000),
			list:        {
				700: ext(700, "E2E Alpha", "com_e2ealpha", "1.0.0", "1.1.0"),
				701: ext(701, "E2E Beta", "com_e2ebeta", "2.0.0", "2.0.0"),
				702: ext(702, "E2E Gamma", "com_e2egamma", "3.0.0", "3.0.0", {hasUpdateSites: false}),
			},
		},
	};
}

function wordpressConfig()
{
	return {
		cmsType:    "wordpress",
		config:     {apiKey: "ZTJlLXRva2Vu", groups: []},
		core:       {
			current:    {version: "6.8.0", stability: "stable"},
			latest:     {version: "6.9.0", stability: "stable"},
			canUpgrade: true,
			php:        "8.3.0",
			lastAttempt: Math.floor(Date.now() / 1000),
		},
		extensions: {
			lastAttempt: Math.floor(Date.now() / 1000),
			list:        {
				"e2e-plugin/e2e-plugin.php": {
					extension_id:   "e2e-plugin/e2e-plugin.php",
					name:           "E2E Plugin",
					type:           "plugin",
					element:        "e2e-plugin",
					folder:         "",
					client_id:      0,
					author:         "E2E Author",
					authorUrl:      "https://example.com",
					authorEmail:    "author@example.com",
					naughtyUpdates: false,
					description:    "E2E Plugin",
					version:        {current: "1.0.0", new: "1.2.0", compat: null},
					hasUpdateSites: true,
					downloadkey:    {supported: false, valid: false},
				},
			},
		},
	};
}

/**
 * Provision the users and the sites. Idempotent: what an earlier run left behind is replaced.
 * Returns {joomla, wordpress, limited} (site ids) and writes them to .auth/fixtures.json.
 */
export function provision()
{
	// The entrypoint's admin is a Super User (user:create makes one). The viewer has no flags of their own: they
	// get their access through a Viewer group, which seed() creates.
	cli(
		"user:add", `--username=${viewer.username}`, `--password=${viewer.password}`, `--email=${viewer.email}`,
		"--name=E2E Viewer", "--overwrite"
	);

	return seed();
}

function seed()
{
	const adminId = Number(sql(`SELECT id FROM #__users WHERE username = ${q(admin.username)}`));
	const viewerId = Number(sql(`SELECT id FROM #__users WHERE username = ${q(viewer.username)}`));

	if (!adminId || !viewerId)
	{
		throw new Error(`Users were not created (admin=${adminId}, viewer=${viewerId}).`);
	}

	sql(`DELETE FROM #__sites WHERE name LIKE 'E2E %'`);
	sql(`DELETE FROM #__groups WHERE title = 'E2E viewers'`);

	cli("group:add", "--title=E2E viewers", "--role=viewer");

	const groupId = Number(sql(`SELECT id FROM #__groups WHERE title = 'E2E viewers'`));

	if (!groupId)
	{
		throw new Error("The E2E viewers group was not created.");
	}

	sql(`UPDATE #__users SET parameters = JSON_SET(COALESCE(parameters, '{}'), '$.usergroups', JSON_ARRAY(${groupId})) WHERE id = ${viewerId}`);

	const insert = (name, config) =>
	{
		sql(
			`INSERT INTO #__sites (name, url, enabled, created_by, created_on, config) VALUES ` +
			`(${q(name)}, ${q(REMOTE_URL + name.toLowerCase().replaceAll(" ", "-") + "/")}, 1, ${adminId}, NOW(), ${q(JSON.stringify(config))})`
		);

		return Number(sql(`SELECT id FROM #__sites WHERE name = ${q(name)}`));
	};

	const fixtures = {
		// Visible to the viewer (a Viewer group).
		joomla:    insert("E2E Joomla", joomlaConfig([groupId])),
		// Not visible to the viewer.
		wordpress: insert("E2E WordPress", wordpressConfig()),
		viewerGroup: groupId,
	};

	mkdirSync(resolve(".auth"), {recursive: true});
	writeFileSync(fixturesFile, JSON.stringify(fixtures));

	return fixtures;
}

/**
 * Put the seeded sites back as provision() made them: the original config, no tasks. Actions which succeed (scheduling an
 * update) change them, and the specs must not depend on each other's leftovers.
 */
export function resetSites()
{
	const {joomla, wordpress, viewerGroup} = fixtures();

	sql(`DELETE FROM #__tasks WHERE site_id IN (${joomla}, ${wordpress})`);
	// Scheduled updates live in the queue.
	sql(`DELETE FROM #__queue WHERE JSON_EXTRACT(item, '$.siteId') IN (${joomla}, ${wordpress})`);
	sql(`UPDATE #__sites SET config = ${q(JSON.stringify(joomlaConfig([viewerGroup])))} WHERE id = ${joomla}`);
	sql(`UPDATE #__sites SET config = ${q(JSON.stringify(wordpressConfig()))} WHERE id = ${wordpress}`);
}

export function fixtures()
{
	return JSON.parse(readFileSync(fixturesFile, "utf8"));
}

/** Log in through the login form. Leaves the page on whatever the application shows after logging in. */
export async function login(page, {username, password})
{
	await page.goto("/index.php?view=login");
	await page.locator("#username").fill(username);
	await page.locator("#password").fill(password);
	await page.locator("#password").press("Enter");
	await expect(page.locator("#username")).toHaveCount(0);
}

/**
 * Watch a page for client-side failures (console errors, page errors, failed local requests, native dialogs) and PHP
 * errors in its content. `expected` is a list of RegExp: problems matching one of them are deliberate and ignored.
 * Call check() at the end of the test. A native alert/confirm/prompt is dismissed and counted as a problem: the
 * application must use toasts and modals.
 */
export function watchPage(page, expected = [])
{
	const problems = collectPageProblems(page);
	const dialogs  = [];
	const stacks   = [];

	page.on("pageerror", (error) => stacks.push(error.stack ?? String(error)));

	page.on("dialog", async (dialog) =>
	{
		dialogs.push(`${dialog.type()}: ${dialog.message()}`);
		await dialog.dismiss();
	});

	return {
		expect(pattern)
		{
			expected.push(pattern);
		},
		async check()
		{
			const found = problems.take().filter((p) => !expected.some((re) => re.test(p)));

			expect(found, "console errors, page errors or failed requests\n" + stacks.splice(0).join("\n")).toEqual([]);
			expect(dialogs, "native browser dialogs").toEqual([]);
			expect(await page.content()).not.toMatch(PHP_ERROR_PATTERN);
		},
	};
}

/** The page of a seeded site. */
export const sitePath = (id) => `/index.php?view=site&task=read&id=${id}`;
