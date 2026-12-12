// Uploads whose copies Chrome makes (WordPress 7.1's editor, and 7.2's media library), and one it leaves to the server.
'use strict';

const { test, expect, devices } = require('@playwright/test');
const { libraryUsesBrowser, libraryUploadsDone, reset, images, make, countFinalized, uploadToLibrary, state } = require('./helpers');

/** Every file is what its metadata says, was recorded, and no temporary file is left. */
function checkSound({ images: all, onDisk, strays, located }) {
  expect(strays, 'files no image names').toEqual([]);
  expect(located, 'files with a location').toEqual([]);
  for (const image of all) {
    expect(image.record, `image ${image.id} has a record`).not.toBeNull();
    for (const [size, file] of Object.entries(image.files)) {
      expect(file.bytes, size).toBe(file.said);
      expect(Object.keys(image.record.files), size).toContain(file.name);
    }
  }
  expect(onDisk.filter((name) => name.startsWith('.burnish-'))).toEqual([]);
}

test('a large PNG dropped in the media library is small in every size, and its original is gone', async ({ page }) => {
  reset();
  const file = make('drawing', 3000, 2000, 'large.png');
  const finalized = countFinalized(page);
  await uploadToLibrary(page, file);
  await libraryUploadsDone(expect, finalized, 1);

  const now = images();
  checkSound(now);
  const [image] = now.images;
  expect(image.files.full.name).toBe('large.png');
  expect(image.files.full.width).toBe(2560);
  expect(image.files.full.bytes).toBeLessThan(file.buffer.length * 0.7);
  expect(Object.keys(image.files).length).toBeGreaterThan(4);
  for (const [size, { palette }] of Object.entries(image.files)) {
    expect(palette, size).toBe(true);
  }
  expect(image.original).toBeNull();
  expect(image.record.before).toBe(file.buffer.length);
  expect(now.onDisk.length).toBe(Object.keys(image.record.files).length);
});

test('an image dropped in a post shows in the saved post', async ({ page }) => {
  reset();
  const file = make('drawing', 3000, 2000, 'in-post.png');
  const finalized = countFinalized(page);
  await page.goto('/wp-admin/post-new.php');
  await page.waitForFunction(() => window.wp?.data?.select('core/editor')?.getCurrentPostId());
  await page.evaluate(() => {
    const { data, blocks } = window.wp;
    data.dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false);
    data.dispatch('core/editor').editPost({ title: 'A picture', status: 'publish' });
    data.dispatch('core/block-editor').insertBlocks(blocks.createBlock('core/image'));
  });
  const canvas = page.frameLocator('iframe[name="editor-canvas"]');
  await canvas.locator('[data-type="core/image"] input[type=file]').setInputFiles(file);
  await expect.poll(() => finalized.count, { timeout: 90_000 }).toBe(1);
  // The block holds the address WordPress gave once everything was done, and nothing is being uploaded.
  await page.waitForFunction(() => {
    const block = window.wp.data.select('core/block-editor').getBlocks().find(({ name }) => name === 'core/image');
    return block?.attributes.id && !block.attributes.url.startsWith('blob:') &&
      !window.wp.data.select('core/editor').isPostSavingLocked();
  });
  await page.evaluate(() => window.wp.data.dispatch('core/editor').savePost());
  const link = await page.evaluate(() => window.wp.data.select('core/editor').getPermalink());

  checkSound(images());
  await page.goto(link);
  const addresses = await page.locator('.wp-block-image img').evaluateAll((all) =>
    all.flatMap((img) => [img.src, ...img.srcset.split(',').map((part) => part.trim().split(' ')[0])]).filter(Boolean));
  expect(addresses.length).toBeGreaterThan(3);
  for (const address of addresses) {
    expect((await page.request.get(address)).status(), address).toBe(200);
  }
});

test('five images dropped at once are each optimized', async ({ page }) => {
  reset();
  const one = make('drawing', 1600, 1000, 'x.png');
  const finalized = countFinalized(page);
  await uploadToLibrary(page, [1, 2, 3, 4, 5].map((n) => ({ ...one, name: `many-${n}.png` })));
  await libraryUploadsDone(expect, finalized, 5);
  const now = images();
  expect(now.images.length).toBe(5);
  checkSound(now);
  for (const image of now.images) {
    expect(image.files.full.bytes).toBeLessThan(one.buffer.length * 0.7);
  }
});

test('a photo has the chosen quality, and no location in any file', async ({ page }) => {
  reset({ photo_quality: 70 });
  const finalized = countFinalized(page);
  await uploadToLibrary(page, [make('photo', 3000, 1500, 'big.jpg'), make('photo', 1400, 900, 'small.jpg')]);
  await libraryUploadsDone(expect, finalized, 2);
  const now = images();
  checkSound(now);
  for (const image of now.images) {
    for (const [size, file] of Object.entries(image.files)) {
      expect(file.location, `${file.name} ${size}`).toBe(false);
      expect(Math.abs(file.quality - 70), `${file.name} ${size}: ${file.quality}`).toBeLessThanOrEqual(2);
    }
  }
});

test('a sideways photo, as a phone takes a portrait, leaves nothing but upright files', async ({ page }) => {
  reset();
  const big = make('sideways', 3600, 2400, 'portrait.jpg');
  const finalized = countFinalized(page);
  await uploadToLibrary(page, [big, make('sideways', 1400, 900, 'small-portrait.jpg')]);
  await libraryUploadsDone(expect, finalized, 2);
  const now = images();
  checkSound(now);
  const [first, second] = now.images.sort((a, b) => a.files.full.name.localeCompare(b.files.full.name));
  expect([first.files.full.name, first.files.full.width]).toEqual(['portrait.jpg', 1707]);
  expect(first.record.before).toBe(big.buffer.length);
  expect([second.files.full.name, second.files.full.width]).toEqual(['small-portrait.jpg', 900]);
});

test('a sideways photo whose original is kept keeps the file uploaded, and no other', async ({ page }) => {
  reset({ keep_original: true });
  const big = make('sideways', 3600, 2400, 'portrait.jpg');
  const finalized = countFinalized(page);
  await uploadToLibrary(page, big);
  await libraryUploadsDone(expect, finalized, 1);
  const now = images();
  expect(now.images[0].original).toBe('portrait.jpg');
  expect(now.strays).toEqual([]);
  expect(now.located).toEqual(['portrait.jpg']);
});

test('with WebP on, a PNG under the largest size becomes WebP, main file included', async ({ page }) => {
  reset({ webp: true });
  const finalized = countFinalized(page);
  await uploadToLibrary(page, make('drawing', 1400, 900, 'convert.png'));
  await libraryUploadsDone(expect, finalized, 1);
  const now = images();
  checkSound(now);
  const [image] = now.images;
  expect(image.files.full.name).toBe('convert.webp');
  for (const [size, { type }] of Object.entries(image.files)) {
    expect(type, size).toBe('webp');
  }
  expect(now.onDisk).not.toContain('convert.png');
});

test('an image too small for any copy is optimized too', async ({ page }) => {
  reset();
  const file = make('drawing', 120, 90, 'tiny.png');
  await uploadToLibrary(page, file);
  await expect.poll(() => images().images[0]?.record ?? null, { timeout: 30_000, intervals: [1000] }).not.toBeNull();
  expect(images().images[0].files.full.bytes).toBeLessThan(file.buffer.length);
});

test('an upload is left alone until its copies are in', async ({ page }) => {
  test.skip(!libraryUsesBrowser(), 'this WordPress makes the copies itself');
  reset();
  let first = null;
  await page.route('**/finalize**', async (route) => {
    first = first || images();
    await route.continue();
  });
  const finalized = countFinalized(page);
  const file = make('drawing', 1400, 900, 'waits.png');
  await uploadToLibrary(page, file);
  await libraryUploadsDone(expect, finalized, 1);
  expect(first.images[0].files.full.bytes).toBe(file.buffer.length);
  expect(first.images[0].record).toBeNull();
  checkSound(images());
});

test.describe('in a browser WordPress makes the copies for', () => {
  test.use({ userAgent: devices['Desktop Firefox'].userAgent });

  test('the same PNG is optimized on the server', async ({ page }) => {
    reset();
    const finalized = countFinalized(page);
    await uploadToLibrary(page, make('drawing', 3000, 2000, 'server.png'));
    await expect.poll(() => state('images').images[0]?.record ?? null, { timeout: 90_000, intervals: [2000] }).not.toBeNull();
    const now = images();
    checkSound(now);
    expect(finalized.count).toBe(0);
    expect(now.images[0].files.full.name).toBe('server.png');
    expect(now.images[0].files.large.palette).toBe(true);
  });
});
