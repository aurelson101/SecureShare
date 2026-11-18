const { test, expect } = require(
  process.env.SECURESHARE_PLAYWRIGHT_MODULE || "@playwright/test",
);
const fs = require("node:fs/promises");
for (const width of [390, 1440])
  test(`sharing and external deposits at ${width}px`, async ({ browser }) => {
    const owner = await browser.newContext({
        viewport: { width, height: 950 },
      }),
      guest = await browser.newContext({
        viewport: { width, height: 950 },
        extraHTTPHeaders: { "X-Test-User": "none" },
      });
    await owner.addInitScript(() => localStorage.setItem("ss-language", "en"));
    await guest.addInitScript(() => localStorage.setItem("ss-language", "en"));
    const page = await owner.newPage(),
      recipient = await guest.newPage(),
      errors = [];
    page.on("pageerror", (e) => errors.push(e.message));
    recipient.on("pageerror", (e) => errors.push(e.message));
    try {
      await page.goto("/app");
      await page
        .getByRole("button", { name: "Create secure link", exact: true })
        .click();
      await page
        .getByLabel("Confidential message (optional)")
        .fill("Private browser-side message");
      await page.locator("input[type=file]").setInputFiles({
        name: "audit.txt",
        mimeType: "text/plain",
        buffer: Buffer.from("verified file content"),
      });
      await page.getByLabel("Password protection — Recommended").check();
      expect(
        await page.evaluate(
          () => document.documentElement.scrollWidth <= innerWidth + 1,
        ),
      ).toBe(true);
      await page
        .getByLabel("Password", { exact: true })
        .fill("A-long-confidential-password");
      await page
        .getByRole("button", { name: "Create secure link", exact: true })
        .click();
      const url = await page
        .getByLabel("Link to share", { exact: true })
        .inputValue();
      expect(url).toContain("#k=");
      await recipient.goto(url);
      await recipient.getByLabel("Password", { exact: true }).fill("wrong");
      await recipient
        .getByRole("button", { name: "Reveal and download" })
        .click();
      await expect(recipient.getByRole("alert")).toContainText(
        "Incorrect password",
      );
      await recipient
        .getByLabel("Password", { exact: true })
        .fill("A-long-confidential-password");
      await recipient
        .getByRole("button", { name: "Reveal and download" })
        .click();
      await expect(recipient.locator(".output-text")).toHaveText(
        "Private browser-side message",
      );
      const promise = recipient.waitForEvent("download");
      await recipient.getByRole("button", { name: "\u2193 audit.txt" }).click();
      const downloaded = await promise;
      expect(await fs.readFile(await downloaded.path(), "utf8")).toBe(
        "verified file content",
      );
      await page.goto("/app");
      await page
        .getByRole("button", { name: "Create deposit request", exact: true })
        .click();
      await page.getByLabel("Request title (optional)").fill("Customer files");
      await page
        .getByRole("button", { name: "Create deposit request", exact: true })
        .click();
      const deposit = await page
          .getByLabel("Link to share", { exact: true })
          .inputValue(),
        recovery = await page
          .getByLabel("Private recovery link — keep this safe", { exact: true })
          .inputValue();
      expect(recovery).toContain("#j=");
      await recipient.goto(deposit);
      await recipient
        .getByLabel("Confidential message (optional)")
        .fill("Private customer submission");
      await recipient.locator("input[type=file]").setInputFiles([
        {
          name: "large.txt",
          mimeType: "text/plain",
          buffer: Buffer.alloc(1048583, 65),
        },
        {
          name: "details.csv",
          mimeType: "text/csv",
          buffer: Buffer.from("example,42"),
        },
      ]);
      await recipient
        .getByRole("button", { name: "Encrypt and submit" })
        .click();
      await expect(
        recipient.getByRole("heading", {
          name: "Your encrypted deposit was submitted successfully.",
        }),
      ).toBeVisible();
      await page.goto(recovery);
      await page
        .getByRole("button", { name: "Retrieve deposit", exact: true })
        .click();
      await expect(page.locator(".output-text")).toHaveText(
        "Private customer submission",
      );
      await expect(
        page.getByRole("button", { name: "\u2193 large.txt" }),
      ).toBeVisible();
      await expect(
        page.getByRole("button", { name: "\u2193 details.csv" }),
      ).toBeVisible();
      expect(
        await page.evaluate(
          () => document.documentElement.scrollWidth <= innerWidth + 1,
        ),
      ).toBe(true);
      expect(errors).toEqual([]);
    } finally {
      await owner.close();
      await guest.close();
    }
  });
