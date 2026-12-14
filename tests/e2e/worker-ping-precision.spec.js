const fs = require("node:fs");
const path = require("node:path");
const { test, expect } = require("@playwright/test");

const root = path.join(__dirname, "..", "..");
const speedtestWorker = fs.readFileSync(path.join(root, "speedtest_worker.js"), "utf8");
const stabilityWorker = fs.readFileSync(path.join(root, "stability_worker.js"), "utf8");

/*
  Loads a worker script into a blank page where the clock and XMLHttpRequest are scripted:
  every request takes the next value of `latencies` (in ms, the last one repeats) on a fake
  performance.now(). No network I/O happens, so the ping the worker computes is exact.
*/
async function loadWithScriptedPings(page, source, latencies) {
  await page.goto("about:blank");
  await page.evaluate(scripted => {
    let clock = 1000;
    let sent = 0;
    performance.now = () => clock;
    window.XMLHttpRequest = function () {
      this.open = () => {};
      this.abort = () => {};
      this.send = () => {
        const latency = scripted[Math.min(sent++, scripted.length - 1)];
        setTimeout(() => {
          clock += latency;
          this.onload();
        }, 0);
      };
    };
  }, latencies);
  await page.addScriptTag({ content: source });
}

async function runPingTest(page, latencies) {
  await loadWithScriptedPings(page, speedtestWorker, latencies);
  return await page.evaluate(async () => {
    const custom = { test_order: "P", count_ping: 6, ping_allowPerformanceApi: false };
    window.dispatchEvent(new MessageEvent("message", { data: "start " + JSON.stringify(custom) }));
    while (testState !== 4) await new Promise(resolve => setTimeout(resolve, 5));
    return { ping: pingStatus, jitter: jitterStatus };
  });
}

test.describe("ping precision", () => {
  test("speedtest_worker reports a ping below 1 ms", async ({ page }) => {
    // the first pong only starts the clock, the lowest of the following samples is the ping
    expect(await runPingTest(page, [0.5, 0.5, 0.25, 0.75, 0.5, 0.5])).toEqual({ ping: "0.25", jitter: "0.31" });
  });

  test("speedtest_worker replaces a 0 ms sample with the previous one", async ({ page }) => {
    expect(await runPingTest(page, [0.5, 0.5, 0, 0, 0, 0])).toEqual({ ping: "0.50", jitter: "0.00" });
  });

  test("speedtest_worker falls back to 1 ms when every sample is 0 ms", async ({ page }) => {
    expect(await runPingTest(page, [0])).toEqual({ ping: "1.00", jitter: "0.00" });
  });

  test("stability_worker keeps a ping below 1 ms and replaces 0 ms samples", async ({ page }) => {
    await loadWithScriptedPings(page, stabilityWorker, [0]);
    const result = await page.evaluate(() => {
      const recorded = [];
      for (const sample of [0, 0.25, 0, -1, 0.75]) {
        recordPing(sample);
        recorded.push(currentPing);
      }
      return { recorded, minPing, maxPing };
    });
    expect(result).toEqual({ recorded: [1, 0.25, 0.25, 0.25, 0.75], minPing: 0.25, maxPing: 1 });
  });

  test("stability_worker measures the local ping below 1 ms", async ({ page }) => {
    await loadWithScriptedPings(page, stabilityWorker, [0.25]);
    const ping = await page.evaluate(async () => {
      const custom = { duration: 1, ping_allowPerformanceApi: false };
      window.dispatchEvent(new MessageEvent("message", { data: "start " + JSON.stringify(custom) }));
      while (totalSamples === 0) await new Promise(resolve => setTimeout(resolve, 5));
      window.dispatchEvent(new MessageEvent("message", { data: "abort" }));
      return currentPing;
    });
    expect(ping).toBeCloseTo(0.25, 6);
  });
});
