// What the specs share: the throwaway WordPress's state, read and set through WP-CLI, and images to upload.
'use strict';

const path = require('path');
const { execFileSync } = require('child_process');

function state(...args) {
  const out = execFileSync(
    'docker',
    ['compose', 'exec', '-T', '-u', 'www-data', 'wordpress', 'wp', 'eval-file',
      'wp-content/plugins/burnish/tests/e2e/state.php', ...args],
    { cwd: path.join(__dirname, '..', 'wp'), encoding: 'utf8', maxBuffer: 256 * 1024 * 1024, stdio: ['ignore', 'pipe', 'pipe'] }
  );
  return JSON.parse(out.trim().split('\n').pop());
}

/** No images, no posts, and these settings over the defaults. */
const reset = (settings = {}) => state('reset', JSON.stringify(settings));

/** { images: [ { id, files: { full, large... }, original, record } ], onDisk: [ name ] } */
const images = () => state('images');

/** An image for setInputFiles(): kind 'drawing' (a PNG), 'photo' (a JPEG with a location) or 'sideways'
 *  (a photo that says it lies on its side, as a phone's portrait does). */
function make(kind, width, height, name) {
  return {
    name,
    mimeType: kind === 'drawing' ? 'image/png' : 'image/jpeg',
    buffer: Buffer.from(state('make', kind, String(width), String(height)), 'base64'),
  };
}

/** Count the answers WordPress gives to the last step of an upload whose copies the browser made. */
function countFinalized(page) {
  const seen = { count: 0 };
  page.on('response', (response) => {
    if (response.url().includes('/finalize') && response.ok()) {
      seen.count += 1;
    }
  });
  return seen;
}

/** Put files into the media library's uploader, as a drop does. */
async function uploadToLibrary(page, files) {
  await page.goto('/wp-admin/upload.php?mode=grid');
  await page.locator('.moxie-shim input[type=file]').first().setInputFiles(files);
}

/** Whether the browser makes the copies of what is dropped in the media library: from WordPress 7.2. */
const libraryUsesBrowser = () => parseFloat(state('version')) >= 7.2;

/** Wait until so many images dropped in the media library are done, by the path this WordPress takes. */
async function libraryUploadsDone(expect, finalized, count) {
  const browser = libraryUsesBrowser();
  if (browser) {
    await expect.poll(() => finalized.count, { timeout: 110_000 }).toBe(count);
  }
  await expect.poll(() => images().images.filter(({ record }) => record).length, { timeout: 110_000, intervals: [1000] }).toBe(count);
  expect(finalized.count).toBe(browser ? count : 0);
}

module.exports = { libraryUsesBrowser, libraryUploadsDone, state, reset, images, make, countFinalized, uploadToLibrary };
