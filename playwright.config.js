// npm run test:e2e reads this: the browser tests in tests/e2e, against the throwaway WordPress tests/wp/up.sh starts.
// One worker: the specs share that one WordPress.
'use strict';

const path = require('path');
const { defineConfig, devices } = require('@playwright/test');

const ci = !!process.env.CI;

module.exports = defineConfig({
  testDir: './tests/e2e',
  testMatch: '**/*.spec.js',
  globalSetup: require.resolve('./tests/e2e/global-setup.js'),
  outputDir: 'test-results',
  fullyParallel: false,
  workers: 1,
  forbidOnly: ci,
  retries: ci ? 1 : 0,
  timeout: 120_000,
  expect: { timeout: 15_000 },
  reporter: ci ? [['github'], ['html', { open: 'never', outputFolder: 'playwright-report' }]] : 'list',
  use: {
    baseURL: 'http://localhost:8190',
    storageState: path.join(__dirname, '.auth', 'admin.json'),
    trace: 'on-first-retry',
    screenshot: 'only-on-failure',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
