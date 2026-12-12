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
- **Posts hold files' names.** `library` mode never changes one, and an image keeps its uploaded name when its original
  goes (`burnish_remove_originals()` says why).
- The suites need `tests/wp/up.sh`, the compose project `burnish-dev` on port 8190. Never test on `wp.local` or any
  `blog-*` container: that is Rich's live blog.
- For another WordPress: `docker compose -f tests/wp/compose.yaml down -v`, then
  `BURNISH_WP_TAG=7.1-php8.3-apache tests/wp/up.sh`.
- After changing a string: `composer make-pot`.
