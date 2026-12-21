const {
  chromium,
  expect,
} = require("../saas/web/node_modules/@playwright/test");
const crypto = require("crypto");
const templates = JSON.parse(require("child_process").execFileSync(
  "go", ["run", "./scripts/testdata/render-challenge.go"], { encoding: "utf8" }
));
let locale = "zh-CN";
const label = (zh, en) => locale === "zh-CN" ? zh : en;
const seed = "rrs-diagnostic-2";
async function run(browser, name, setup, mode = "success") {
  const page = await browser.newPage({ locale });
  page.setDefaultTimeout(6000);
  if (setup) await page.addInitScript(setup);
  let posts = 0,
    navs = 0;
  const errors = [];
  page.on("pageerror", (e) => errors.push(e.message));
  await page.route("https://challenge.test/**", async (route) => {
    if (route.request().url().endsWith("/__verify")) {
      posts++;
      const body = JSON.parse(route.request().postData());
      if (
        !crypto
          .createHash("sha256")
          .update(body.seed + body.nonce)
          .digest("hex")
          .startsWith("000")
      )
        throw Error("invalid proof");
      if (mode === "network") {
        await route.abort();
        return;
      }
      if (mode === "request-timeout") return;
      if (mode === "expired" && posts === 1) {
        await route.fulfill({ status: 400, body: '{"error":"bad_seed"}' });
        return;
      }
      await route.fulfill({ status: 200, body: '{"ok":true}' });
      return;
    }
    navs++;
    if (
      posts > 0 &&
      (mode === "success" ||
        mode === "bfcache" ||
        (mode === "expired" && posts > 1))
    ) {
      await route.fulfill({
        contentType: "text/html; charset=utf-8",
        body: "<h1>已进入站点</h1>",
      });
      return;
    }
    await route.fulfill({
      contentType: "text/html; charset=utf-8",
      body: templates[locale]
        .replace("__SEED__", seed + "-" + navs)
        .replace("__DIFFICULTY__", "3"),
    });
  });
  const start = Date.now();
  await page.goto("https://challenge.test/");
  if (mode === "bfcache") {
    await page.evaluate(() => {
      window.dispatchEvent(
        new PageTransitionEvent("pagehide", { persisted: true }),
      );
      window.dispatchEvent(
        new PageTransitionEvent("pageshow", { persisted: true }),
      );
    });
  }
  if (mode === "success" || mode === "bfcache") {
    await expect(
      page.getByRole("heading", { name: "已进入站点" }),
    ).toBeVisible();
    expect(posts).toBe(1);
    expect(navs).toBe(mode === "bfcache" ? 3 : 2);
  } else {
    await expect(page.getByRole("button", { name: label("重新验证", "Verify again") })).toBeVisible();
    if (mode === "timeout") {
      await expect(page.locator("#state")).toContainText(label("超时", "timed out"));
      expect(posts).toBe(0);
    }
    if (mode === "unsupported") {
      await expect(page.locator("#state")).toContainText(label("浏览器", "browser"));
      expect(posts).toBe(0);
    }
    if (mode === "request-timeout") {
      await expect(page.locator("#state")).toContainText(label("网络请求超时", "Network request timed out"));
      expect(posts).toBe(1);
    }
    if (mode === "network") {
      await expect(page.locator("#state")).toContainText(label("网络", "Network"));
      expect(posts).toBe(1);
    }
    if (mode === "expired") {
      await expect(page.locator("#state")).toContainText(label("过期", "expired"));
      await page.getByRole("button", { name: label("重新验证", "Verify again") }).click();
      await expect(
        page.getByRole("heading", { name: "已进入站点" }),
      ).toBeVisible();
      expect(posts).toBe(2);
    }
  }
  expect(errors).toEqual([]);
  console.log("PASS", locale, name, Date.now() - start + "ms");
  await page.close();
}
(async () => {
  const browser = await chromium.launch({
    headless: true,
    executablePath:
      process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE ||
      "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome",
  });
  try {
   for (locale of ["zh-CN", "en"]) {
    const noJS = await browser.newPage({ javaScriptEnabled: false, locale });
    await noJS.route("https://challenge.test/**", route => route.fulfill({ contentType: "text/html; charset=utf-8", body: templates[locale] }));
    await noJS.goto("https://challenge.test/");
    await expect(noJS.locator("html")).toHaveAttribute("lang", locale);
    await expect(noJS.locator("noscript p")).toContainText(label("此页面需要 JavaScript 支持。", "JavaScript is required"));
    await noJS.close();
    console.log("PASS", locale, "no JavaScript guidance");
    await run(browser, "worker proof and reload");
    await run(browser, "worker unavailable fallback", () => {
      window.Worker = class {
        constructor() {
          throw Error("blocked");
        }
      };
    });
    await run(browser, "worker asynchronous error fallback", () => {
      window.Worker = class {
        postMessage() {
          this.onerror({ preventDefault() {} });
        }
        terminate() {}
      };
    });
    await run(
      browser,
      "page restore gets fresh challenge",
      () => {
        if (!sessionStorage.getItem("restored")) {
          sessionStorage.setItem("restored", "1");
          window.Worker = class {
            postMessage() {}
            terminate() {}
          };
        }
      },
      "bfcache",
    );
    await run(browser, "expired seed and retry", null, "expired");
    await run(browser, "verification network failure", null, "network");
    await run(
      browser,
      "calculation timeout",
      () => {
        window.Worker = class {
          postMessage() {}
          terminate() {}
        };
        const timer = window.setTimeout;
        window.setTimeout = (fn, delay, ...args) =>
          timer(fn, delay === 30000 ? 50 : delay, ...args);
      },
      "timeout",
    );
    await run(
      browser,
      "verification request timeout",
      () => {
        const timer = window.setTimeout;
        window.setTimeout = (fn, delay, ...args) =>
          timer(fn, delay === 8000 ? 50 : delay, ...args);
      },
      "request-timeout",
    );
    await run(
      browser,
      "unsupported crypto",
      () => Object.defineProperty(crypto, "subtle", { value: undefined }),
      "unsupported",
    );
   }
  } finally {
    await browser.close();
  }
})().catch((e) => {
  console.error(e);
  process.exit(1);
});
