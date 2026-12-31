const fs = require("node:fs");
const path = require("node:path");
const { test, expect } = require("@playwright/test");
const { baseUrls } = require("./helpers/env");

const staticRepositoryUrl = "http://127.0.0.1:18184";
const pageUrl = `${staticRepositoryUrl}/index-modern.html`;
const languages = ["en", "sv", "pt", "es", "de", "zh", "zh-hant"];
const root = path.resolve(__dirname, "../..");

const singleServerList = [
  {
    name: "Test server",
    server: "//127.0.0.1:18184/",
    dlURL: "garbage.php",
    ulURL: "empty.php",
    pingURL: "empty.php",
    getIpURL: "getIP.php",
    sponsorName: "Test sponsor",
    sponsorURL: "https://example.com/"
  }
];

// A single server is shown without reachability checks, so the page reaches the READY state offline
async function openPage(page) {
  await page.route("**/server-list.json", route => route.fulfill({ json: singleServerList }));
  await page.goto(pageUrl);
  await expect(page.locator("#start-button")).not.toHaveText("Loading...");
}

test.describe("Localization of the modern page", () => {
  test.describe("English browser", () => {
    test.use({ locale: "en-US" });

    test("shows the English text of the page and lists the supported languages", async ({ page }) => {
      await openPage(page);
      await expect(page.locator("main > h1")).toHaveText("Free and Open Source Speedtest.");
      await expect(page.locator("#start-button")).toHaveText("Let's start");
      await expect(page.locator("html")).toHaveAttribute("lang", "en");
      await expect(page.locator("[data-language-select] option")).toHaveText([
        "English",
        "Svenska",
        "Português",
        "Español",
        "Deutsch",
        "简体中文",
        "繁體中文"
      ]);
    });

    test("changes language from the selector, keeps it after a reload and goes back to English", async ({ page }) => {
      await openPage(page);
      const select = page.locator("[data-language-select]");

      await select.selectOption("pt");
      await expect(page.locator("main > h1")).toHaveText("Teste de velocidade livre e de código aberto.");
      await expect(page.locator("html")).toHaveAttribute("lang", "pt");
      await expect(page).toHaveTitle(/código aberto/);
      await expect(page.locator("#start-button")).toHaveText("Vamos começar");
      await expect(page.locator("#sponsor")).toHaveText("Patrocinador: Test sponsor");
      await expect(page.locator("#sponsor a")).toHaveAttribute("href", "https://example.com/");
      await expect(page.locator("#selected-server")).toHaveText("Test server");

      await page.reload();
      await expect(page.locator("main > h1")).toHaveText("Teste de velocidade livre e de código aberto.");
      await expect(select).toHaveValue("pt");

      await select.selectOption("en");
      await expect(page.locator("main > h1")).toHaveText("Free and Open Source Speedtest.");
      await expect(page.locator("#start-button")).toHaveText("Let's start");
      await expect(page.locator("#sponsor")).toHaveText("Sponsor: Test sponsor");
    });

    test("translates the privacy policy, the alt texts and the label of the selector", async ({ page }) => {
      await openPage(page);
      await page.locator("[data-language-select]").selectOption("es");
      await expect(page.locator("#privacy h1")).toHaveText("Política de Privacidad");
      await expect(page.locator("#close-privacy")).toHaveText("Cerrar");
      await expect(page.locator("#privacy a[href^='mailto:']")).toHaveText("TO BE FILLED BY DEVELOPER");
      await expect(page.locator("#share .close-dialog img")).toHaveAttribute("alt", "Cerrar");
      await expect(page.locator("[data-language-select]")).toHaveAttribute("aria-label", "Idioma");
    });

    test("keeps the page in English when the translation cannot be loaded", async ({ page }) => {
      await page.route("**/frontend/locales/sv.json", route => route.abort());
      await openPage(page);
      await page.locator("[data-language-select]").selectOption("sv");
      await expect(page.locator("main > h1")).toHaveText("Free and Open Source Speedtest.");
      await expect(page.locator("#start-button")).toHaveText("Let's start");
    });

    test("starts in English when the localization script cannot be loaded", async ({ page }) => {
      await page.route("**/frontend/javascript/i18n.js", route => route.abort());
      await openPage(page);
      await expect(page.locator("#start-button")).toHaveText("Let's start");
      await expect(page.locator("#selected-server")).toHaveText("Test server");
    });
  });

  test.describe("English browser, catalogs that misbehave", () => {
    test.use({ locale: "en-US" });

    test("the latest choice wins when the catalogs arrive out of order", async ({ page }) => {
      await page.route("**/frontend/locales/sv.json", async route => {
        await new Promise(resolve => setTimeout(resolve, 1000));
        await route.continue();
      });
      await openPage(page);
      const select = page.locator("[data-language-select]");
      const swedishArrived = page.waitForResponse("**/frontend/locales/sv.json");
      await select.selectOption("sv");
      await select.selectOption("pt");
      await expect(page.locator("main > h1")).toHaveText("Teste de velocidade livre e de código aberto.");
      await swedishArrived;
      await page.waitForTimeout(200);
      await expect(page.locator("main > h1")).toHaveText("Teste de velocidade livre e de código aberto.");
      await expect(select).toHaveValue("pt");
      expect(await page.evaluate(() => localStorage.getItem("librespeed-language"))).toBe("pt");
    });

    test("the selector goes back to the language shown when a change fails", async ({ page }) => {
      await openPage(page);
      const select = page.locator("[data-language-select]");
      await select.selectOption("pt");
      await expect(page.locator("main > h1")).toHaveText("Teste de velocidade livre e de código aberto.");

      await page.route("**/frontend/locales/en.json", route => route.abort());
      await select.selectOption("en");
      await expect(select).toHaveValue("pt");
      await expect(page.locator("main > h1")).toHaveText("Teste de velocidade livre e de código aberto.");
    });

    test("a malformed catalog leaves the active language and render loop intact", async ({ page }) => {
      await page.route("**/frontend/locales/sv.json", route =>
        route.fulfill({ contentType: "application/json", body: "null" })
      );
      await openPage(page);
      const select = page.locator("[data-language-select]");
      await select.selectOption("pt");
      await expect(page.locator("#start-button")).toHaveText("Vamos começar");
      await select.selectOption("sv");
      await expect(select).toHaveValue("pt");
      await expect(page.locator("html")).toHaveAttribute("lang", "pt");
      await select.selectOption("en");
      await expect(page.locator("#start-button")).toHaveText("Let's start");
    });

    test("missing or non-string catalog entries fall back to English", async ({
      page
    }) => {
      await page.route("**/frontend/locales/sv.json", route =>
        route.fulfill({ json: { "brand.title": "Svensk rubrik", "button.start": 42 } })
      );
      await openPage(page);
      const select = page.locator("[data-language-select]");
      await select.selectOption("pt");
      await expect(page.locator("main > p.tagline")).toContainText("Sem Flash");
      await select.selectOption("sv");
      await expect(page.locator("main > h1")).toHaveText("Svensk rubrik");
      await expect(page.locator("main > p.tagline")).toHaveText("No Flash, No Java, No Websockets, No Bullsh*t");
      await expect(page.locator("#start-button")).toHaveText("Let's start");
    });
  });

  test.describe("Swedish browser", () => {
    test.use({ locale: "sv-SE" });

    test("uses the language of the browser, without a flash of English", async ({ page }) => {
      await openPage(page);
      await expect(page.locator("main > h1")).toHaveText("Gratis hastighetstest med öppen källkod.");
      await expect(page.locator("html")).toHaveAttribute("lang", "sv");
      await expect(page.locator("html")).not.toHaveAttribute("data-i18n-pending", "");
      await expect(page.locator("#start-button")).toHaveText("Låt oss börja");
      await expect(page.locator("[data-language-select]")).toHaveValue("sv");
    });

    test("shows the page in English when the catalog stalls, and translates it when the catalog arrives", async ({
      page
    }) => {
      await page.route("**/frontend/locales/sv.json", async route => {
        await new Promise(resolve => setTimeout(resolve, 4500));
        await route.continue();
      });
      await openPage(page);
      await expect(page.locator("main > h1")).toBeVisible();
      await expect(page.locator("main > h1")).toHaveText("Free and Open Source Speedtest.");
      await expect(page.locator("main > h1")).toHaveText("Gratis hastighetstest med öppen källkod.");
    });

    for (const [catalogLoads, outcome, message] of [
      [true, "the Swedish catalog loads", "Det går inte att nå någon av hastighetstestets servrar"],
      [false, "the fallback deadline expires", "Can't reach any of the speedtest servers!"]
    ]) {
      test(`shows the no-server alert after ${outcome}`, async ({ page }) => {
        const now = new Date();
        await page.clock.install({ time: now });
        await page.clock.pauseAt(new Date(now.getTime() + 1000));
        const dialogs = [];
        page.on("dialog", async dialog => {
          dialogs.push(dialog.message());
          await dialog.dismiss();
        });
        let releaseCatalog;
        const catalog = new Promise(resolve => { releaseCatalog = resolve; });
        await page.route("**/frontend/locales/sv.json", async route => {
          await catalog;
          await route.continue();
        });
        await page.route("**/server-list.json", route =>
          route.fulfill({ json: [singleServerList[0], { ...singleServerList[0], name: "Other server" }] })
        );
        await page.route("**/empty.php*", route => route.abort());
        await page.goto(pageUrl);
        try {
          await expect(page.locator("ul.servers li")).toHaveCount(2);
          expect(dialogs).toEqual([]);
          if (catalogLoads) {
            releaseCatalog();
          } else {
            await page.clock.fastForward(3000);
          }
          await expect.poll(() => dialogs[0]).toContain(message);
        } finally {
          releaseCatalog();
        }
      });
    }
  });

  test.describe("German browser", () => {
    test.use({ locale: "de-DE" });

    test("loads the German catalog for a regional browser locale", async ({ page }) => {
      await openPage(page);
      await expect(page.locator("main > h1")).toHaveText("Kostenloser Open-Source-Speedtest.");
      await expect(page.locator("html")).toHaveAttribute("lang", "de");
      await expect(page.locator("[data-language-select]")).toHaveValue("de");
      await expect(page.locator("#start-button")).toHaveText("Test starten");
      await expect(page.locator("#privacy h1")).toHaveText("Datenschutzerklärung");
    });
  });

  test.describe("Chinese browser", () => {
    test.use({ locale: "zh-CN" });

    test("loads the Chinese catalog for a regional browser locale", async ({ page }) => {
      await openPage(page);
      await expect(page.locator("main > h1")).toHaveText("免费开源测速。");
      await expect(page.locator("html")).toHaveAttribute("lang", "zh");
      await expect(page.locator("[data-language-select]")).toHaveValue("zh");
      await expect(page.locator("#start-button")).toHaveText("开始测试");
    });
  });

  test.describe("Traditional Chinese browser", () => {
    test.use({ locale: "zh-TW" });

    test("loads the Traditional Chinese catalog for a regional browser locale", async ({ page }) => {
      await openPage(page);
      await expect(page.locator("main > h1")).toHaveText("免費開源測速。");
      await expect(page.locator("html")).toHaveAttribute("lang", "zh-hant");
      await expect(page.locator("[data-language-select]")).toHaveValue("zh-hant");
      await expect(page.locator("#start-button")).toHaveText("開始測試");
    });
  });

  test.describe("Browser in a language without a catalog", () => {
    test.use({ locale: "ja-JP" });

    test("falls back to English", async ({ page }) => {
      await openPage(page);
      await expect(page.locator("main > h1")).toHaveText("Free and Open Source Speedtest.");
      await expect(page.locator("html")).toHaveAttribute("lang", "en");
      await expect(page.locator("[data-language-select]")).toHaveValue("en");
    });
  });

  test.describe("Docker image with the default TITLE and TAGLINE", () => {
    test.use({ locale: "pt-BR" });

    test("translates the title, the heading and the tagline", async ({ page }) => {
      await page.goto(`${baseUrls.standalone}/index-modern.html`);
      await expect(page.locator("main > h1")).toHaveText("Teste de velocidade livre e de código aberto.");
      await expect(page.locator("main > p.tagline")).toHaveText("Sem Flash, sem Java, sem Websockets, sem enrolação");
      await expect(page).toHaveTitle(/código aberto/);
    });
  });

  test("every catalog has the keys of the English one, and the pages only use keys that exist", () => {
    const catalog = id => JSON.parse(fs.readFileSync(path.join(root, `frontend/locales/${id}.json`), "utf8"));
    const english = Object.keys(catalog("en"));

    for (const id of languages) {
      expect(Object.keys(catalog(id)), `${id}.json`).toEqual(english);
    }

    const sources = ["index-modern.html", "frontend/index.html", "frontend/javascript/index.js"]
      .map(file => fs.readFileSync(path.join(root, file), "utf8"))
      .join("\n");
    const used = [
      ...[...sources.matchAll(/data-i18n="([^"]+)"/g)].map(match => match[1]),
      ...[...sources.matchAll(/data-i18n-attr="([^"]+)"/g)].flatMap(match =>
        match[1].split(",").map(binding => binding.split(":")[1])
      ),
      ...[...sources.matchAll(/\bt\(\s*"([\w.-]+)"/g)].map(match => match[1])
    ];
    expect(used.length).toBeGreaterThan(40);
    for (const key of used) {
      expect(english, key).toContain(key);
    }
  });

  test("every better catalog has the keys of the English one", () => {
    const catalog = id => JSON.parse(fs.readFileSync(path.join(root, `frontend/better/locales/${id}.json`), "utf8"));
    const english = Object.keys(catalog("en")).sort();

    for (const id of languages) {
      expect(Object.keys(catalog(id)).sort(), `better/${id}.json`).toEqual(english);
    }
  });
});
