/**
 * Provisions the stack (users, group, seeded sites) and logs in as the administrator, saving the session for the other
 * specs. Runs once, before them.
 */
import {test, expect} from "../../../../buildfiles/playwright/lib/index.mjs";
import {admin, login, provision, sql} from "../fixtures.mjs";

test("provision the stack and log in as the administrator", async ({page}) => {
	const fixtures = provision();

	expect(fixtures.joomla).toBeGreaterThan(0);
	expect(fixtures.wordpress).toBeGreaterThan(0);

	// What the viewer spec relies on.
	expect(sql("SELECT role FROM #__groups WHERE title = 'E2E viewers'")).toBe("viewer");
	expect(sql("SELECT JSON_EXTRACT(parameters, '$.acl.panopticon.super') FROM #__users WHERE username = 'e2eviewer'")).not.toBe("true");

	await login(page, admin);
	await page.context().storageState({path: ".auth/admin.json"});
});
