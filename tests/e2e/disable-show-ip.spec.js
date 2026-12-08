const { test, expect } = require('@playwright/test');
const { baseUrls } = require('./helpers/env');

test.describe('DISABLE_SHOW_IP', () => {
  test('default deployment still reports the client IP', async ({ request }) => {
    const response = await request.get(`${baseUrls.standalone}/backend/getIP.php`);
    expect(response.ok()).toBeTruthy();
    await expect(response.json()).resolves.toMatchObject({
      processedString: expect.not.stringMatching(/^$/),
    });
  });

  test('getIP.php sends no client IP when the option is enabled', async ({ request }) => {
    const response = await request.get(`${baseUrls.standaloneNoIp}/backend/getIP.php`);
    expect(response.ok()).toBeTruthy();
    expect(await response.json()).toEqual({
      processedString: '',
      rawIspInfo: '',
    });
  });

  test('ISP query parameters are ignored when the option is enabled', async ({ request }) => {
    const response = await request.get(
      `${baseUrls.standaloneNoIp}/backend/getIP.php?isp=true&distance=km`
    );
    expect(response.ok()).toBeTruthy();
    expect(await response.json()).toEqual({
      processedString: '',
      rawIspInfo: '',
    });
  });
});
