# Burnish

A WordPress plugin that optimizes images on upload. `README.md` says what it does; the design and the plan are in
`docs/superpowers/`. Rich's blog runs it, in Offprint's WordPress container, which has pngquant.

- **WordPress uploads an image in one of two ways.** On the server: `wp_generate_attachment_metadata` runs once, with
  every copy made. In Chrome (7.1's editor, and 7.2's media library): it runs when the original arrives, with no copies,
  and again at the `finalize` request. `burnish_waiting_for_copies()` is how the first of those is left alone. Test a
  change to `includes/upload.php` both ways: `composer test:wp` and `npm run test:e2e`.
- **Let WordPress encode.** Quality, largest size and format go through its filters, so a copy is encoded once. Burnish
  itself does only PNGs, a JPEG WordPress didn't scale, metadata, and removing originals.
- `class-burnish-file.php` and `class-burnish-optimizer.php` use no WordPress functions. Keep them so.
- **Posts hold files' names.** Only a new image's files are renamed, converted or removed: one with the meta
  `_burnish_upload`, which is set when it is uploaded and gone once its copies are done. `wp media regenerate` runs the
  same hook for old images, and must leave their names and originals alone.
- **`original_image` is not always the original.** For a sideways photo over the largest size, Chrome uploads an upright
  copy and then a scaled one, and WordPress names the upright copy there. `_burnish_upload` is what names the upload.
  Browser tests check every file on disk, not only those the metadata names.
- The suites need `tests/wp/up.sh`, the compose project `burnish-dev` on port 8190. Never test on `wp.local` or any
  `blog-*` container: that is Rich's live blog.
- For another WordPress: `docker compose -f tests/wp/compose.yaml down -v`, then
  `BURNISH_WP_TAG=7.1-php8.3-apache tests/wp/up.sh`.
- After changing a string: `composer make-pot`.
