module.exports = {
  testDir: __dirname,
  testMatch: "*.browser.cjs",
  timeout: 60000,
  retries: 0,
  workers: 1,
  reporter: "line",
  use: {
    baseURL: "http://127.0.0.1:3155",
    channel: "msedge",
    headless: true,
    trace: "retain-on-failure",
    screenshot: "only-on-failure",
  },
  outputDir: "C:/c/srv/secureshare-browser-artifacts",
};
