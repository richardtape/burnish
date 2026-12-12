# Burnish: images optimized on upload, on this Mac

2026-12-11. Approved by Rich the same day, the name included. **(Rich)** marks his decisions; **(call)** marks the
author's, which he has seen. "Burnish": to polish a surface, also a printmaking term. Three details changed while the
plan was written, each marked **(plan)**.

## Why

Rich compresses every image at tinypng.com before uploading it to the blog. He wants to drag the large original into
the media library or a post and have it optimized in place, on his own Mac, with no other service. **(Rich)**

TinyPNG also only fixes the original. WordPress then makes its own resized copies, and those can be larger than the
original: `ornament-0.5-settings.png` is 110 KB as uploaded, and the full-size copy WordPress serves is 187 KB **(plan:
the example first given here had not been through TinyPNG)**. The copies are much of what visitors get.

## Goals

- Drop a large JPEG or PNG in the media library or the editor: the stored image and every resized copy are small.
- The same for images another plugin uploads (Ornament).
- The images already in the library can be done too, with one button.

## Non-goals

- Sending images anywhere. AVIF output. GIF, SVG or video. Optimizing images that are not in the media library.
- Hosts without pngquant: JPEGs and WebP still work there, PNGs are left alone and the settings say why. **(call)**

## Anti-goals

- An image that looks wrong: shifted colours, lost animation, wrong rotation.
- A failed optimization that fails the upload. Any problem leaves the file as it was.
- An image made worse by being compressed again and again.

## Approaches

1. **Plugin, with pngquant in the container. Chosen. (Rich)** Best PNGs; needs a small change to Offprint.
2. Plugin with ImageMagick only. Runs on more hosts; PNGs up to 8 times larger than pngquant's.
3. Compression in the browser. Nothing on the server, but the most work, and tied to new WordPress code that runs only
   in Chromium browsers.

## How it works

WordPress already decides quality, largest size and format, through filters that its server path and its newer
in-browser path both read. Burnish sets those, so copies are encoded once, from the full-quality original, and does by
itself only what WordPress cannot.

| Job | How |
|---|---|
| JPEG and WebP quality of copies | `wp_editor_set_quality` |
| Largest size | `big_image_size_threshold` |
| Convert to WebP | `image_editor_output_format` |
| PNGs, original and copies | pngquant, on `wp_generate_attachment_metadata` |
| A JPEG too small to be scaled down | re-encoded with ImageMagick, on the same hook |
| Not keeping the original | the same hook, last: delete `original_image`'s file and its metadata entry |

**The hook runs twice for one upload from Chrome**: once when the original arrives (the request has
`generate_sub_sizes=false`) and again from the `finalize` request when the copies are in. Burnish does nothing the first
time. The editor takes the attachment's address from the second response, so changing the main file there is safe.

**WebP and the main image.** WordPress converts the main image too, on both paths, so Burnish converts nothing itself.
**(build: the design had this wrong)**

**The optimized image takes the original's name** when the original goes: `photo.png`, not `photo-scaled.png`. Copies
made again later then keep the addresses posts hold. **(build)**

**Only a new image's files are renamed, converted or removed.** The same hook runs when WordPress makes an older image's
copies again. **(build, from the final review)**

### Rules for every file

1. Work on a temporary file in the same folder. Replace the real one only if the result is a valid image of the same
   dimensions and is smaller. A JPEG, or a PNG that already has a palette, must be at least 10% smaller, as doing it
   again costs a little quality. **(call)**
2. Never do a file twice. pngquant shrinks its own output again (126,784 to 107,479 bytes in a test), losing quality
   each time, so each finished file's hash is recorded on the attachment and a match is skipped.
3. Animated PNGs are left alone (an `acTL` chunk): pngquant keeps only the first frame.
4. A PNG with a colour profile is converted to sRGB first. Debian's pngquant drops the profile without converting, and
   Mac screenshots are often Display P3, so their colours would shift.
5. If pngquant cannot reach the minimum quality it refuses (exit 99), and the PNG is kept as it was.
6. A photo's location is never published. **(call)** WordPress keeps EXIF, GPS included, in every copy it makes, so
   Burnish removes EXIF, XMP and IPTC from the main image and every copy, by cutting those parts out of the file. The
   picture is not re-encoded, so this costs no quality. A JPEG is turned upright before its metadata goes. **(plan:
   this replaces re-encoding photos that hold a location)**
7. Update `filesize` in the metadata. Run pngquant by argument list, never through a shell, with a time limit.

## Settings: a section on Settings > Media **(Rich)**

```
Image optimization
  Optimize images           [x] when they are uploaded
  Photo quality             [ 80 ]   JPEG and WebP, 1 to 100
  PNG quality               [ 95 ]   1 to 100
  Largest size              [ 2560 ] pixels, on the longest side. Larger images are scaled down.
  Convert to WebP           [ ] new JPEG and PNG uploads
  Keep the original         [ ] beside the optimized image

  PNG tool: pngquant 2.18.0 found

  Images already in the library:  [ Optimize 12 images ]
```

- Plain WordPress settings fields, saved by the page's own Save Changes; `manage_options`. One option,
  `burnish_settings`.
- "Largest size" is WordPress's own limit, which is on the longest side, not only the width. 0 means no limit. **(call)**
- pngquant's minimum quality is the PNG quality less 30. **(call)** The default was 85 until the build showed speckling
  in a flat blue spot at 85 and none at 95, for 168 KB against 154.
- Keep the original is off because `blog/` commits every upload to git. An animated image's original is always kept,
  since WordPress's scaled copy of it does not move. **(plan)**

**The saving** shows in each image's details and as a column in the media library's list view: `4.2 MB to 965 KB (77%
smaller)`, the file uploaded against the full-size file now served.

**The button** works through the library one image per request, with progress, and can be stopped and run again. It
never renames a file and never converts to WebP, since posts hold the addresses, and it does not scale down or delete
originals. **(call)** Live pages change at the next Publish Site. On the blog, git holds the earlier files.

## The change to Offprint

In `templates/wordpress/Dockerfile`: install Debian's `pngquant`, and add a PHP ini file raising `upload_max_filesize`
to 64M and `post_max_size` to 72M (2M and 8M now). It names no plugin, as Offprint's rules require. Made in a worktree
of `~/Developer/offprint` under its own `CLAUDE.md`, with its tests and docs.

`offprint-live` is on the `search` branch, which is not merged into `main`, so this change has to reach the branch the
blog runs on. Then the blog's WordPress container is rebuilt; its content and database stay in their mounts and volumes.

## Building and testing

- Its own repository, `~/Developer/burnish`, with Ornament's conventions: WordPress 7.1, PHP 8.1, no build step, GPL,
  the same linting. Code in small files: settings, the optimizer (no WordPress functions, so it tests fast), the upload
  hook, the library button and column.
- Unit tests for the optimizer use real files: P3 PNG, animated PNG, noisy PNG, rotated JPEG, JPEG with GPS, a file
  done twice, pngquant missing, failing and timing out.
- Against a real WordPress, both upload paths: the media library and the editor in Chromium, and the server path as
  Safari and Firefox use it. Also Ornament's upload, and each setting on and off.
- Tried on Offprint's test site first, never on the live blog.

## Steps that wait for Rich

1. Creating the GitHub repository for Burnish.
2. Merging and pushing the Offprint change, and updating `offprint-live`.
3. Rebuilding the blog's WordPress container.
4. Installing Burnish on the blog, and pressing the button for existing images.

## Left to the builder

Class and file names, wording, the progress display, the time limit, and how the test WordPress gets pngquant.
