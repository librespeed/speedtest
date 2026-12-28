const { test, expect } = require("@playwright/test");
const { baseUrls } = require("./helpers/env");

const remoteServerListUrl = "http://127.0.0.1:18184/tests/e2e/fixtures/servers-frontend-remote.json";

test("Docker entrypoint applies SERVER_LIST_URL to stability-better", async ({ page, request }) => {
  const response = await request.get(`${baseUrls.frontendRemote}/stability-better.html`);
  expect(response.ok()).toBeTruthy();
  await expect(await response.text()).toContain(remoteServerListUrl);

  const pageErrors = [];
  page.on("pageerror", error => pageErrors.push(error.message));
  await page.goto(`${baseUrls.frontendRemote}/stability-better.html`);
  await expect(page.locator("#server option")).toContainText("Remote frontend backend");
  expect(pageErrors).toEqual([]);
});
