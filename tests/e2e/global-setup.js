// Before any spec: log in as the throwaway WordPress's admin, and keep the cookies for every test's browser.
'use strict';

const { chromium } = require('@playwright/test');

module.exports = async function globalSetup(config) {
  const { baseURL, storageState } = config.projects[0].use;
  const browser = await chromium.launch();
  const page = await browser.newPage({ baseURL });
  await page.goto('/wp-login.php');
  await page.fill('#user_login', 'admin');
  await page.fill('#user_pass', 'password');
  await page.click('#wp-submit');
  await page.waitForURL('**/wp-admin/**');
  await page.context().storageState({ path: storageState });
  await browser.close();
};
