const { test, expect } = require("@playwright/test");

const staticRepositoryUrl = "http://127.0.0.1:18184";

async function withoutServers(page, level) {
  await page.route("**/settings.json*", route => route.fulfill({ json: { telemetry_level: level } }));
  await page.route("**/server-list.json*", route => route.fulfill({ json: [] }));
}

test("the privacy policy of the speed test follows the telemetry of the server", async ({ page }) => {
  await withoutServers(page, "off");
  await page.goto(`${staticRepositoryUrl}/index-better.html`);
  await page.getByRole("link", { name: "Privacy", exact: true }).click();
  await expect(page.locator("#privacyLocal")).toBeVisible();
  await expect(page.locator("#privacyServer")).toBeHidden();

  await page.unroute("**/settings.json*");
  await page.route("**/settings.json*", route => route.fulfill({ json: { telemetry_level: "basic" } }));
  await page.reload();
  await page.getByRole("link", { name: "Privacy", exact: true }).click();
  await expect(page.locator("#privacyServer")).toBeVisible();
  await expect(page.locator("#privacyLocal")).toBeHidden();
});

test("a finished result keeps its meters when the theme changes", async ({ page }) => {
  await withoutServers(page, "off");
  await page.goto(`${staticRepositoryUrl}/index-better.html`);
  await expect(page.locator("#testWrapper")).toHaveClass(/visible/);
  const drawn = await page.evaluate(() => {
    const values = [];
    const draw = LibreSpeedMeter.draw;
    LibreSpeedMeter.draw = function (canvas, amount, options) {
      values.push(options.progress || 0);
      return draw.apply(this, arguments);
    };
    uiData = {
      testState: 4,
      dlStatus: 100,
      ulStatus: 50,
      pingStatus: 5,
      jitterStatus: 0,
      dlProgress: 1,
      ulProgress: 1
    };
    window.dispatchEvent(new Event("themechange"));
    return values;
  });
  expect(drawn).toEqual([1, 1]);
});

test("a jitter of zero is shown, and the controls of the stability page work with the keyboard", async ({ page }) => {
  await withoutServers(page, "off");
  await page.goto(`${staticRepositoryUrl}/stability-better.html`);
  await expect(page.locator("#stabilityArea")).toHaveClass(/visible/);
  expect(await page.evaluate(() => LibreSpeedStability.formatJitter(0, 12))).toBe("0.00");
  expect(await page.evaluate(() => LibreSpeedStability.formatJitter(0, 0))).toBe("--");

  await page.locator("#targetSelect").selectOption("libre");
  await page.route("**/backend/empty.php*", route => route.fulfill({ body: "" }));
  const start = page.locator("#startBtn");
  await start.press("Enter");
  await expect(start).toHaveClass(/running/);
  await page.locator("#resetBtn").press("Space");
  await expect(start).not.toHaveClass(/running/);
  // The last answer of the worker does not bring the cleared numbers back
  await page.waitForTimeout(800);
  await expect(page.locator("#statCurrent")).toHaveText("");
  await expect(page.locator("#statElapsed")).toHaveText("");
});
