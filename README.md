# Burnish

A WordPress plugin that makes images smaller as you upload them, on your own server. Drop a large screenshot or photo
into the media library or a post, and what WordPress keeps is already optimized: the image, and every smaller copy
WordPress makes of it. Nothing is sent to another service.

PNGs are done by [pngquant](https://pngquant.org/), in the same way TinyPNG does them. JPEGs and WebP are done by the
image library WordPress already uses.

## Requirements

- WordPress 7.1 or later, and PHP 8.1 or later with Imagick.
- `pngquant` on the server, for PNGs (`apt-get install pngquant`), and PHP's `proc_open()`. Without them PNGs only lose
  their metadata, and the settings say so; once there is a pngquant, the button below offers those PNGs. Burnish looks in `/usr/bin`, `/usr/local/bin` and `/opt/homebrew/bin`; the
  filter `burnish_pngquant_path` names another place.
- An upload limit that lets a large image in. PHP's own is 2 MB: raise `upload_max_filesize` and `post_max_size`.

## What it does to an image

- Scales it down to the largest size you chose, keeping the name you uploaded it with. The original is then deleted,
  unless you keep it.
- Compresses it and every copy. A file is replaced only by a smaller one, and the same file is never compressed twice.
- Takes out the metadata, a photo's location included. WordPress leaves the location in every copy it makes.
- Keeps its colours: a PNG in another colour space, such as a Mac's screenshot, is converted to sRGB first.

If anything goes wrong, the file stays as it was and the upload carries on.

## Settings

**Settings → Media → Image optimization.**

| Setting | At first | |
|---|---|---|
| Optimize images | on | When they are uploaded |
| Photo quality | 80 | JPEG and WebP |
| PNG quality | 95 | Around 85 is smaller, and flat colours can look speckled |
| Largest size | 2560 | Pixels, on the longest side. 0 for no limit |
| Convert to WebP | off | New JPEG and PNG uploads |
| Keep the original | off | Beside the optimized image |

**Images already in the library** has a button that optimizes the JPEGs and PNGs that were there before. It replaces
files where they are and never renames, converts or scales them, because posts have their addresses. There is no undo:
back up your uploads first.

What was saved shows in the media library's list, and in each image's details.

## Known limits

- Animated images are not compressed, and the original of one is always kept, since WordPress's scaled copy of it does
  not move. GIFs are left alone.
- WebP images you upload are not compressed again. They lose their metadata, and their copies are made at your quality.
- A PNG with very many colours, such as a photograph saved as PNG, may be left as it is: pngquant can't do it well.
- Deactivating Burnish changes no image. An image whose original was deleted can't have it back.
- If you have WordPress make an image's copies again after its original was deleted, a copy's name can differ by one
  pixel (`-2048x1366` for `-2048x1365`).
- An original you keep is the file you uploaded, untouched: a photo's location is still in it. So is that of an image
  that was scaled down before Burnish was there.

## Working on it

```sh
composer install && npm ci && npx playwright install chromium
tests/wp/up.sh            # a throwaway WordPress in Docker: http://localhost:8190, admin / password
composer test:unit        # the two classes that use no WordPress
composer test:wp          # against that WordPress
npm run test:e2e          # in Chromium, against that WordPress
composer test:archive && composer lint && npm run lint
git archive --prefix=burnish/ -o burnish.zip HEAD    # what to install
```

`assets/sRGB-v2-micro.icc` is from
[Compact ICC Profiles](https://github.com/saucecontrol/Compact-ICC-Profiles) by Clinton Ingram, in the public domain
(CC0). Burnish is GPL-2.0-or-later.
