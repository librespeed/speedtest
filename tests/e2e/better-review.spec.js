const { test, expect } = require("@playwright/test");

const staticRepositoryUrl = "http://127.0.0.1:18184";

// The speed test page with one server that answers, and the telemetry level asked for
async function oneServer(page, level) {
  await page.route("**/settings.json*", route => route.fulfill({ json: { telemetry_level: level } }));
  const server = { name: "local", server: "/backend", dlURL: "garbage.php", ulURL: "empty.php" };
  await page.route("**/server-list.json*", route =>
    route.fulfill({ json: [{ ...server, pingURL: "empty.php", getIpURL: "getIP.php" }] })
  );
  await page.route("**/backend/empty.php*", route =>
    route.fulfill({ body: "", headers: { "Access-Control-Allow-Origin": "*" } })
  );
}

test("the privacy policy of the speed test follows the telemetry of the server", async ({ page }) => {
  await oneServer(page, "off");
  await page.goto(`${staticRepositoryUrl}/index-better.html`);
  await page.locator('a[data-i18n="classic.privacy"]').click();
  await expect(page.locator("#privacyLocal")).toBeVisible();
  await expect(page.locator("#privacyServer")).toBeHidden();

  await page.unroute("**/settings.json*");
  await page.route("**/settings.json*", route => route.fulfill({ json: { telemetry_level: "basic" } }));
  await page.reload();
  await page.locator('a[data-i18n="classic.privacy"]').click();
  await expect(page.locator("#privacyServer")).toBeVisible();
  await expect(page.locator("#privacyLocal")).toBeHidden();
});

test("a finished result keeps its meters when the theme changes", async ({ page }) => {
  await oneServer(page, "off");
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
  await oneServer(page, "off");
  await page.goto(`${staticRepositoryUrl}/stability-better.html`);
  await expect(page.locator("#stabilityArea")).toHaveClass(/visible/);
  expect(await page.evaluate(() => LibreSpeedStability.formatJitter(0, 12))).toBe("0.00");
  expect(await page.evaluate(() => LibreSpeedStability.formatJitter(0, 0))).toBe("--");

  await page.locator("#targetSelect").selectOption("libre");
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

test("an abort while the result is being sent saves nothing", async ({ page }) => {
  await oneServer(page, "full");
  await page.route("**/backend/getIP.php*", route => route.fulfill({ body: "203.0.113.9" }));
  // The answers of telemetry.php are held: the first one is given after the abort, the second one never
  const posts = [];
  await page.route("**/results/telemetry.php*", route => posts.push(route));
  await page.goto(`${staticRepositoryUrl}/index-better.html`);
  await expect(page.locator("#testWrapper")).toHaveClass(/visible/);
  await page.evaluate(() => LibreSpeedConsent.ready);
  await page.evaluate(() => {
    s.setParameter("test_order", "IP");
    s.setParameter("count_ping", 3);
  });
  const button = page.locator("#startStopBtn");
  await button.click();
  await page.locator("#consentDialog .consent-accept").click();
  await expect.poll(() => posts.length).toBe(1);
  await button.click();
  await expect.poll(() => posts.length).toBe(2);
  await posts[0].fulfill({ body: "id 777" });
  await expect(button).toBeEnabled();
  await expect(button).toHaveText("Start");
  expect(await page.evaluate(() => localStorage.getItem("librespeed-better-history"))).toBeNull();
  await expect(page.locator("#dlText")).toHaveText("");
});
