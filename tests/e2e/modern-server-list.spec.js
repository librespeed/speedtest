const { test, expect } = require("@playwright/test");

const staticRepositoryUrl = "http://127.0.0.1:18184";
const testPoint = {
  server: `${staticRepositoryUrl}/`,
  dlURL: "garbage.php",
  ulURL: "empty.php",
  pingURL: "empty.php",
  getIpURL: "getIP.php"
};

test("modern server list renders names as text and links only web URLs", async ({ page }) => {
  const name = "Test <b>server</b>";
  const sponsorName = "Test <em>sponsor</em>";
  const sponsorURL = "//example.com/sponsor";
  await page.route("**/server-list.json", route =>
    route.fulfill({
      json: [
        { ...testPoint, name, sponsorName, sponsorURL },
        { ...testPoint, name: "Other", sponsorName: "Other sponsor", sponsorURL: "javascript:" }
      ]
    })
  );
  await page.route("**/empty.php*", route => route.fulfill({ status: 200, body: "" }));
  await page.goto(`${staticRepositoryUrl}/index-modern.html`);

  const selector = page.locator(".server-selector");
  const dropdown = selector.locator(".servers");
  await expect(dropdown.locator("a")).toHaveText(["Other (Other sponsor)", `${name} (${sponsorName})`]);
  await expect(dropdown.locator("a span").last()).toHaveText(`(${sponsorName})`);

  const sponsor = selector.locator("#sponsor");
  await selector.locator(".chosen").click();
  await dropdown.locator("a").last().click();
  await expect(selector.locator("#selected-server")).toHaveText(name);
  await expect(sponsor.locator("a")).toHaveText(sponsorName);
  await expect(sponsor.locator("a")).toHaveAttribute("href", sponsorURL);

  await selector.locator(".chosen").click();
  await dropdown.locator("a").first().click();
  await expect(sponsor).toHaveText("Sponsor: Other sponsor");
  await expect(sponsor.locator("a")).toHaveCount(0);
});
