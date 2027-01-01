const { test, expect } = require("@playwright/test");

async function startWorker(page, settings = {}) {
  await page.evaluate((settings) => {
    window.worker = new Worker("/speedtest_worker.js");
    window.workerStatus = () => new Promise((resolve) => {
      window.worker.onmessage = (event) => resolve(JSON.parse(event.data));
      window.worker.postMessage("status");
    });
    window.worker.postMessage("start " + JSON.stringify({
      test_order: "I____",
      ...settings
    }));
  }, settings);
}

async function status(page) {
  return page.evaluate(() => window.workerStatus());
}

test.beforeEach(async ({ page }) => {
  await page.goto("http://127.0.0.1:18184/");
});

test("reports the endpoint's ISP data and optional location", async ({ page }) => {
  const rawIspInfo = { org: "Example Networks", country: "US" };
  const location = { city: "Example", approximate: true };
  await page.route("**/backend/getIP.php?*", (route) =>
    route.fulfill({ json: { processedString: "192.0.2.1", rawIspInfo, location } })
  );
  await startWorker(page);
  await expect.poll(async () => (await status(page)).clientIp).toBe("192.0.2.1");
  expect(await status(page)).toMatchObject({ rawIspInfo, location });
});

test("handles responses without location or structured metadata in fresh workers", async ({ page }) => {
  let response = { processedString: "192.0.2.2", rawIspInfo: { org: "Example" } };
  await page.route("**/backend/getIP.php?*", (route) =>
    route.fulfill({ body: typeof response === "string" ? response : JSON.stringify(response) })
  );
  await startWorker(page);
  await expect.poll(async () => (await status(page)).clientIp).toBe("192.0.2.2");
  expect(await status(page)).toMatchObject({ rawIspInfo: { org: "Example" }, location: null });

  await page.evaluate(() => window.worker.terminate());
  response = "192.0.2.3";
  await startWorker(page);
  await expect.poll(async () => (await status(page)).clientIp).toBe("192.0.2.3");
  expect(await status(page)).toMatchObject({ rawIspInfo: "", location: null });

  await page.evaluate(() => window.worker.terminate());
  response = { processedString: "192.0.2.6", location: "invalid" };
  await startWorker(page);
  await expect.poll(async () => (await status(page)).clientIp).toBe("192.0.2.6");
  expect(await status(page)).toMatchObject({ rawIspInfo: "", location: null });

  await page.evaluate(() => window.worker.terminate());
  response = { processedString: "192.0.2.7", rawIspInfo: null };
  await startWorker(page);
  await expect.poll(async () => (await status(page)).clientIp).toBe("192.0.2.7");
  expect(await status(page)).toMatchObject({ rawIspInfo: "", location: null });
});

test("clears status on abort without changing ISP telemetry data", async ({ page }) => {
  const rawIspInfo = { org: "Example Networks", hostname: "subscriber.example.net" };
  const ipResponse = { processedString: "192.0.2.4", rawIspInfo, location: { city: "Example" } };
  let releaseTelemetry;
  const telemetryReleased = new Promise((resolve) => { releaseTelemetry = resolve; });
  await page.route("**/backend/getIP.php?*", (route) =>
    route.fulfill({ json: ipResponse })
  );
  await page.route("**/results/telemetry.php?*", async (route) => {
    await telemetryReleased;
    await route.fulfill({ body: "id 1" });
  });
  await startWorker(page, { telemetry_level: "full" });
  await expect.poll(async () => (await status(page)).clientIp).toBe("192.0.2.4");
  const telemetry = page.waitForRequest("**/results/telemetry.php?*");
  await page.evaluate(() => window.worker.postMessage("abort"));
  const request = await telemetry;
  expect(request.postData()).toContain(JSON.stringify(rawIspInfo));
  expect(request.postData()).toContain("IP: " + JSON.stringify(ipResponse));
  expect(await status(page)).toMatchObject({ abortPending: true, clientIp: "", rawIspInfo: "", location: null });
  releaseTelemetry();
  await expect.poll(async () => (await status(page)).testState).toBe(5);
  expect(await status(page)).toMatchObject({ clientIp: "", rawIspInfo: "", location: null });
});

test("ignores an IP response that arrives after abort", async ({ page }) => {
  let release;
  let received;
  const requestReceived = new Promise((resolve) => { received = resolve; });
  const responseReleased = new Promise((resolve) => { release = resolve; });
  await page.route("**/backend/getIP.php?*", async (route) => {
    received();
    await responseReleased;
    await route.fulfill({ json: {
      processedString: "192.0.2.5",
      rawIspInfo: { org: "Example" },
      location: { city: "Example" }
    } });
  });
  await startWorker(page);
  await requestReceived;
  await page.evaluate(() => {
    window.workerErrors = [];
    window.worker.addEventListener("error", (event) => {
      window.workerErrors.push(event.message);
    });
  });
  await page.evaluate(() => window.worker.postMessage("abort"));
  await expect.poll(async () => (await status(page)).testState).toBe(5);
  const ipResponse = page.waitForResponse("**/backend/getIP.php?*");
  release();
  await ipResponse;
  await page.waitForTimeout(200);
  expect(await status(page)).toMatchObject({ testState: 5, clientIp: "", rawIspInfo: "", location: null });
  expect(await page.evaluate(() => window.workerErrors)).toEqual([]);
});

test("continues after an IP network error when not aborted", async ({ page }) => {
  await page.route("**/backend/getIP.php?*", (route) => route.abort());
  await startWorker(page, { test_order: "I" });
  await expect.poll(async () => (await status(page)).testState).toBe(4);
});

test("ignores an IP network error while abort telemetry is pending", async ({ page }) => {
  let releaseIp;
  let receivedIp;
  let releaseTelemetry;
  const ipReceived = new Promise((resolve) => { receivedIp = resolve; });
  const ipReleased = new Promise((resolve) => { releaseIp = resolve; });
  const telemetryReleased = new Promise((resolve) => { releaseTelemetry = resolve; });
  let downloads = 0;
  let telemetryRequests = 0;
  await page.route("**/backend/getIP.php?*", async (route) => {
    receivedIp();
    await ipReleased;
    await route.abort();
  });
  await page.route("**/backend/garbage.php?*", async (route) => {
    downloads++;
    await route.abort();
  });
  await page.route("**/results/telemetry.php?*", async (route) => {
    telemetryRequests++;
    await telemetryReleased;
    await route.fulfill({ body: "id 1" });
  });
  await startWorker(page, { test_order: "ID", telemetry_level: "full" });
  await ipReceived;
  const telemetry = page.waitForRequest("**/results/telemetry.php?*");
  await page.evaluate(() => window.worker.postMessage("abort"));
  await telemetry;
  expect(await status(page)).toMatchObject({ abortPending: true });
  const failedIp = page.waitForEvent("requestfailed", (request) => request.url().includes("/backend/getIP.php?"));
  releaseIp();
  await failedIp;
  await page.waitForTimeout(200);
  expect(await status(page)).toMatchObject({ abortPending: true, testState: 0 });
  expect(downloads).toBe(0);
  expect(telemetryRequests).toBe(1);
  releaseTelemetry();
  await expect.poll(async () => (await status(page)).testState).toBe(5);
});
