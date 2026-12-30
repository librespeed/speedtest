const path = require("node:path");
const { test, expect } = require("@playwright/test");

const baseURL = "http://127.0.0.1:18184";
const status = {
  testState: 3,
  clientIp: "203.0.113.42 - Example Networks, US",
  dlStatus: "12.34",
  ulStatus: "5.67",
  pingStatus: "10.5",
  jitterStatus: "0.9",
  dlProgress: 1,
  ulProgress: 0.5,
  pingProgress: 1,
};

for (const ui of [
  { page: "/index-classic.html", button: "#startStopBtn", display: "#ipArea", classic: true },
  { page: "/index-modern.html", button: "#start-button", display: "#privacy-warning" },
  { page: "/frontend/index.html", button: "#start-button", display: "#privacy-warning" },
]) {
  test(`${ui.page} renders optional IP metadata as text`, async ({ page }) => {
    await page.addInitScript(() => {
      window.__workers = [];
      window.Worker = class {
        constructor() { window.__workers.push(this); }
        postMessage() {}
        terminate() {}
        emit(data) { this.onmessage({ data: JSON.stringify(data) }); }
      };
    });
    await page.route("**/frontend/speedtest.js", (route) =>
      route.fulfill({ path: path.resolve("speedtest.js"), contentType: "text/javascript" })
    );
    await page.route("**/settings.json", (route) =>
      route.fulfill({ json: { telemetry_level: "off" } })
    );
    await page.route("**/server-list.json", (route) =>
      route.fulfill({ json: [{
        name: "Local", server: baseURL + "/backend/", dlURL: "garbage.php",
        ulURL: "empty.php", pingURL: "empty.php", getIpURL: "getIP.php",
      }] })
    );
    await page.goto(baseURL + ui.page);
    if (ui.classic) {
      await expect(page.locator("#testWrapper")).toHaveClass(/visible/);
    } else {
      await expect(page.locator(ui.button)).toHaveText("Let's start");
    }
    await page.locator(ui.button).click();

    const emit = (data) => page.evaluate((value) => window.__workers[0].emit(value), data);
    const display = page.locator(ui.display);
    await emit(status);
    await expect(display).toContainText(status.clientIp);
    await expect(display).not.toContainText("ISP:");
    await expect(display).not.toContainText("Approximate IP-derived location:");

    await emit({
      ...status,
      rawIspInfo: { org: "AS64500 Example Networks" },
      location: {
        city: "Indianapolis", region: "Indiana", country: "US",
        latitude: 39.768, longitude: -86.158, approximate: true, source: "ipinfo_api",
      },
    });
    await expect(display).toContainText("ISP: Example Networks");
    await expect(display).toContainText("Approximate IP-derived location: Indianapolis, Indiana, US");
    await expect(display).toContainText("Lat/Long: 39.768, -86.158");

    const hostile = '<img src=x onerror="window.__injected=true">';
    await emit({
      ...status,
      rawIspInfo: { org: "AS64500", asn: { name: hostile } },
      location: { city: hostile, region: {}, country: " US ", lat: 0, lon: -1 },
    });
    await expect(display).toContainText("ISP: " + hostile);
    await expect(display).toContainText("Approximate IP-derived location: " + hostile + ", US");
    await expect(display).toContainText("Lat/Long: 0, -1");
    await expect(display.locator("img")).toHaveCount(0);
    expect(await page.evaluate(() => window.__injected)).toBeUndefined();

    await emit({
      ...status,
      rawIspInfo: [],
      location: { city: 3, region: "", country: null, latitude: 91, longitude: 0 },
    });
    await expect(display).not.toContainText("ISP:");
    await expect(display).not.toContainText("Approximate IP-derived location:");
    await expect(display).not.toContainText("Lat/Long:");

    await emit({ ...status, rawIspInfo: { isp: "AS64501 Alternate ISP" }, location: null });
    await expect(display).toContainText("ISP: Alternate ISP");
    await emit({ ...status, clientIp: "", rawIspInfo: "", location: null });
    await expect(display).not.toContainText("ISP:");
    await expect(display).not.toContainText("Approximate IP-derived location:");
    if (ui.classic) await expect(page.locator("#ip")).toBeEmpty();
    else await expect(display).toContainText(status.clientIp);

    await emit({ ...status, clientIp: hostile, rawIspInfo: { organization: hostile } });
    await expect(display).toContainText(hostile);
    await expect(display.locator("img")).toHaveCount(0);
    if (ui.classic) {
      await page.locator(ui.button).click();
      await expect(page.locator("#ip")).toBeEmpty();
      await expect(page.locator("#ipMetadata")).toBeEmpty();
    }
  });
}

for (const completion of ["animation frame", "late worker status", "abort watchdog"]) {
  test(`classic reset stays clear through ${completion}`, async ({ page }) => {
    await page.addInitScript(() => {
      const frames = [];
      window.requestAnimationFrame = (callback) => frames.push(callback);
      window.__runFrame = () => frames.shift()();
      window.Worker = class {
        constructor() { window.__worker = this; }
        postMessage() {}
        terminate() {}
        emit(data) { this.onmessage({ data: JSON.stringify(data) }); }
      };
    });
    await page.goto(baseURL + "/index-classic.html");
    await expect(page.locator("#testWrapper")).toHaveClass(/visible/);
    await page.locator("#startStopBtn").click();
    await page.evaluate((data) => {
      window.__worker.emit(data);
      window.__runFrame();
    }, { ...status, rawIspInfo: { org: "AS64500 Example Networks" } });
    await expect(page.locator("#ipMetadata")).toContainText("ISP: Example Networks");

    await page.locator("#startStopBtn").click();
    if (completion === "late worker status") {
      await page.evaluate((data) => window.__worker.emit(data), {
        ...status, rawIspInfo: { org: "AS64500 Late Network" },
      });
    }
    if (completion !== "abort watchdog") {
      await page.evaluate(() => window.__runFrame());
    } else {
      await expect.poll(() => page.evaluate(() => s.getState())).toBe(4);
    }
    await expect(page.locator("#ip")).toBeEmpty();
    await expect(page.locator("#ipMetadata")).toBeEmpty();
    if (completion === "abort watchdog") {
      await page.locator("#startStopBtn").click();
      await page.evaluate((data) => {
        window.__worker.emit(data);
        window.__runFrame();
      }, { ...status, rawIspInfo: { org: "AS64501 New Network" } });
      await expect(page.locator("#ipMetadata")).toContainText("ISP: New Network");
    }
  });
}
