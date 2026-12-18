// Run with playwright installed: node smoke.cjs (CHROMIUM_PATH can override).
const assert = require("node:assert/strict");
const { pathToFileURL } = require("node:url");
const { join } = require("node:path");
const { chromium } = require("playwright");

(async () => {
  const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
  try {
    for (const width of [320, 360, 390, 1280]) {
      const page = await browser.newPage({ viewport: { width, height: 800 }, offline: true, isMobile: width < 760, hasTouch: width < 760 });
      const errors = [];
      page.on("pageerror", (error) => errors.push(error.message));
      await page.goto(pathToFileURL(join(__dirname, "index.html")).href);
      const q = (selector) => page.locator(selector);
      const number = (value) => value.replace(/[٠-٩]/g, (n) => String(n.charCodeAt(0) & 15)).replace(/[^0-9]/g, "");
      assert.equal(await q("html").getAttribute("dir"), "rtl");
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
      assert.equal(await q("#pay").isDisabled(), true);
      await q("#search").fill("غير موجود");
      assert.match(await q("#search-status").textContent(), /لم نجد/);
      await q("#search").fill("٩٩٩");
      await q("#search").press("Enter");
      assert.equal(await q("#pay").isDisabled(), true);
      await q("#search").fill("٢٠٠٠٠٠٠٠٠٠٠٢٢");
      await q("#search").press("Enter");
      assert.equal(number(await q("#total").textContent()), "600");
      await q("#scan").click();
      assert.equal(number(await q("#total").textContent()), "800");
      await q("#cart .plus").first().click();
      assert.equal(await q("#cart .plus").first().evaluate((el) => el === document.activeElement), true);
      assert.equal(number(await q("#total").textContent()), "1000");
      await q("#cart .minus").first().click();
      assert.equal(number(await q("#total").textContent()), "800");
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
      assert.equal(await q(".action-bar").evaluate((el) => getComputedStyle(el).position), width < 760 ? "fixed" : "static");
      assert.ok((await q("#pay").boundingBox()).height >= 44);
      await q("#pay").click();
      assert.equal(await q("#cash").evaluate((el) => el === document.activeElement), true);
      await q("#cash").fill("٧٠٠");
      await q('#payment button[value=confirm]').click();
      assert.equal(await q("#cash").getAttribute("aria-invalid"), "true");
      assert.equal(await q("#payment").isVisible(), true);
      await q("#cash").press("Escape");
      assert.equal(await q("#payment").isVisible(), false);
      assert.equal(await q("#pay").evaluate((el) => el === document.activeElement), true);
      await q("#pay").click();
      await q("#cash").fill("۱۰۰۰");
      await q('#payment button[value=confirm]').click();
      assert.equal(await q("#receipt").isVisible(), true);
      assert.match(await q("#receipt-result").textContent(), /الباقي/);
      assert.equal(number(await q("#receipt-result").textContent()), "800200");
      await q("#receipt button").click();
      await page.waitForFunction(() => document.activeElement?.id === "search");
      assert.equal(await q("#pay").isDisabled(), true);
      assert.deepEqual(errors, []);
      console.log("PASS: " + width + "px, offline Chromium");
      await page.close();
    }
  } finally { await browser.close(); }
})().catch((error) => { console.error(error); process.exitCode = 1; });
