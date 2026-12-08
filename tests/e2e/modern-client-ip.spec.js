const { test, expect } = require('@playwright/test');
const { baseUrls } = require('./helpers/env');

// These cases drive the modern renderer with synthetic worker updates, so they
// run in a normal page and never touch a test backend.
async function pushUpdate(page, data) {
  await page.evaluate(payload => {
    testState.testData = payload;
    testState.testDataDirty = true;
  }, data);
  // The rendering loop runs on requestAnimationFrame, so wait for it to pick
  // the update up before asserting on the DOM.
  await page.waitForFunction(() => testState.testDataDirty === false);
}

function updateWith(clientIp) {
  return {
    testState: 3,
    dlStatus: '10',
    ulStatus: '5',
    pingStatus: '12',
    jitterStatus: '1',
    clientIp
  };
}

test.describe('modern renderer address display', () => {
  test('renders the address reported by the selected server', async ({ page }) => {
    await page.goto(`${baseUrls.standalone}/index-modern.html`);
    await pushUpdate(page, updateWith('203.0.113.9 - Example ISP'));

    const warning = page.locator('#privacy-warning');
    await expect(warning).toContainText('203.0.113.9 - Example ISP');
    await expect(warning).not.toHaveClass(/hidden/);
  });

  test('drops the previous address when the next server reports none', async ({ page }) => {
    await page.goto(`${baseUrls.standalone}/index-modern.html`);
    await pushUpdate(page, updateWith('203.0.113.9 - Example ISP'));
    await expect(page.locator('#privacy-warning')).toContainText('203.0.113.9');

    await pushUpdate(page, updateWith(''));

    const warning = page.locator('#privacy-warning');
    await expect(warning).not.toContainText('203.0.113.9');
    // Telemetry is off for this container, so the notice goes back to hidden
    // instead of showing an empty line where the address used to be.
    await expect(warning).toHaveClass(/hidden/);
  });
});
