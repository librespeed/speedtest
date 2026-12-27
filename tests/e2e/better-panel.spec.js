const { test, expect } = require("@playwright/test");

const staticRepositoryUrl = "http://127.0.0.1:18184";

async function openPanel(page, path, query = "") {
  await page.route("**/server-list.json*", route => route.fulfill({ json: [] }));
  await page.goto(`${staticRepositoryUrl}${path}${query}`);
  await page.locator(".panel-button").click();
  await expect(page.locator(".panel-box")).toBeVisible();
}

// The sections are an accordion: the heading of a section is a button, and its options show while it is open
function heading(page, section) {
  return page.locator(`[data-panel-section="${section}"] > .panel-section-title`);
}

async function openSection(page, section) {
  if ((await heading(page, section).getAttribute("aria-expanded")) !== "true") await heading(page, section).click();
}

function sectionTitles(page) {
  return page.locator(".panel-main .panel-section-title");
}

function itemsOf(page, section) {
  return page.locator(`[data-panel-section="${section}"] > .panel-section-body > .panel-item`);
}

test("the panel of the speed test page has four sections in order, without the chart style", async ({ page }) => {
  await openPanel(page, "/index-better.html");
  await expect(sectionTitles(page)).toHaveText(["Appearance", "Page", "Accessibility", "Language"]);
  const ids = section => itemsOf(page, section).evaluateAll(nodes => nodes.map(node => node.dataset.panelItem));
  expect(await ids("appearance")).toEqual(["mode", "brand", "radius-button", "radius-card"]);
  expect(await ids("page")).toEqual(["icons", "background", "font", "footer"]);
  expect(await ids("accessibility")).toEqual(["text-size", "contrast"]);
  expect(await ids("language")).toEqual(["language"]);
  await expect(page.locator(".panel-main .panel-title")).toHaveText([
    "Mode",
    "Brand color",
    "Button rounding",
    "Box rounding",
    "Icons",
    "Background",
    "Font",
    "Footer style",
    "Text size"
  ]);
});

test("the stability page adds the chart style at the end of the page section", async ({ page }) => {
  await openPanel(page, "/stability-better.html");
  await expect(sectionTitles(page)).toHaveText(["Appearance", "Page", "Accessibility", "Language"]);
  const ids = await itemsOf(page, "page").evaluateAll(nodes => nodes.map(node => node.dataset.panelItem));
  expect(ids).toEqual(["icons", "background", "font", "footer", "chart"]);
});

test("one section is open at a time, and the first one is open at the start", async ({ page }) => {
  await openPanel(page, "/index-better.html");
  const states = () => sectionTitles(page).evaluateAll(nodes => nodes.map(node => node.getAttribute("aria-expanded")));
  expect(await states()).toEqual(["true", "false", "false", "false"]);
  await expect(page.getByRole("radio", { name: "Light", exact: true })).toBeVisible();
  await expect(page.getByRole("radio", { name: "Sora" })).toBeHidden();

  await heading(page, "page").click();
  expect(await states()).toEqual(["false", "true", "false", "false"]);
  await expect(page.getByRole("radio", { name: "Sora" })).toBeVisible();
  await expect(page.getByRole("radio", { name: "Light", exact: true })).toBeHidden();

  // A click on the open section closes it, and every section can be closed
  await heading(page, "page").click();
  expect(await states()).toEqual(["false", "false", "false", "false"]);
});

test("the section that was open is open again after a reload", async ({ page }) => {
  await openPanel(page, "/index-better.html");
  await heading(page, "language").click();
  await page.reload();
  await page.locator(".panel-button").click();
  await expect(heading(page, "language")).toHaveAttribute("aria-expanded", "true");
  await expect(heading(page, "appearance")).toHaveAttribute("aria-expanded", "false");
});

test("the panel is short: only one section shows its options", async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 });
  await openPanel(page, "/stability-better.html");
  for (const section of ["appearance", "page", "accessibility", "language"]) {
    await openSection(page, section);
    const height = await page.locator(".panel-main").evaluate(node => node.scrollHeight);
    expect(height).toBeLessThan(560);
  }
});

test("the sections are named groups for screen readers", async ({ page }) => {
  await openPanel(page, "/index-better.html");
  const appearance = page.getByRole("group", { name: "Appearance", exact: true });
  await expect(appearance.getByRole("radio", { name: "Light", exact: true })).toBeVisible();
  await openSection(page, "language");
  const language = page.getByRole("group", { name: "Language", exact: true });
  await expect(language.getByRole("radio", { name: "Español" })).toBeVisible();
  await expect(heading(page, "language")).toHaveAttribute("aria-controls", "panel-section-body-language");
});

test("the section headings follow the language of the page", async ({ page }) => {
  await openPanel(page, "/stability-better.html", "?lang=pt");
  await expect(sectionTitles(page)).toHaveText(["Aparência", "Página", "Acessibilidade", "Idioma"]);
  await page.goto(`${staticRepositoryUrl}/stability-better.html?lang=es`);
  await page.locator(".panel-button").click();
  await expect(sectionTitles(page)).toHaveText(["Apariencia", "Página", "Accesibilidad", "Idioma"]);
  await page.goto(`${staticRepositoryUrl}/stability-better.html?lang=sv`);
  await page.locator(".panel-button").click();
  await expect(sectionTitles(page)).toHaveText(["Utseende", "Sida", "Tillgänglighet", "Språk"]);
});

test("the packs of the background open in the second column while the page section is open", async ({ page }) => {
  await openPanel(page, "/index-better.html");
  await openSection(page, "page");
  await expect(page.locator(".panel-side")).toBeHidden();
  await page.getByRole("radio", { name: "Packs" }).click();
  await expect(page.locator(".panel-side")).toBeVisible();
  await expect(page.locator(".panel-side .panel-side-heading")).toHaveText("Background");
  await expect(page.locator(".panel-side .panel-title")).toHaveText(["Packs", "Show a new photo"]);

  // The second column belongs to the page section: it goes away with it and comes back with it
  await heading(page, "appearance").click();
  await expect(page.locator(".panel-side")).toBeHidden();
  await heading(page, "page").click();
  await expect(page.locator(".panel-side")).toBeVisible();

  await page.getByRole("radio", { name: "None" }).click();
  await expect(page.locator(".panel-side")).toBeHidden();
});

test("high contrast hides the appearance section and keeps the others", async ({ page }) => {
  await openPanel(page, "/index-better.html");
  await openSection(page, "accessibility");
  await page.getByRole("button", { name: "High contrast" }).click();
  await expect(page.locator('[data-panel-section="appearance"]')).toBeHidden();
  await expect(page.locator('[data-panel-section="page"]')).toBeVisible();
  await expect(page.locator('[data-panel-section="page"]')).toHaveCSS("border-top-width", "0px");
});

test("the arrows move and choose inside a group, with one tab stop", async ({ page }) => {
  await openPanel(page, "/index-better.html?theme=light");
  const radios = page.locator('[data-panel-item="mode"] [role="radio"]');
  await expect(page.locator('[data-panel-item="mode"] [role="radio"][tabindex="0"]')).toHaveCount(1);
  await page.locator('[data-panel-item="mode"] [role="radio"][aria-checked="true"]').press("ArrowRight");
  await expect(radios.nth(2)).toHaveAttribute("aria-checked", "true");
  await expect(radios.nth(2)).toBeFocused();
});

test("turning high contrast on never leaves every section closed", async ({ page }) => {
  await page.addInitScript(() => window.localStorage.setItem("librespeed-better-panel-section", "appearance"));
  await page.addInitScript(() => window.localStorage.setItem("librespeed-better-contrast", "1"));
  await openPanel(page, "/index-better.html");
  await page.evaluate(() => document.documentElement.classList.add("high-contrast"));
  await page.evaluate(() => window.dispatchEvent(new Event("accessibilitychange")));
  await expect(page.locator('[data-panel-section="page"] > .panel-section-title')).toHaveAttribute(
    "aria-expanded",
    "true"
  );
});

test("without icons the theme button keeps a sign", async ({ page }) => {
  await page.route("**/icons/subset.json", route => route.abort());
  await openPanel(page, "/index-better.html");
  await expect(page.locator(".panel-button")).not.toBeEmpty();
});

test("the names of the photo packs follow the language", async ({ page }) => {
  await openPanel(page, "/index-better.html?lang=pt");
  await openSection(page, "page");
  await page.locator('[data-panel-item="background"] [role="radio"]').nth(1).click();
  await expect(page.locator('[data-panel-item="background-packs"] button').last()).toHaveText("Cantos tranquilos");
});

test("with the data saver on, no photo is fetched", async ({ page }) => {
  await page.addInitScript(() => Object.defineProperty(navigator, "connection", { value: { saveData: true } }));
  const photos = [];
  page.on("request", request => request.url().endsWith(".webp") && photos.push(request.url()));
  await openPanel(page, "/index-better.html?background=dusk-blur");
  await page.waitForTimeout(500);
  expect(photos).toEqual([]);
});

// The page with a background already chosen, in the light theme
async function openWithBackground(page, saved) {
  await page.emulateMedia({ colorScheme: "light" });
  await page.addInitScript(value => {
    window.localStorage.setItem("librespeed-better-bg", value);
  }, JSON.stringify(saved));
  await openPanel(page, "/index-better.html");
  await expect(page.locator(".bg-photo")).toHaveClass(/bg-ready/);
}

function savedBackground(page) {
  return page.evaluate(() => JSON.parse(window.localStorage.getItem("librespeed-better-bg")));
}

test("choosing how often the photo changes ends a pause", async ({ page }) => {
  await openWithBackground(page, { mode: "packs", every: 300 });
  await page.evaluate(() => {
    LibreSpeedBackground.setPaused(true);
    LibreSpeedBackground.setEvery(0);
  });
  expect((await savedBackground(page)).paused).toBe(false);
});

test("a theme option keeps the photo when the packs have none of the wanted tone", async ({ page }) => {
  await openWithBackground(page, { mode: "packs", every: -1, packs: ["dark"] });
  const before = (await savedBackground(page)).history;
  await page.evaluate(() => {
    for (let i = 0; i < 5; i++) window.dispatchEvent(new Event("themechange"));
  });
  expect((await savedBackground(page)).history).toEqual(before);
});

test("high contrast keeps its black page with a photo chosen", async ({ page }) => {
  await openWithBackground(page, { mode: "packs", every: -1 });
  await page.evaluate(() => document.documentElement.classList.add("high-contrast"));
  await expect(page.locator(".bg-photo")).toBeHidden();
  await expect(page.locator("body")).toHaveCSS("background-color", "rgb(0, 0, 0)");
});
