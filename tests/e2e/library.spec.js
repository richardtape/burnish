// The images that were there before Burnish: the button on Settings > Media, and the savings in the media library.
'use strict';

const { test, expect } = require('@playwright/test');
const { state, reset, images, make, uploadToLibrary } = require('./helpers');

/** Three PNGs uploaded with Burnish off. */
async function threeOldImages(page) {
  reset({ enabled: false });
  const one = make('drawing', 1300, 800, 'x.png');
  await uploadToLibrary(page, [1, 2, 3].map((n) => ({ ...one, name: `old-${n}.png` })));
  await expect.poll(() => images().images.filter(({ files }) => files.large).length, { timeout: 90_000, intervals: [1000] }).toBe(3);
}

const optimized = () => images().images.filter(({ record }) => record).length;

test('the button does every old image, shows how far it is, and says what was saved', async ({ page }) => {
  await threeOldImages(page);
  const before = images();
  await page.goto('/wp-admin/options-media.php');
  const button = page.getByRole('button', { name: 'Optimize 3 images' });
  await button.click();
  const status = page.locator('#burnish-library-status');
  await expect(status).toHaveText(/^Done: 3 images, \d+ KB saved\.$/, { timeout: 60_000 });
  await expect(page.getByRole('progressbar')).toBeHidden();

  const after = images();
  expect(after.onDisk.sort()).toEqual(before.onDisk.sort());
  expect(after.images.every(({ record }) => record)).toBe(true);
  for (const image of after.images) {
    for (const [size, file] of Object.entries(image.files)) {
      expect(file.palette, size).toBe(true);
      expect(file.bytes, size).toBe(file.said);
    }
  }
  await page.reload();
  await expect(page.locator('#burnish-library')).toContainText('Every image is optimized.');
});

test('stopping halfway, and coming back, leaves only the rest', async ({ page }) => {
  await threeOldImages(page);
  await page.route('**/burnish/v1/optimize/**', async (route) => {
    await new Promise((done) => setTimeout(done, 700));
    await route.continue();
  });
  await page.goto('/wp-admin/options-media.php');
  await page.getByRole('button', { name: 'Optimize 3 images' }).click();
  await expect(page.locator('#burnish-library-status')).toHaveText('1 of 3 images');
  await page.getByRole('button', { name: 'Stop' }).click();
  await expect(page.locator('#burnish-library-status')).toHaveText(/^Stopped after \d images?, \d+ KB saved\.$/);
  const done = optimized();
  expect(done).toBeLessThan(3);
  await expect(page.getByRole('button', { name: done === 2 ? 'Optimize 1 image' : `Optimize ${3 - done} images` })).toBeVisible();
  await page.reload();
  const left = 3 - done;
  // Back on the page, or never having left it: the same.
  const again = page.getByRole('button', { name: left === 1 ? 'Optimize 1 image' : `Optimize ${left} images` });
  await expect(again).toBeVisible();
  await page.unroute('**/burnish/v1/optimize/**');
  await page.route('**/burnish/v1/optimize/**', async (route) => {
    await new Promise((finish) => setTimeout(finish, 700));
    await route.continue();
  });
  // Stopped at once and started again, without leaving: the rest are done.
  await again.click();
  await page.getByRole('button', { name: 'Stop' }).click();
  await expect(page.locator('#burnish-library-status')).toHaveText(/^(Stopped after|Done:)/);
  if (optimized() < 3) {
    await page.getByRole('button', { name: /^Optimize \d images?$/ }).click();
  }
  await expect(page.locator('#burnish-library-status')).toHaveText(/^Done: /, { timeout: 60_000 });
  expect(optimized()).toBe(3);
});

test('a missing file and a failed request are counted, and the rest are done', async ({ page }) => {
  await threeOldImages(page);
  const [first, second] = images().images;
  state('lose', String(first.id));
  await page.route(`**/burnish/v1/optimize/${second.id}**`, (route) => route.fulfill({ status: 500, body: '{}' }));
  await page.goto('/wp-admin/options-media.php');
  await page.getByRole('button', { name: 'Optimize 3 images' }).click();
  await expect(page.locator('#burnish-library-status')).toHaveText(/^Done: 1 image, \d+ KB saved\. 2 could not be done\.$/, { timeout: 60_000 });
});

test('the saving shows in the list, and in an image\'s details', async ({ page }) => {
  reset();
  await uploadToLibrary(page, make('drawing', 1300, 800, 'shown.png'));
  await expect.poll(optimized, { timeout: 60_000, intervals: [1000] }).toBe(1);
  const [{ id }] = images().images;
  const saving = /\d+ KB to \d+ KB \(\d+% smaller\)/;
  await page.goto('/wp-admin/upload.php?mode=list');
  await expect(page.locator(`#post-${id} .column-burnish`)).toHaveText(saving);
  await page.goto('/wp-admin/upload.php?mode=grid');
  await page.locator(`.attachment[data-id="${id}"]`).click();
  await expect(page.locator('.compat-field-burnish')).toContainText(saving);
  await page.screenshot({ path: 'test-results/details.png' });
  await page.goto('/wp-admin/options-media.php#burnish');
  await page.screenshot({ path: 'test-results/settings.png', fullPage: true });
});
