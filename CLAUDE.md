# ImageBundle — Symfony Bundle for Image Optimization

- **Composer:** `id-sign/image-bundle`
- **Namespace:** `IdSign\ImageBundle`
- **Bundle class:** `IdSign\ImageBundle\IdSignImageBundle`

## Project Overview

Symfony bundle providing a `<twig:Image>` component that generates `<picture>` tags with optimized images — automatic
resize, client-side format selection (AVIF/WebP via `<source>` elements), responsive `srcset`, optional blur
placeholder, named watermark profiles, HMAC-signed URLs, and aggressive HTTP cache headers in public mode.

## Design principles

- **Simple, direct, fast.** The bundle's code stays as simple as it can and costs as little as it can per image; a
  safeguard has to earn its code and its runtime cost.
- **Do not fix the host project's mistakes — help find them.** A mistake of the developer or the host environment
  (a decorator breaking a documented type, `max_execution_time` against a cold cache, cache permissions) gets clear
  documentation of how to avoid it, a cheap warning, or a clear exception — and the developer's own PHPStan counts.
  No workaround logic that hides the mistake.
- **Do not block the developer.** An attribute or value set by hand wins (`defaults()`); refuse only what would
  silently not work, and say why.
- **Defensive code only where it is ours:** the bundle's own resources and races (temp files, its own purge, its own
  cache), and decoration (placeholder, dimensions) that must not turn a page into a 500 nobody can explain.

**Reviews** look primarily for (1) bugs in the bundle's own code and (2) situations where outside circumstances (a
damaged file, a full disk, a concurrent purge, a remote filesystem) end in an uncontrolled failure that does not
explain what happened. A finding caused by the host project's code or configuration is answered with documentation or
a clear message, not with code that works around it.

## Requirements

- PHP 8.2+
- Symfony ^7.4 | ^8.0
- ext-imagick
- `symfony/ux-twig-component` (bundle dependency)
- `symfony/yaml` (the DI extension loads `services.yaml`)
- `symfony/service-contracts` (`ResetInterface`, `ServiceProviderInterface`)
- `symfony/framework-bundle` — its router resolves `%id_sign_image.route_prefix%` in the path of
  `config/routes.yaml` (a plain `symfony/routing` router leaves the placeholder literal: every image 404), and it
  defines `kernel.secret`, the HMAC key's root. Up to 0.5-dev it sat in `require-dev` only (`ImageRouteTest` uses it).

### Dev dependencies

- `friendsofphp/php-cs-fixer`
- `phpstan/phpstan` + `phpstan/phpstan-symfony` (level 9)
- `phpunit/phpunit`
- `symfony/property-access` (the component test writes props the way ux-twig-component does — `quality="90"` must
  coerce into `int|array|null`)

## Architecture

### Directory structure

```
src/
├── IdSignImageBundle.php
├── DependencyInjection/
│   ├── IdSignImageExtension.php
│   ├── Configuration.php
│   └── ConfigValueValidator.php
├── Controller/
│   └── ImageController.php
├── Service/
│   ├── ImageProcessorInterface.php
│   ├── ImagickProcessor.php
│   ├── ExifOrientation.php
│   ├── ColorProfile.php
│   ├── ExifInteroperability.php
│   ├── FormatNegotiator.php
│   ├── ImageUrlGenerator.php
│   ├── SrcsetGenerator.php
│   ├── PlaceholderGeneratorInterface.php
│   ├── BlurPlaceholderGenerator.php
│   ├── PlaceholderCache.php
│   ├── UnreadableSourceException.php
│   ├── ImageMetadataReader.php
│   ├── ImageAttributesResolverInterface.php
│   ├── ImageAttributesResolver.php
│   ├── ImageAttributes.php
│   ├── Placeholder.php
│   ├── QualityResolver.php
│   ├── SourceSizeValidator.php
│   ├── SourceTooLargeException.php
│   ├── UrlSigner.php
│   ├── WatermarkOptions.php
│   └── WatermarkRegistry.php
├── Source/
│   ├── ImageSourceInterface.php
│   ├── LocalFilesystemSource.php
│   ├── NamedImageSource.php
│   ├── SourcePath.php
│   └── UnknownImageSourceException.php
├── Cache/
│   ├── CacheStorageInterface.php
│   ├── LocalFilesystemCacheStorage.php
│   └── CachePathResolver.php
├── Twig/
│   ├── ImageUrlExtension.php
│   ├── ImageUrlRuntime.php
│   ├── ImageAttributesExtension.php
│   ├── ImageAttributesRuntime.php
│   └── Component/
│       ├── ImageComponent.php
│       └── ImageUsageChecker.php
└── Command/
    └── PurgeCacheCommand.php

templates/components/
    └── Image.html.twig

config/
├── services.yaml
└── routes.yaml

resources/
├── sRGB2014.icc
└── AdobeCompat-v2.icc
```

### Key design decisions

#### Format selection via `<picture>` (not server-side content negotiation)

The component generates `<picture>` with `<source>` elements for each configured format (avif, webp) plus an `<img>`
fallback in the original format. The browser selects the best supported format client-side.

This approach was chosen over server-side content negotiation (Accept header) because:

- Works with public serve mode (try_files) — each format has its own URL and file on disk
- No `Vary: Accept` needed — simpler CDN caching (one URL = one file)
- Only the format the browser actually requests gets generated — no wasted processing
- No PHP overhead on cache hit in public mode

#### HMAC-signed URLs

All image URLs are signed with HMAC-SHA256 derived from `kernel.secret`. The signature is part of the URL path. This
prevents cache exhaustion attacks (arbitrary width/quality combinations) without needing a whitelist of allowed sizes.

Signature is 16 hex characters. Verification cost: ~0.4 μs per request. The key is derived via
`hash_hmac('sha256', 'id_sign_image', $kernelSecret)` so compromising the image key does not compromise `kernel.secret`.

HMAC overhead per image lifecycle:

- **Public mode, cache hit:** 1× (sign in Twig component only, no PHP on image request)
- **Public mode, cache miss:** 2× (sign in component + verify in controller)
- **Controller mode:** 2× always (sign in component + verify in controller)

The payload has no format, so `UrlSigner` memoizes signatures per payload for one request (`ResetInterface`, cleared
between requests in worker mode): one HMAC covers every `<source>` and the fallback of a width — 8 instead of 17 per
image at `width=1920` with the default breakpoints. With per-format quality (see Quality per format) it is one HMAC per
width and distinct quality — up to 17 again, only for applications that set different qualities. Measured on the
component at `width=1920` (pre-release audit, median of 5): v0.4.0 45.2 μs per raster image, 0.5 47.4 μs with one
quality for all formats — the entry-point checks (`assertValid()`, `assertFit()`, `assertHeight()`) and the resolver —
and 51.4 μs with three distinct qualities (avif, webp, JPEG fallback). `image_url()`: 5.1 → 6.4 μs.
`CachePathResolver::encodeForUrl()` is a single `rawurlencode()` pass with `%2F` restored to `/`. Measured on the
component: 57.7 → 46.7 μs per raster image, 53.8 → 2.6 μs per SVG (see the SVG note under Twig component).

#### Quality per format

The formats do not compress alike (AVIF looks like a WebP/JPEG at a clearly lower value), so `format_quality:
{format: 1…100}` sets the quality per output format and `default_quality` covers the rest. `QualityResolver` is the one
place that decides: `resolve($format, $quality)` returns the per-image value when it is an int, else the map entry for
that format, else `format_quality[$format]`, else `default_quality`. A per-image map therefore overrides only the
formats it names — an int still flattens every format, as before. The component resolves per `<source>` and for the
fallback;
`image_url()` passes `quality` through untouched and `ImageUrlGenerator::generate()` resolves it after the format is
known (negotiated, explicit or the CLI default), which also retired the generator's hard-coded `$quality = 80` that
ignored `default_quality`.

`QualityResolver::assertValid()` runs at the entry points — `ImageComponent::postMount()`, `image_url()` (before its
metadata I/O) and `ImageUrlGenerator::generate()` (for direct PHP callers) — before the SVG early return, so the prop
contract is uniform like `width`: an int outside 1…100, a map value that is not such an int, or a key outside
`FormatNegotiator::OUTPUT_FORMATS` (`jpg` included, the bundle writes `jpeg`) throws. A typo in a map key would
otherwise fall back silently. A valid key for a format this source never gets (`png` on a JPEG, `avif` without it in
`formats`) is ignored on purpose: one map can serve every image of a template, like `format_quality` serves every
source. `resolve()` trusts its input (it runs per format; `assertValid()` once per image). `ConfigValueValidator`
enforces the same range on `default_quality`, `format_quality` and `blur.quality` (not the config tree — see "Where
the checks live" under Watermark; `format_quality` keys merge across config files, a `when@prod` block can tune one
format). Before `format_quality` there was no range check at all: `quality=0`
reached Imagick. `CachePathResolverTest` pins `OUTPUT_FORMATS` to the extensions `parse()` accepts.

Security trade-off, decided together with `format_quality`: the HMAC payload still has no format. With different
qualities per format, a signed `…_55.avif` can also be requested as `.webp`/`.jpeg` (`isOffered()` passes), so a width
has up to one variant per offered format × distinct quality — 9 instead of 3 with avif, webp and a JPEG fallback (each
extra PNG variant of a PNG source 20–30 MB at 3840 px). Bounded, and only when qualities differ. Two ways to close it
were weighed. Signing the format always changes every URL (after `image:purge` the URLs in sent e-mails and
share-image caches answer 403) and drops the per-width memo for everyone. Signing it only for images with per-format
quality — the controller verifying the format-free payload first, then the format-bound one — would keep every
existing URL and restore the 3-variant bound (lossless included: AVIF lossless forces q100, so cross-format quality
variants are byte-identical encodes), at the price of a second scheme in `UrlSigner`/controller and a URL change for
every format, tuned or not, when `format_quality` is switched on. Declined by the maintainer for now; it is the
preferred route if the bound ever needs closing.

#### Path-based URLs

URLs are path-based (not query string) so they work with web server `try_files`:

```
/_image/{src}/{signature}_{w}_{h}_{fit}_{q}[_lossless][_wm-{profile}].{format}
```

`/_image` is the default `route_prefix`. `config/routes.yaml` takes the route path from it
(`'%id_sign_image.route_prefix%/{path}'`, resolved by FrameworkBundle's router — `ImageRouteTest` loads it that way),
and the default `cache.path` is `%kernel.project_dir%/public` + `route_prefix`, so URL, route and public-mode cache
path cannot drift apart. Up to 0.4 the route path was a literal `/_image/{path}` and the README told users to import
it with `prefix: /media/images`, which gave `/media/images/_image/{path}` against URLs `/media/images/…`: 404.

Example: `/_image/uploads/photo.jpg/a1b2c3d4e5f6g7h8_800_600_cover_80.avif`
With watermark: `/_image/uploads/photo.jpg/b2c3d4e5f6g7h8a1_800_600_cover_80_wm-copyright.avif`
Lossless: `/_image/icons/logo.png/c3d4e5f6g7h8a1b2_800_auto_none_100_lossless.webp`
Lossless + watermark: `/_image/icons/logo.png/...._800_auto_none_100_lossless_wm-copyright.webp`
SVG (no signature, no parameters): `/_image/icons/logo.svg`

The URL path doubles as the filesystem cache path. `CachePathResolver` generates paths, and can also parse parameters
back from a path (`resolve()` and `parse()`). The `parse()` pattern is anchored with the `D` modifier: a bare `$` also
matches before a trailing newline, and the route's `.+` requirement lets `%0A` through — a known signed URL plus `%0A`
would otherwise parse and verify like the original and write a second variant file with `\n` in its name (2× CPU and
disk per public URL). For the same reason the numbers allow no leading zero (`[1-9]\d*`): the signature covers the
parsed integers, so up to 0.4 `_0800_`, `_00800_`, … each verified like `_800_` and was encoded and cached as another
file — unlimited variants from one public URL.

Source path (`src`) is the first path segment — this means all cached data for a source image (variants, `meta.json`,
`placeholder-{key}.txt`) live under the same directory prefix. `deleteBySource('uploads/photo.jpg')` = delete the
`uploads/photo.jpg/` directory, which removes everything at once. This colocation is intentional — if metadata or blur
cache were stored elsewhere, `deleteBySource()` would need to know about and clean up multiple locations. SVG files are
cached as a single file at `{src}` (no variants directory), so `deleteBySource('icons/logo.svg')` deletes the file
directly. The deletion is recursive, so a directory prefix works too: `deleteBySource('uploads/2024')` or
`deleteBySource('@reference')` removes every variants directory below it — that is what `image:purge @reference --force`
relies on. `rmdir()` failures are ignored on purpose: a directory that a concurrent request refilled with a fresh
variant after its old files were unlinked must stay. Purge takes no locks: a request encoding into a directory at that
very moment can lose its staging file or directory and answer 500 once; the next request regenerates the variant. A
lock-aware purge (skip a directory a request holds the `writeLocked()` lock of) was tried for 0.5 and dropped:
`deleteBySource()` during an encode deleted nothing — a lost invalidation, stale variants served forever in public
mode — and on NFS `flock()` on a directory always fails, so purge deleted nothing at all; removing emptied directories
in the age purge reopened the race. What stayed is on the writer side: `lockDirectory()` re-creates and re-locks the
directory when a purge removed it before `fopen()` or while the request waited for `flock()` (inode check after the
lock, `clearstatcache()` first — PHP 8.2 otherwise reports the removed directory from its stat cache). Under a
synthetic worst case — 4 writers against `purgeAll()` in a tight loop, 6 s — 0.4 lost ~1.6 writes per purge and 0.5
~1.2: most failures are a purge deleting the directory under a writer that already holds the lock, which a lock-free
purge accepts. In practice a purge is rare and the next request regenerates the variant. Because it races writers,
every step of a purge tolerates an entry that vanished between listing and deletion: `deleteContents()` and the
command's `walkFiles()` use `scandir()` recursion instead of `RecursiveDirectoryIterator` (which throws when it
descends into a directory a concurrent `deleteBySource()` removed), `unlink()`/`filemtime()`/`fileatime()` are
silenced and a failed `unlink()` is not counted — under Symfony's ErrorHandler a bare warning is an `ErrorException`
that aborted the purge halfway and left every later directory with its stale variants. `--modified-before` and
`--accessed-before` take whole days ≥ 1 — `(int) "thirty"` was 0, and an explicit `0` means the same: every file
older than now, the whole cache. `image:purge <src>` validates `src` through
`CacheStorageInterface::getAbsolutePath()` before counting or deleting, so the dry run reports exactly what `--force`
deletes and never walks outside the cache directory (`..`, `.` or an empty path — e.g. `@default/` normalized — exit
with an error).

The cache directory belongs to the bundle: purge deletes everything below it (or below the given source), whoever
wrote it. Since the default `cache.path` is the document root + `route_prefix`, `route_prefix: /images` over an
application's `public/images/` would lose those files — the docs say so, and `ConfigValueValidator` refuses a cache
directory that is a source directory or contains one (the case where purge would delete source images; a cache inside
a source, e.g. source `public` with cache `public/_image`, is fine) or that holds a watermark `path` (the first purge
would delete it: 500 for every watermarked variant). The comparison folds `//`, `/./` and `/../` segments lexically
(`public/images/../_image/uploads` is inside `public/_image`); symlinks are not followed, the directories need not
exist at build time. Deciding ownership per file was tried during 0.5
and dropped: variants by name, `meta.json`/`blur.txt` by content, SVG copies by a marker file — three audit rounds
found false positives (an application's `meta.json` with the same shape), false negatives (sources without an
extension, `.lock` and `….jpg` files of older versions, orphan markers), reading content bumped the atime so
`--accessed-before` never matched, and a marker name exceeded the 255-byte limit for long SVG names (500). Not worth
it for a directory that should be the bundle's anyway.

#### Image source abstraction

`ImageSourceInterface` with two methods: `exists(string $path): bool` and `getAbsolutePath(string $path): string`.

Sources are named. The `ImageSourceInterface` alias points to `NamedImageSource`, a composite that dispatches
`@name/rest` to the source `name` (a `ServiceLocator` of services tagged `id_sign_image.source`, indexed by their
`name` attribute) and paths without a prefix to the `default` source (constructor argument bound to the alias
`id_sign_image.source.default`, which points to `LocalFilesystemSource`). The prefix stays part of `src` everywhere
else — URL, HMAC payload, cache directory, `meta.json`/placeholder location, `image:purge` — so no other layer knows
about sources, and `@reference/logo.png` and `logo.png` can never share a cache entry.

`SourcePath::normalize()` strips a leading `/` and `@default/` at the four entry points where `src` comes from user
code (`ImageComponent::postMount()`, `ImageUrlRuntime::imageUrl()`, `ImageUrlGenerator::generate()`,
`PurgeCacheCommand`), so `@default/x.jpg`, `/x.jpg` and `x.jpg` yield one URL and one cache directory. The slash
matters: `LocalFilesystemSource` and the cache storage ignore it, but it would stay in the signed payload and produce
`/_image//x.jpg/…`. (The 0.4 notes claimed nginx's `merge_slashes` then broke the signature with a 403; with the
stock `fastcgi_params` PHP gets the unmerged `REQUEST_URI` — `merge_slashes` only affects `$uri`/`try_files` — so
that mechanism was not reproduced in the pre-0.5 web-server check. One URL per image is the point regardless.) It
strips in a loop, so it
is idempotent — `image_url()` normalizes and `ImageUrlGenerator::generate()` normalizes again. `NamedImageSource`
deliberately rejects `@default/` and unknown names: `exists()` returns false, `getAbsolutePath()` throws
`UnknownImageSourceException` (an `InvalidArgumentException`, same contract as `..`; `forDefaultPrefix()` carries a
message pointing to `SourcePath::normalize()` instead of "unknown source"). An unknown source name therefore
behaves like a missing file — page renders without `height`/blur, image URL returns 404 (a `@default/` inserted into a
signed URL returns 403 because the signature covers a different string).

Configuration: `sources: {name: absolute path}`. `Configuration` validates names against `[A-Za-z][A-Za-z0-9_-]*`
(the leading letter also rejects the integer keys of a YAML list written where a map was expected), requires absolute
paths (`/…`, `%param%…` or a Windows drive — a relative path would resolve against the CWD, which differs between web
server and console) and keeps keys verbatim (`normalizeKeys(false)`, the name ends up in URLs). It also adds
`default: Configuration::DEFAULT_SOURCE_PATH` (`%kernel.project_dir%/data`, the only place that literal lives) when
missing, as a `validate()->always()` rule: validation runs on the merged value of all config files, whereas a
`beforeNormalization()` default would let a `when@prod` block that only adds named sources reset the base file's
default. `IdSignImageExtension` sets `$basePath` of the `LocalFilesystemSource` service from `sources.default`
(`services.yaml` declares the service without arguments; an application-level override of that definition still wins,
as before 0.4) and registers every other source as `id_sign_image.source.{name}` (`LocalFilesystemSource`) tagged
`id_sign_image.source`. Custom implementations plug in through the same tag; a custom default re-points the
`id_sign_image.source.default` alias. Path-segment validation (`..`, `.`, empty, and `\` — Windows takes it as a
separator) lives in each `LocalFilesystemSource` and in the cache storage, so it applies inside every source; `NamedImageSource` additionally refuses `@name/` and
`@name//x` — the inner source would trim the slash and report a file the cache layer rejects, and the controller would
answer 500 instead of 404. `$default` in `NamedImageSource` must stay explicitly bound in `services.yaml` — autowiring
by type would resolve to the interface alias, i.e. to the composite itself.

Performance: a warm-cache render costs one `ltrim()` and one `str_starts_with` per image (normalization); the prefix
split (~0.5 μs,
about one HMAC) runs only where `exists()`/`getAbsolutePath()` were already called — on cache miss. Public-mode cache
hits never reach PHP, so the feature is free there.

#### Cache storage

`CacheStorageInterface` with methods: `has()`, `getAbsolutePath()`, `write()`, `delete()`, `deleteBySource()`,
`purgeAll()`.

Default implementation: `LocalFilesystemCacheStorage` using native PHP filesystem functions. Cache is always local (no
remote storage for cached variants). `write()` uses `rename()` from temp file for atomicity, then `chmod()` to set
configured file permissions (needed because `tempnam()` creates files with `0600` and `rename()` preserves them).

#### Two serve modes

- **`public` (default):** Cache path matches URL path. Web server serves files directly via `try_files`. PHP only called
  on first request per variant. TTL config has no effect.
- **`controller`:** Every request goes through PHP. Enables TTL-based invalidation — `has()` checks `@filemtime()` (a purge may remove the file after `is_file()`: a miss)
  against configured TTL. `ttl: 0` makes every variant stale at once, so each request re-encodes: kept on purpose for
  debugging watermark/processing changes (they do not change the URL); each re-encode gets a new `Last-Modified`. Negative
  values fail the build. Use for access-controlled images — with `cache.path` outside the document root: under
  `public/` the web server's `try_files` serves a cached variant without PHP and the firewall never runs.

**Caching headers** (`ImageController::buildResponse()`, the only place `serve_mode` is read at runtime): `public`
mode sends `public, max-age=31536000, immutable` (PHP answers the first request of a variant only; the README's web
server examples add the same header to the cached files — `?Cache-Control` in Caddy, so PHP's own header wins there —
and a source replaced under the same name therefore needs a new name to reach browsers); `controller` mode
sends `private, no-cache` and answers 304 through `isNotModified()` against the `Last-Modified` of
`BinaryFileResponse` (the firewall has run by then; `prepare()` sends no file for the empty 304, X-Accel included).
`private`: Symfony's `AbstractSessionListener` makes a response private only when the request used the session; with
a stateless firewall (token, HTTP Basic, API key) a `public` response would let a CDN store a protected image for
anyone with the URL. `no-cache` instead of a `max-age`: the browser asks on every view, so revoked access or a logout
on a shared computer applies at once, and `cache.ttl` stays the server cache's setting alone; an unchanged variant
costs a 304. A variant re-encoded after the TTL has a new `Last-Modified` and reaches the browser. With a session the
listener turns the header into `max-age=0, must-revalidate, no-cache, private` — the same behaviour. The mode comes
from `serve_mode`, not from where `cache.path` lies (the bundle does not know the document root): a cache outside
`public/` with `serve_mode: public` gets the public headers — the README says to set `controller`. Applications that
use controller mode for the TTL only and want a CDN put `public` and a `max-age` back with a response listener (README
"Shared caches and CDN"; it works only while nothing uses the session on the image route); no config key — the
decision is in PHP. Next.js has no such case: its optimizer never forwards request headers and sends protected sources
to `unoptimized`.

In both modes a cached variant is served without consulting the source: `try_files` cannot, and the controller checks
the cache before `ImageSourceInterface::exists()`, so a warm hit costs no source I/O (one `stat()` locally, a
round-trip for a remote source). A variant of a deleted source therefore lives until the TTL expires or
`image:purge` / `deleteBySource()` removes it — applications that delete sources call `deleteBySource()`, which they
need anyway to avoid orphaned cache entries.

Controller mode works with `X-Accel-Redirect` / `X-Sendfile` out of the box through `BinaryFileResponse`
(`framework.trust_x_sendfile_type_header` + web server mapping, documented in README); no bundle code is involved.

### Image processing

- **ext-imagick directly** — thin wrapper, no third-party libraries
- `ImagickProcessor` calls `$imagick->clear()` in `finally` block after every operation — critical for FrankenPHP worker
  mode. `Imagick::destroy()` is not used (deprecated).
- Processing writes via `CacheStorageInterface::writeLocked(cachePath, callable)` — the storage creates an intermediate
  tmp file in the TARGET directory (guaranteeing atomic intra-filesystem rename), invokes the callback with that path,
  then atomic-renames to the final cache location. The lock is `flock()` on the target directory itself: no lock files
  to leave behind or to purge, and the variants of one source share one lock, so concurrent generation of different
  variants of the same image serializes (rare — a browser requests one format and one width per image). On a
  filesystem where `fopen()` of a directory fails (Windows) the write proceeds unlocked. `meta.json` and placeholders go
  through the lock-free `write()` instead (staged next to the target, then `rename()` — atomic all the same): the lock
  is held for the whole encode of a variant, and a page render must never wait for that.
- **Shrink-on-load for JPEG:** `ImagickProcessor` pings the source first (~0.04 ms) and, when a JPEG is at least twice
  the output box in both dimensions, sets `jpeg:size` to exactly 2× the box (in stored orientation) so libjpeg scales
  by 1/2, 1/4 or 1/8 during the IDCT — 24 MP → 800 px drops from ~415 ms / 210 MB to ~80 ms / 70 MB. ImageMagick
  rounds the scale factor, so the decode is still ≥ 1.5× the box; the hint never exceeds the source (libjpeg would
  upscale). The real, orientation-swapped source size from the ping feeds `proportionalHeight()`, so heights match
  `ImageMetadataReader` to the pixel. Other formats have no shrink-on-load and decode fully.
- Autorotation from EXIF orientation data via `ExifOrientation` — the single rule also used by `ImageMetadataReader`
  and `BlurPlaceholderGenerator`, so render-time dimensions and placeholders match the processed output. The processor
  applies it **after the fit** (`applyOrientation()` with the orientation captured before): a quarter turn swaps the
  fit box, the fit runs in the stored orientation and the 90° rotation — a lossless pixel permutation — touches only
  the small output. Saves ~136 ms per variant on a 24 MP PNG/WebP/HEIC source (~6 ms on JPEG, where shrink-on-load
  already decodes small). Output is pixel-identical for the proportional resize; `cover`/`contain` may differ from
  rotate-first by ≤1/255 (integer crop offset, 16-bit intermediate rounding in `thumbnailImage`), far below encoder
  noise, so cached variants stay valid. The watermark is applied after the rotation.
- **Colour management:** `ColorProfile::normalizeToSrgb()` runs after the fit and rotation, before the watermark and
  `stripImage()`. An image with an embedded ICC profile is converted through it with `profileImage('icc', sRGB2014)`
  (LCMS). `transformImageColorspace(sRGB)` alone — what the bundle did up to 0.3 — is a no-op there: ImageMagick
  reports an RGB-encoded image as sRGB whatever its profile says, so Display P3 photos (every iPhone), Adobe RGB and
  CMYK sources came out washed out once the profile was stripped. Profile-less images are assumed sRGB and get only
  the colorspace transform (CMYK/gray without profile); a profile LCMS rejects falls back to that too. Before
  converting, `isSrgb()` converts a 16×16 probe pattern (6×6×6 cube + gray ramp) through the profile: ≤1/255
  everywhere means one of the many sRGB byte-variants (HP, Apple/Google compact, GIMP built-in — 22 distinct blobs
  among 47 RGB profiles in one sample, so a hash list would not do) and the image is left alone. Cost: 2 ms for an
  sRGB-tagged 800×600 (was 36 ms, 0.5 s at 3840×2160), ~80 ns per pixel plus the probe for a real conversion (33 ms
  at 800×600), 0 without a profile; cache miss only. Target: the ICC's `sRGB2014.icc` in `resources/` — measured against the
  sRGB profiles found in real files (HP "sRGB IEC61966-2.1", Apple/Google compact "sRGB"/"c2", GIMP built-in) the
  conversion changes ≤1/255 on a few values, i.e. nothing, while the deprecated "no black scaling" profile would lift
  dark tones by up to 30/255. Identical results on ImageMagick 6.9.12 (Ubuntu 24.04) and 7.1.2. A profile LCMS
  rejects (truncated, or an RGB profile on CMYK pixels — ImageMagick reports the mismatch as an error) is logged as
  a warning through the optional `?LoggerInterface` of the processor and the blur generator and stripped without
  conversion; the wrong-coloured variant is cached, so the log line is the only trace. `applyWatermark()` converts
  the watermark the same way before compositing. `IdSignImageExtension::load()` refuses to build the container when
  `resources/sRGB2014.icc` or `AdobeCompat-v2.icc` is unreadable (a package shipped without `resources/`), instead
  of a 500 at the first cache miss on a profiled source.
- **Adobe RGB without a profile:** DCF cameras set to Adobe RGB embed no ICC profile and write EXIF
  `ColorSpace = Uncalibrated` + `InteroperabilityIndex = "R03"` instead. `ColorProfile::tagFromExif()` attaches
  `resources/AdobeCompat-v2.icc` (CC0, converts identically to Adobe's profile) when an image has no ICC profile and
  that tag, so `normalizeToSrgb()` converts it like a profiled source. It runs right after `readImage()` in the
  processor and the blur generator: `thumbnailImage()`/`cropThumbnailImage()` drop the EXIF block (they keep ICC).
  `ExifInteroperability::index()` reads the tag from the raw EXIF profile (IFD0 → Exif IFD → Interoperability IFD),
  because ImageMagick 7.1 exposes that IFD only as `exif:Thumbnail.InteroperabilityIndex` and 6.9 not at all. Cost
  5–30 µs per profile-less source (EXIF size), 1 µs with a profile; `Uncalibrated` alone means nothing (Photoshop exports and iPhones set it too). Not handled:
  PNG `cHRM`/`gAMA` without `iCCP` (1 of 1 023 real PNGs had non-sRGB primaries), AVIF/HEIC with `nclx` only.
- **Source limits:** `SourceSizeValidator::assertFits()` checks `max_source_bytes`, `assertPingedFits()` checks
  `max_source_pixels` (default 64 MP) against the pixels of **every frame** of the `pingImage()` the processor, the
  metadata reader and the blur generator do before decoding — the blur generator pings for this reason alone, since a
  non-JPEG source would otherwise be decoded in full at render time. `pingImage()` leaves the iterator on the last
  frame, so checking the current frame let a GIF with a 1×1 last frame through while `readImage()` decoded all of them
  (25 kB → 500 MB); the three readers also read `path[0]`, the first frame only (brackets in file names are fine, IM
  resolves the literal name first). The byte limit alone lets a ~15 MB 100 MP JPEG or a flat
  30000×30000 PNG through, and above ImageMagick's memory policy the decode falls back to a disk-backed pixel cache
  that takes seconds to minutes while holding the directory lock. Both throw `SourceTooLargeException`
  (`RuntimeException`): the controller answers 413 without caching, the two render-time readers treat the source like
  a missing one (no height, no blur, nothing written to disk). SVG sources get the byte check only.
- The cache storage is the only owner of directory creation (race-condition-safe `!is_dir() && !mkdir() && !is_dir()`)
  and of permissions (`file_permissions`, `directory_permissions`, applied via `chmod()` after the atomic rename to fix
  the `0600` of `tempnam()`); the processor writes to the tmp path it is given and never touches either. Only on cache
  miss, zero overhead on cache hit.

#### Height semantics (Next.js-style)

`height` without `fit` is a **layout hint only** — it appears as `<img height>` for CLS prevention but does NOT affect
server-side processing. The server always resizes by `width` only, preserving source aspect ratio. This matches Next.js
`<Image>` behavior where `width`/`height` define reserved space, not processing dimensions.

`height` is used for server-side processing only when `fit` is explicitly set.

| Props                        | Server behavior                                      |
|------------------------------|------------------------------------------------------|
| `width` only                 | Resize by width, proportional height                 |
| `width` + `height`, no `fit` | Resize by width only, `height` = HTML attribute only |
| `width` + `height` + `fit`   | Resize/crop using both dimensions                    |

Same rule applies to `image_url()` Twig function — `height` without `fit` is ignored in URL generation.

Exception: `fit="scale-down"` with a source smaller than the box replaces `width`/`height` with the source dimensions
(see Fit modes).

`height` below 1 or above `max_width` throws at the entry points (`CachePathResolver::assertHeight()`, next to
`assertFit()`): `parse()` accepts no height below 1 since leading zeros are refused, so a `_800_0_cover_` URL
answered 400 — before that it parsed and produced an image. The upper bound is the same memory guard as for `width`:
the controller trusts the signature, and a signed `height="60000"` (a typo for 600) with `fit="cover"` made
`cropThumbnailImage()` scale a 4:3 source to 80000×60000 px before the crop — a disk-backed pixel cache for minutes,
holding the variants-directory lock. Only the explicit prop is checked; a height `auto_dimensions` computes from the
source aspect ratio cannot blow up the output (it keeps the source's proportions at ≤ `max_width`).
`ImageMetadataReader::calculateHeight()` returns at least 1, like the processor's `proportionalHeight()` (a 1200×1
strip at 400 px). `image_url()` and `ImageUrlGenerator::generate()` share these argument checks (width, quality, fit,
height) in `ImageUrlGenerator::assertArguments()`, with the caller's name as context: `image_url()` runs it before
its metadata I/O and `generate()` again for its direct PHP callers — one implementation, so the two cannot drift in
what they accept. The component keeps its own messages (they carry prop-specific guidance).

#### Fit modes

- `cover` — fill dimensions, crop from center (`cropThumbnailImage`)
- `contain` — fit within dimensions, preserve aspect ratio (`thumbnailImage`)
- `scale-down` — like contain, but never upscales. When the source fits the box (`origW <= width` and
  `origH <= height`, or height unknown), the component and `image_url()` use the source dimensions as the effective
  width/height (`ImageMetadataReader::resolveScaleDownDimensions()`), so srcset has no candidates above the source width.

`CachePathResolver::assertFit()` checks the value against `CachePathResolver::FITS` at the three entry points (component
`postMount()`, `image_url()` before its metadata I/O, `ImageUrlGenerator::generate()`), like `width` and `quality`. An
unknown fit used to be signed and put into every `<source>`: `parse()` answered 400, and `none` 403 (signed as the
string, verified as `null`). `CachePathResolverTest` pins `FITS` to what `parse()` accepts.

#### Lossless encoding

`lossless=true` flips the encoder into its lossless codec path via `setOption('webp:lossless', 'true')` for WebP and
`setOption('heic:lossless', 'true')` for AVIF (AVIF is written through ImageMagick's HEIF coder). For AVIF the lossless
branch *also* forces quality to 100 (`setCompressionQuality(100)` + `setImageCompressionQuality(100)`): on builds without
the AV1 lossless encoder the `heic:lossless` flag is a silent no-op, so the quality=100 floor guarantees a
"visually lossless" result instead of falling through to the lossy default. Silently no-op for JPEG (no lossless mode
exists) and PNG (always lossless). The flag is part of the HMAC signature and cache path (`_lossless` segment before
`_wm-*`), so lossy and lossless variants cache independently.

True (bit-exact) AVIF lossless requires libheif built with AV1 encoder support. On Debian/Ubuntu 24.04+ that means
`libheif-plugin-aomenc` — not installed by default.

#### Quality setters (AVIF/HEIC gotcha)

`ImagickProcessor` sets quality via **both** `setCompressionQuality()` and `setImageCompressionQuality()`. They feed
different code paths: the HEIC/AVIF delegate reads quality from the ImageInfo struct (populated by
`setCompressionQuality()`, equivalent to the CLI `-quality`), while the per-image `setImageCompressionQuality()` is what
WebP/JPEG honor. Using only the per-image setter — as the bundle did before v0.2.2 — makes AVIF ignore `quality` entirely
and emit a byte-identical encoder-default file for every quality value. Setting both makes all delegates respond.

#### Watermark

Applied after resize and the sRGB conversion, before strip/format conversion; the watermark itself goes through
`ColorProfile::normalizeToSrgb()` after its `thumbnailImage()`, so a Display P3 PNG from Figma keeps its colours.
The watermark is fitted (`thumbnailImage(…, true)`, bestfit, aspect ratio kept, up- and downscaling) into a box of
`size` % of the output width, capped at the width minus both margins, and the height minus both margins — by the width
alone a square at `size: 40` on a 1600×400 banner would be 640 px high and lose 250 px off the top. Each side at least
1 px: below 50 (`size` × width) the width rounds to 0, and `thumbnailImage(0, 0)` throws "Invalid image geometry" — a
500 for every such variant (2 % of a 24 px breakpoint). `margin` is in output pixels, not scaled with the width, and
capped per axis at a quarter of the side (the box and the position use the capped value): a 320×67 candidate of a wide
crop with `margin: 40` would leave a 1 px box — a validly signed URL with no visible watermark. A negative margin (an
`%env()%` value is not range-checked) counts as 0 — on purpose (maintainer's call): the watermark stays whole, a
negative margin has no meaning anyone could want. The watermark file is decoded on every encode (one variant per
request, so a per-request memo would not help); the README says to keep it no larger than the largest variant needs. It
is read like a source: `path[0]` (the first frame of a GIF/APNG/animated WebP, not the last the iterator stops on),
tagged from EXIF R03 (`ColorProfile::tagFromExif()`, before `thumbnailImage()` drops EXIF), upright by its EXIF
orientation (`ExifOrientation::applyOrientation()` after the fit, like a source — a quarter turn swaps the sides of the
box). `opacity` multiplies the alpha channel, so a watermark without one (JPEG) gets an opaque one first
(`ALPHACHANNEL_SET`); without it `opacity` would do nothing.
Uses `Imagick::compositeImage()` with manually calculated x/y
position (not `setGravity()`, which has PHPStan type issues with Imagick enum constants).

Named watermark profiles configured in bundle config. `WatermarkRegistry` manages profiles, `WatermarkOptions` is the
value object per profile. Watermark Imagick object gets `clear()` in finally block.

`Configuration` keeps profile names verbatim (`normalizeKeys(false)`, like `sources`): key normalization used to
register `brand-logo` as `brand_logo` while `default_watermark` and the prop kept the dash, so every URL answered 400.
Names must match `[A-Za-z0-9_-]+` — what `CachePathResolver::parse()` accepts after `_wm-` — paths must be absolute
(the `sources` rule), `size` 1-100, `margin` ≥ 0, and `default_watermark` must name a configured profile (checked on
the merged config). A `watermark` prop naming an unknown profile is still only caught by the controller (400 per
image).

Where the checks live: `Configuration` holds structure, types, enums, names and merging — what also holds for an
`%env()%` value. Ranges (qualities, `blur.size` 1-64, watermark `size`, `device_sizes`, `max_width`), absolute paths
(`sources`, watermark `path`, `cache.path`), `route_prefix`, `default_watermark` and the permission modes are in
`ConfigValueValidator`, called from `IdSignImageExtension::load()`. Reason: Symfony's `ValidateEnvPlaceholdersPass`
re-runs the config tree with a dummy for every env value (0 for `int:`, `''` otherwise), so a `min(1)` or a path check
in the tree failed every application that sets the option from the environment — the first 0.5 draft did that for
six options v0.4 accepted. In `load()` an env value is still a placeholder (`resolveEnvPlaceholders(…, $usedEnvs)`)
and is skipped; it is resolved at runtime unchecked, as before. `route_prefix` is the one option that refuses env: it
is the route path and the default cache directory, both fixed at build time. A container parameter
(`'%app.images_prefix%'`, shared with `access_control` or a web server template) is fixed at build time as well: it
is resolved through the parameter bag and the resolved value is validated — the raw string with `%` goes into
`id_sign_image.route_prefix` and the default `cache.path`, where the container resolves it. `IdSignImageExtensionTest`
compiles a container with an env value per option. Permission modes must give the owner rw (files) / rwx (directories) and stay
within 0…0o7777 (`-1` has every bit set and passed the owner check as 0o7777) — a decimal `660` (0o1224) and YAML's
string `"0660"` are the usual mistakes; from `%env(int:…)%` the mode is decimal (432, 504), which the docs say.

Watermark profile name is part of the cache path (`_wm-{profile}` suffix) and HMAC signature. Same image with different
watermark profiles = different cached files. The watermark file is not: replacing it changes no URL, so finished
variants keep the old watermark (public mode: in browsers and CDNs with `immutable` even after a purge) — the docs say
to use a new profile name. No hash of the file in the payload: it would change every watermarked URL on upgrade and
on each replacement, and old URLs in e-mails and share caches would answer 403 (the objection to signing the format,
see Quality per format).

### Image attributes (`ImageAttributesResolverInterface`)

`ImageAttributesResolver` is the one place that decides `<source>`, `srcset`, `sizes` and the placeholder of an image:
the component, `image_attributes()` and PHP callers (JSON APIs) all go through the interface, which is a service
alias like `ImageSourceInterface`, so an application decorates it to change the output of all of them at once. It
returns `ImageAttributes`, an immutable value object (`src`, `width`, `height`, `sizes`, `sources`, `placeholder`,
`attributes`, withers `withSizes()`/`withPlaceholder()`/`withAttribute()`, `JsonSerializable`). `sources` is
typed `list<…>` and not re-indexed: a decorator that drops a format with `array_filter()` must call `array_values()`
itself — its PHPStan reports the non-list, the bundle does not fix a decorator's mistake (decided in the fifth 0.6
review). Interface and value
object are public API from 0.6: breaking changes only with a minor version and an UPGRADE entry; the value object may
gain fields.

- **The template renders from `image` only.** Any computation left in the template would make a decorator change the
  JSON but not the component. The component keeps its own entry checks (prop-specific messages) and calls the
  resolver in `postMount()`; the resolver repeats them through `ImageUrlGenerator::assertArguments()` for direct
  callers (`image_url()`'s pattern).
- **`Placeholder`** is the only way a placeholder reaches HTML: no public constructor, `fromDataUri()` accepts only a
  type from `Placeholder::MIME_TYPES` and a base64 body (`strspn`, not a regex — `pcre.backtrack_limit` without JIT
  would turn a long body into `false`, i.e. "invalid" on every render). A body of `[A-Za-z0-9+/=]` cannot leave the
  `url(…)` of the inline style, so a decorator cannot inject CSS either. `fromBinary()` (for generators) encodes
  itself; `PlaceholderCache` reads the cache through `fromDataUri()`, so a corrupt or planted file is a miss.
  `ImageAttributes::getPlaceholderStyle()`/`getPlaceholderCss()` is the one list of background properties, for the
  template and the JSON (`placeholderStyle`, set by client code with `el.style.setProperty()`).
- **`data-blur-placeholder`** follows the placeholder: `ImageAttributes::getImgAttributes()` adds it when there is one,
  so the template and the JSON (`attributes`) cannot disagree. `decoding="async"` is a default attribute of the value
  object as well (`ImageAttributesResolver::DEFAULT_ATTRIBUTES`); the template passes `image.imgAttributes` to
  `attributes.defaults()`, so attributes given on `<twig:Image>` win — except `class`, `data-controller` and
  `data-action`, which `ComponentAttributes::defaults()` joins. Doing it in PHP instead of a Twig `|merge` saved ~1 μs
  per image. `withAttribute()` refuses the names the template renders from their own fields (`src`, `width`,
  `height`, `sizes`, `srcset`, `style`): the component would print them twice (the browser keeps the first)
  while JSON clients apply them. The SVG branch renders `image.attributes`, without `data-blur-placeholder`: no
  placeholder is drawn there, a decorator's placeholder on an SVG result reaches JSON only.
- **`sizes` and `loading`** reach the component as attributes, not props: `postMount(array $data)` receives the
  attributes left after the props (ux-twig-component passes them; the `attributes` key is unpacked only after
  postMount, so the component reads it too — an array, or any `Traversable` such as the `ComponentAttributes` object a wrapper component passes
  on as `attributes: attributes`; a direct attribute wins) and hands them to the resolver. A non-string
  `sizes` throws, as `ComponentAttributes::render()` did in 0.5. `sizes` goes to
  every `<source>` and to `<img>` (see Srcset generation for the default).
- **Placeholder only on request:** `resolve()` calls the generator only when `blur` (or `blur.enabled`) asks for it —
  ux-twig-component evaluates every exposed method eagerly, so this must be decided in the resolver. The prop is
  `?bool` like `lossless`/`autoDimensions` and goes to the resolver unchanged: null follows `blur.enabled`,
  `:blur="false"` switches it off for one image (`blur="false"` is a string and counts as `true`).
- `image_placeholder(src)` reads `PlaceholderCache` directly (whatever `blur.enabled` says) and does not pass through
  the resolver's decorator; a global placeholder change belongs in the generator, which applies everywhere.
- `image` is the only template variable besides the props (`this` for `isSvg()`); the 0.5 variables (`sources`,
  `fallbackSrc`, `resolvedHeight`, `showBlur`, `blurDataUri`, …) were dropped with the placeholder rework — an
  override of the bundle template is not a promised API, and each exposed method costs per image (ux evaluates them
  eagerly).

### Twig component

`ImageComponent` is a `symfony/ux-twig-component` class component with `#[AsTwigComponent]`. It validates the props
and delegates everything else to `ImageAttributesResolverInterface` (see above); the template reads `image`.

**Props:** `src`, `width`, `height` (optional), `fit` (optional), `blur` (optional bool|null), `quality` (optional
int|map format => int, see Quality per format), `autoDimensions` (optional bool|null), `watermark` (optional
string|false|null), `lossless` (optional bool|null)

**Width is required and must be > 0** — enforced via `InvalidArgumentException` in `postMount()`. Applies to SVG too
(uniform prop contract). Rationale: `width=0` produces `srcset="… 0w"`, which is a parse error per HTML spec (`w`
descriptor must be > 0) — browsers drop all `<source>` candidates and fall through to `<img src>`, silently disabling
AVIF. Better to fail loudly than silently degrade. The v0.1.12 "fallback width from source" in `ImagickProcessor` was
removed for the same reason (it hid the client-side breakage).

**Watermark prop resolution:**

- `watermark="profile_name"` — use this specific profile
- `:watermark="false"` — disable watermark even if `default_watermark` is set
- Omitted (null) — use `default_watermark` from config

**All other attributes** pass through to `<img>` via `{{ attributes }}` — `alt`, `class`, `id`, `loading`,
`data-*`, `aria-*`, etc. `sizes` and `style` are printed from `image` (once each; a given `style` is appended). A
`data-blur-placeholder` given on the component wins over the bundle's through `defaults()` — the bundle does not stop
a developer from setting an attribute, it sets its own correctly.

**Default:** `decoding="async"` (overridable). No default `loading` attribute. `<img>` with a placeholder gets
`data-blur-placeholder=""`.

**SVG passthrough:** `.svg` files render as plain `<img src="/_image/path.svg">` — no `<picture>`, no processing, no
srcset, no blur. SVG URLs go through `route_prefix` (not raw source path), so the file is served from cache via
`try_files` (public mode) or controller. No HMAC signature — no parameters to vary. The resolver returns early for
SVG (no sources, no `sizes`, no placeholder) instead of signing URLs the SVG branch of the template never reads.

**I/O during render (component `mount()`):**

- `auto_dimensions` enabled (globally or via `autoDimensions` prop) + no `height` prop: reads image metadata via
  `ImageMetadataReader` (cache hit: ~5-10 μs file read, cache miss: < 0.1 ms Imagick ping — except WebP with EXIF,
  which is decoded fully: ~6 ms at 1.2 MP, ~67 ms at 12 MP, ~133 ms at 24 MP)
- `fit="scale-down"` on a raster source (with or without `autoDimensions`): reads image metadata via
  `ImageMetadataReader::resolveScaleDownDimensions()` (same costs as above, including the WebP-with-EXIF full decode)
- `blur` enabled: reads the placeholder via `PlaceholderCache` (cache hit: ~5-10 μs file read; cache miss: a ping plus
  the default generator's full decode of a non-JPEG source and the transparency check — tens of ms for a photo,
  0.3–1 s for a 12–24 MP PNG/WebP/HEIC). One request makes every missing placeholder of its page, so a cold cache
  (the 0.6 key change, a bulk import) can push a listing of large non-JPEG sources past `max_execution_time`. A
  per-request generation budget was considered in the fifth 0.6 review and declined: the timeout is the application's
  setting, the cold cache a one-off — README and UPGRADE say to open such pages once after the deploy
- With warm cache, 50 images on a page ≈ 250-500 μs total I/O overhead
- Missing or oversized source: on a `meta.json`/`placeholder-{key}.txt` cache miss `ImageMetadataReader` and
  `PlaceholderCache` call `ImageSourceInterface::exists()` first
  (one call per uncached image — mind the cost with a remote source); when it returns false the page renders without
  `height` and blur, and the image URL returns 404 from the controller
- Broken source (`pingImage()` throws `ImagickException`: text with an image extension, a JPEG cut before its SOS
  marker): `ImageMetadataReader` treats it like a missing source — `0×0` in memory only, no `meta.json`, so a replaced
  file is picked up without `deleteBySource()` — and logs a warning on every render that shows it (a broken upload
  has to be visible). The failed ping stops at the header, so the repeated attempt is cheap. A WebP with the VP8X EXIF
  flag is read fully (see Image metadata); when that read fails after a good header (a damaged body, a resource limit
  of `policy.xml`) it is handled the same way — the file or the host's limits need fixing, the warning says so. A
  `{"broken":true}` marker with a retry window, like the placeholder's, was dropped in the fifth 0.6 review: a rare
  case, and the host's to fix, not worth the code. Up to 0.5.0 the exception
  went through the component: 500 for every page with `autoDimensions`/`scale-down` on that source. The controller
  still answers 500 for its URL (it catches only `SourceTooLargeException`; a 4xx with a short-lived failure marker
  was deferred).

### Blur placeholder

The blur is in the bitmap, not in CSS: no `filter`, no inline `onload` (a CSP without `'unsafe-inline'` in
`script-src-attr` blocked it and left the image blurred for good; without JS it never ran). The browser stretches the
bitmap as a background (`cover`, `center`, `content-box`); the background is never removed, an opaque image covers it.
An SVG `feGaussianBlur` (Next.js) was rejected: it is rasterized at element size (~8 MB for a 1920×1080 hero) and
recomputed on every repaint, for good, since nothing removes it.

**`BlurPlaceholderGenerator`** (final, default `PlaceholderGeneratorInterface`; service id
`id_sign_image.placeholder_generator.default`, deliberately not its class name — 0.5 code that autowired it and called
`generate()` would otherwise run without the cache and the source limits; now it fails at container build), steps in
this order:
1. ping (a broken header throws `UnreadableSourceException`), `readImage(path[0])` with a `jpeg:size` hint of 8×
   `blur.size` (any `ImagickException` → `UnreadableSourceException`; the cache marks it `broken`, see below — the
   codes cannot tell a damaged file from a passing failure: a PNG cut in half is 425 `CorruptImageError` on IM 7.1
   and 450 `CoderError` on IM 6.9, and a short read on NFS can come with the same codes; a `policy.xml` limit is 445);
2. `ColorProfile::tagFromExif()`; the EXIF orientation is captured here and applied to the sample after step 4
   (`ExifOrientation::applyOrientation()`), not to the decoded source — ~136 ms for a 24 MP PNG/WebP/HEIC, as in
   `ImagickProcessor`; the box is square and opacity does not depend on rotation, so the result is the same;
3. transparency, unless `blur.transparent`: `identifyFormat('%[opaque]')` compared case-insensitively (IM 6 "true",
   IM 7 "True"; `false` counts as transparent) on the fully decoded source — a 10 px sample averages small transparent
   corners away; `getImageAlphaChannel()` is true for an opaque RGBA PNG and `getImageChannelRange(CHANNEL_ALPHA)`
   reports "transparent" for images without alpha. `IsImageOpaque()` returns at once without an alpha channel and
   stops at the first transparent pixel otherwise. Transparent → `null`;
4. `thumbnailImage(size, size, true)` — the **longer side**: a width-only sample made a 1:5 infographic a 40×200
   bitmap, several kB of HTML — then the rotation from step 2;
5. `ColorProfile::normalizeToSrgb()` on the sample (cheaper than on the bitmap); with `blur.transparent` an alpha
   channel is flattened onto white (JPEG has none);
6. `resizeImage(w·4, h·4, FILTER_GAUSSIAN, 1)` — exact dimensions; ImageMagick's default filter leaves a grid;
7. `VIRTUALPIXELMETHOD_EDGE`, `blurImage(0, 0.3 × blur.size)` (sigma 3 for the 40 px bitmap of the default) —
   without `edge` the borders darken;
8. strip, JPEG, `blur.quality` (default 90), 4:4:4 (`setSamplingFactors`; ImageMagick subsamples below q90).

Chosen by the maintainer on a test page (2026-12-03): 10 px → Gaussian 4× → sigma 3 → JPEG q90 4:4:4, ~330 B of HTML
after gzip per landscape photo (Next.js ~270 B). Rejected: lossy WebP (blocks, 4:2:0 chroma even at q95), WebP
lossless (~835 B, base64 of lossless data hardly compresses), the old 10 px q30 4:2:0 (colour shift: a blue-grey wall
came out beige). Only `blur.size` 10 was checked visually; the sigma for other sizes is derived proportionally.
`ENCODING_VERSION` (`v1`) is part of the cache key: raise it with every change of the output.

**`PlaceholderCache`** (final, `@internal`, `ResetInterface`) — what the bundle does around any generator, so a custom
one cannot get it wrong: `exists()` (missing: `null` in memory, nothing written), `max_source_bytes` and
`max_source_pixels` from a ping before `generate()` (above: in memory; the ping failing: `UnreadableSourceException`),
the cache file `{src}/placeholder-{key}.txt` written through `CacheStorageInterface::write()` (atomic, no directory
lock) and read without TTL, `none` for "no placeholder" (a transparent source is not decoded on every render), content
that is neither a marker nor a valid data URI deleted and regenerated, a file that cannot be read
(`@file_get_contents()` — a purge between `is_file()` and the read) a miss. Failures by cost: the header failing in the
cache's own ping (`UnreadableSourceException`; cheap to retry, a fixed file gets its placeholder on the next request)
and `SourceTooLargeException` stay in memory, a warning per render for the former. A failure of the generator after
that — `UnreadableSourceException` or `ImagickException` (a damaged body, a resource limit, an unusual profile while
blurring: the placeholder is decoration, the page must not answer 500 for it) — writes `broken`: no placeholder and
no decode for `BROKEN_RETRY_SECONDS` (600, by `filemtime()`), then one more attempt, a warning at each. Decided after
the second 0.6 review (2026-12-04): a lasting `none` turned passing failures (an NFS short read reported as 425/450)
into a permanent loss, memory only meant a full decode on every render; `broken` is distinct from `none` so damaged
sources can be found in the cache (`grep -rlx broken --include='placeholder-*.txt'`). `null` is cached as `none`.
Other exceptions of a generator are bugs and reach the page. A cache directory the web server cannot write (the
nearest existing directory on the path, `is_writable()`, on a miss only) skips the generator with a warning: the
placeholder could not be cached and would be decoded on every render. A write that still fails (a full disk, a purge
racing it) is logged, the staged temp file removed (`write()` leaves it behind when the directory cannot be created —
one file per image and render would pile up in `/tmp`) and the placeholder returned; the same in `ImageMetadataReader`
for `meta.json`, where a failed write only costs a ping next time. **One generator per source:** a non-blocking `flock(LOCK_EX | LOCK_NB)` on a lock file of its own,
`sys_get_temp_dir()/id_sign_image_placeholder_{sha1(absolute source path)}.lock` (`PlaceholderCache::lockPath()`),
removed after use (before the unlock, so a newcomer can only start once the cache is written; one opening the file as
it is removed may lock an orphaned inode — at worst one decode twice). A worker that finds it held renders this page
without the placeholder (memory only) instead of decoding the same source in parallel — after a deploy that changes
the key, every placeholder is missing at once (a listing of 50 PNGs × 8 parallel requests decoded each source 8
times). Not a lock on the source itself (found in the 0.6 reviews): on Windows `flock()` is the mandatory
`LockFileEx`, and the Linux CIFS client turns it into a mandatory SMB lock too (Azure Files, Samba) — ImageMagick, and
a controller encoding a variant of that source, could not read it; `stream_is_local()` cannot tell a CIFS mount. A
lock that cannot be taken (`fopen()`/`flock()` failing without "would block") generates unlocked. A path the cache
refuses (a custom source with laxer path rules) throws its `InvalidArgumentException` from `isCacheWritable()`,
before any work — the developer's mistake to fix; `ImageMetadataReader` lets it through from `write()` as well
(removing the staged file first). The absolute source path is resolved
once in `get()` for the lock and the limits (the generator resolves it again — it gets only `src`), and the lock name
assumes `getAbsolutePath()` returns the same path for a source every time: a custom source copying to a fresh temp
file per call gets no mutual exclusion, generation still works. After the lock the cache is
read again (another worker may just have written it). The key (`getCacheKey()`, 1-64 of `[A-Za-z0-9._-]`, else `LogicException`)
holds the version and the settings (`v1-10-90`, `-t` with `blur.transparent`), so changing them needs no purge — the
old `blur.txt` kept stale placeholders until a purge. A source written non-atomically can be cached half-empty
(JPEG/WebP read fine when cut) — the application writes sources atomically (README).

`blur.transparent` is a config key, not a decorator matter, because switching it on needs the application's script
(remove the background after load, found by `data-blur-placeholder`); the README shows the script and a `<noscript>`
fallback.

### Image metadata

`ImageMetadataReader` reads source image dimensions via Imagick `pingImage()` (header only), except WebP with the
VP8X EXIF flag, which is read fully because ImageMagick's WebP ping skips the EXIF chunk. Dimensions are the displayed
ones: for 90° EXIF orientations (`ExifOrientation::isQuarterTurn()`) width and height are swapped, matching
the processor's autorotation. Cached as `meta.json` in the source image's cache directory
(`{cache_path}/{src}/meta.json`), written atomically through `CacheStorageInterface::write()` (a temp file moved next
to the target and renamed; no directory lock, see Image processing) and read without the storage's TTL; an empty or corrupt file (a reader that raced a non-atomic writer used to get `null` from
`json_decode()` and a warning) counts as a miss and is rewritten. In-memory cache per request. Implements
`ResetInterface` for FrankenPHP. A missing source (`exists()` false), an oversized one (`SourceTooLargeException`) and a
broken one (`ImagickException` from the ping, logged as a warning) yield `0×0` kept only in the in-memory cache — no
`meta.json` is written, so a source uploaded or fixed later is picked up on the next request. A WebP with the EXIF
flag whose full read fails after a good header counts as broken too.

Used by `auto_dimensions` and `fit="scale-down"` — with `auto_dimensions`, when only `width` is provided, height is
calculated from the source aspect ratio; with `scale-down`, `resolveScaleDownDimensions()` decides whether the source
fits the box.
The `calculateHeight(string $src, int $width): ?int` method encapsulates the proportional height calculation — used by
`ImageAttributesResolver`, `ImageUrlRuntime` and `ImageUsageChecker` to avoid duplication.

### Format negotiation

`FormatNegotiator` selects the best output format based on configured formats and browser support:

- `negotiate(string $acceptHeader, string $sourceExtension)` — low-level, takes raw Accept header
- `negotiateFromRequest(Request $request, string $src)` — convenience wrapper, extracts Accept header and extension
- `formats` (priority order) is checked by `Configuration` against `OUTPUT_FORMATS` with no duplicates — `jpg`/`AVIF`
  used to build and render `<source type="application/octet-stream">` whose URLs `parse()` answers 400 — and uses
  `performNoDeepMerging()`: Symfony appends prototyped lists across config files, so a `when@prod` `[webp]` after a
  base `[avif, webp]` gave a duplicate `<source>` and could never drop a format. `device_sizes` gets the same
  treatment (no duplicates, `performNoDeepMerging()`) plus `min(1)` — a `0` breakpoint rendered `0w`, see Twig
  component.
- `getFallbackFormat(string $sourceExtension): string` — static, single source of truth for mapping source extensions to
  web-safe fallback formats (png stays png, gif/tiff/heic/bmp → jpeg, unknown → jpeg). Used by both `negotiate()` and
  `ImageComponent::getFallbackFormat()`.

### Programmatic URL generation

`ImageUrlGenerator` provides a public API for generating optimized image URLs from PHP code:

- `generate(string $src, int $width, ...)` — generate URL for a specific format
- `generateFromRequest(Request $request, string $src, int $width, ...)` — negotiate format from Accept header

Used for API responses, emails, or any context outside Twig templates. Unlike `<twig:Image>` and `image_url()`, it
does not replace a `scale-down` width/height with the source dimensions, so its URL can be a separate cache variant.
`quality` (int, map or null) is resolved through `QualityResolver` once the format is fixed.
It shares their other rules: `width` must be 1…`max_width` (the controller trusts the signature, so the cap has to sit
where URLs are made — the generator has its own `$maxWidth` argument, bound in `services.yaml`), and `height` is a
processing dimension only together with `fit` — a signed `_800_600_none_` would reach `fitExact()` and distort the
image, while `image_url()` emits `_800_auto_none_` for the same arguments.
For an `.svg` source (`SourcePath::isSvg()`, the one rule shared with the component, `image_url()` and the controller)
it returns the passthrough URL — a signed raster URL would make the controller rasterize an untrusted SVG and its
variants directory would collide with the passthrough cache file. `generate()` refuses a `$format` the controller would
not serve and, when `$format` is `null`, picks one it does — see Format resolution under `image_url()`.

### Twig function `image_url()`

`ImageUrlExtension` declares an `image_url()` Twig function, `ImageUrlRuntime` (a Twig runtime, autoconfigured as
`twig.runtime`) implements it — like `ImageAttributesExtension`/`ImageAttributesRuntime` for `image_attributes()` and
`image_placeholder()`. The runtimes hold the services, so Twig builds them when a function is first called, not with
every environment (a page without images pays nothing). It generates a single optimized image URL (as opposed to
the `<twig:Image>` component which generates a full `<picture>` tag). Useful for og tags, emails, JSON-LD, or any
context where a single URL is needed.

**Parameters:** `src`, `width`, `height`, `fit`, `quality`, `format`, `watermark`, `autoDimensions`, `lossless` —
mirrors the component props. `width`, `height`, `fit` and `quality` are checked through
`ImageUrlGenerator::assertArguments()` before the metadata I/O (see Height semantics); the extension holds no
`max_width` or `QualityResolver` of its own.

**Format resolution:**

- Explicit `format` parameter → used as is when `FormatNegotiator::isOffered()` accepts it (a configured format or the
  source's fallback), otherwise `ImageUrlGenerator::generate()` throws `InvalidArgumentException` — the controller
  would answer 404 for that URL, and a dead URL in an e-mail or a JSON response is found much later than an exception.
  The typical hit is an og:image requested as `jpeg` from a WebP/PNG source; README and skill point to `webp` (rendered
  by every major platform since late 2024, AVIF is not) instead of widening the gate — an `extra_formats` option was
  considered for 0.4.0 and deferred until a real need (JPEG for e-mails) shows up
- No format + active request → negotiate from `Accept` header (same as `ImageUrlGenerator::generateFromRequest()`)
- No format + no request (e.g. CLI) → `webp` while it is configured, else the source's fallback format — both are
  always served; the literal `webp` of 0.3 answered 404 with `formats: ['avif']`

**Watermark/quality/autoDimensions resolution** follows the same logic as `ImageComponent` — global defaults from
config, overridable per call. `quality` is handed to the generator unresolved, because the format may only be known
after negotiation there.

### Srcset generation

`SrcsetGenerator` creates srcset entries from `device_sizes` breakpoints. Only includes breakpoints ≤ the component's
`width`. Heights are proportionally calculated when `height` is provided — `ceil()` for `contain`/`scale-down`,
`round()` for `cover`, always ≥ 1 px. Bestfit shrinks to the tighter box side, so a rounded-down height would deliver a
candidate narrower than its `w` descriptor; `cover` crops to the box exactly. The main `width` is always included as
the largest entry.

**`sizes`** goes on every `<source>` and on `<img>` with one value: `auto` on a `<source>` applies only when `<img>`
has it too (Chrome 158 ignored a `<source>`-only `auto` and used `100vw`); up to 0.5 the template consumed `sizes`
through `attributes.render()`, so `<img>` got it only with a blur placeholder (`attributes.without('style')` clones
and the clone forgets what was rendered). SVG gets none. Default, decided in
`ImageAttributesResolver::defaultSizes()`: `auto, 100vw` when no `sizes` is given, `loading` is `lazy` (ASCII
case-insensitive, no trimming — an enumerated attribute), the file's aspect ratio is known and the srcset has more
than one candidate (below the smallest `device_sizes` entry or with `formats: []` there is nothing to pick, `auto`
would only bring the UA rule; found in the seventh 0.6 review); otherwise `100vw`.
"Known" is a flag set in `resolve()` where it becomes true, not derived from `fit`/`height` afterwards: a height
computed from the source (`autoDimensions`, also with `contain`/`scale-down`), `scale-down` replacing the dimensions
with the source's, `cover` with a height. Not known: `height` without `fit` (a hint), `contain` with a given height,
`scale-down` with a given height over a larger source (the file has the source ratio, not the box's). Why the
conditions: browsers apply `sizes="auto"` only to lazy images, and the UA rule `img:is([sizes="auto" i],
[sizes^="auto," i]) { contain: size !important; contain-intrinsic-size: 300px 150px }` lays the image out from
`width`/`height` alone — a wrong ratio squashes or distorts it. Measured: a 400 px column picked 480w with `auto`,
1280w with `100vw`. No config switch: per image `sizes` turns it off, app-wide a decorator of the resolver (README) —
a config key is reserved for behaviour that needs the application's cooperation outside PHP (`blur.transparent`). The
rule uses only what `resolve()` already has; no extra metadata read. One-off cost: after the deploy browsers request
smaller breakpoints that are not cached yet — a wave of encodes. The width of an `auto` image comes from the `width`
attribute only: CSS `img { width: auto }` (some CMS themes) leaves it at 300×150 — documented in README and UPGRADE
(fifth 0.6 review); the id-sign and CPForge stylesheets have no such rule.

### Controller

`ImageController` is an invokable controller receiving `{path}` from the route.

**SVG flow** (path ends with `.svg`):

1. `CacheStorageInterface::has()` — cache check → hit is served without touching the source
2. Cache miss: `ImageSourceInterface::exists()` — source check → 404 if missing
3. `SourceSizeValidator::assertFits()` (`max_source_bytes`) → 413; copy source to temp file → `writeLocked()` to cache
4. `BinaryFileResponse` with `Content-Type: image/svg+xml`, `Content-Security-Policy: sandbox`,
   `X-Content-Type-Options: nosniff` and the caching headers of the serve mode (see Two serve modes)

No HMAC, no Imagick processing. The two security headers cost nothing and cover controller mode and the first (uncached)
response in public mode; public-mode cache hits never reach PHP, so the web server adds the same headers there (README
"Webserver hardening for SVG": nginx adds them in the `location ^~ /_image/` of public mode, the CSP through a `map` on
the extension — `^~` keeps regex locations from winning, so a separate SVG regex location would never apply), and
nginx's X-Accel-Redirect keeps only
`Content-Type`/`Cache-Control`-class headers, so the internal location adds them too. The type is set explicitly so
nothing is sniffed from the content.

**Raster flow:**

1. `CachePathResolver::parse($path)` — extract parameters from URL → 400 (`jpg` is not an accepted extension, the
   bundle generates `jpeg`)
2. `SourcePath::isSvg(src)` → 404 (SVG is served as-is, never rasterized); `FormatNegotiator::isOffered()` → 404
   unless the format is one of the configured `formats` or the source's fallback — the signature does not cover the
   format, so one signed URL would otherwise yield a variant per accepted extension (PNG is lossless: 20–30 MB for a
   3840 px photo)
3. `UrlSigner::verify()` — HMAC check → 403 if invalid
4. `CacheStorageInterface::has()` — cache check (includes TTL in controller mode) → hit is served without touching
   the source (so per-image authorization belongs in front of the route, not in a custom source's `exists()`)
5. Cache miss: `ImageSourceInterface::exists()` — source check → 404 if missing (unknown `@source/` name included)
6. `WatermarkRegistry::has()` — watermark profile check → 400 if unknown profile
7. Process via `ImagickProcessor` to temp file → `writeLocked()` to cache; `SourceTooLargeException`
   (`max_source_bytes` before the read, `max_source_pixels` from the header ping, all frames) → 413, nothing cached
8. `BinaryFileResponse` with an explicit `Content-Type` (`FormatNegotiator::getMimeType()`; guessing would need
   `symfony/mime`, which the bundle does not require) and the caching headers of the serve mode (public mode
   `public, max-age=31536000, immutable`, controller mode `private, no-cache` and 304 while unchanged)

### Logging

`ImagickProcessor`, `BlurPlaceholderGenerator`, `PlaceholderCache` and `ImageMetadataReader` take an optional
`?LoggerInterface` (autowired)
and are tagged `monolog.logger` with channel `id_sign_image`, so an application can route, silence or alert on the
bundle's warnings separately. MonologBundle's `LoggerChannelPass` swaps the autowired logger through a binding and
creates the channel itself; without MonologBundle the tag is ignored and the default `logger` (if any) is used.
Warnings: an ICC profile that cannot be converted, a source that cannot be read (a source above the limits is not
logged — the controller answers 413 for it).

### Development warnings

`ImageUsageChecker` (`@internal`, in `Twig/Component/`) runs at the end of `ImageComponent::postMount()` and logs to
the `id_sign_image` channel (profiler) — only when `id_sign_image.debug` is true, which `IdSignImageExtension` takes from
`kernel.debug` (false without it, e.g. a bare `ContainerBuilder`); otherwise one early return. SVG is recognised by
its `null` sizes (not by empty `sources`, which `formats: []` gives a raster image too). Three checks:
`loading="lazy"` with `fetchpriority="high"`; a given `height` the file does not get (not `cover`, dimensions not
replaced by `scale-down`) compared with `ImageMetadataReader::calculateHeight()` at ±1 px (it rounds) — reads and
writes `meta.json` where production would not; no `sizes` given, the resolved one exactly `100vw` (not `auto`, not
set by a decorator) and the srcset has more than one candidate. Dropped after counting on the id-sign and CPForge templates (2026-12-04: 0 warnings in the
frontends, one per check in the id-sign admin): a separate "`width` below the smallest `device_sizes` without
`sizes`" — the srcset then has one candidate and `sizes` changes nothing, the same reason the `sizes` check skips
single candidates. LCP can only be measured in the browser; the bundle adds no script to the page. The JSON path
(`image_attributes()`) is not checked.

### FrankenPHP / worker mode

- `ImagickProcessor`: `clear()` in `finally` block (no `destroy()` — deprecated)
- `PlaceholderCache`, `ImageMetadataReader`: implement `ResetInterface`, clear in-memory cache between requests
- No mutable static state anywhere
- File handles closed explicitly

## Documentation

User-facing changes — props, configuration, console commands, URL format, serve-mode behaviour — are documented in
three places that must stay in sync: `README.md` (full reference), this file (design rationale) and
`.claude/skills/image-bundle/SKILL.md`, a Claude Code skill shipped with the bundle for applications that use it (a condensed
README: component, config, sources, serve modes, security, purge). Update the skill together with the README.

What an application has to do when it upgrades — breaking changes, config that now fails the build, cache entries to
purge — goes into `UPGRADE.md`, one `## From vX.Y.Z or earlier` section per release, newest first, grouped by topic
(security, configuration, routing, templates/API, cache, PHP API). README only links to it; the skill keeps a short
summary per release that points to the matching section.

`SECURITY.md` says how to report a vulnerability (GitHub private vulnerability reporting) and what is in scope; its
scope list names the bundle's guarantees (signature, source and cache confinement, access control in controller mode,
SVG, size limits) and changes when one of them does. CI runs `composer audit` (`.github/workflows/audit.yaml`, also
weekly) and Dependabot watches the GitHub Actions and the `composer.json` constraints.

## Code quality

**IMPORTANT:** Before every commit, all three checks must pass — PHP CS Fixer, PHPStan, and PHPUnit. These are enforced
by GitHub Actions and must not be skipped.

**NEVER** add `Co-Authored-By`, `Signed-off-by`, or any other trailer attributing AI to commit messages. The git user is
the sole author.

### PHP CS Fixer

- **`@Symfony` + `@Symfony:risky`** ruleset
- Config: `.php-cs-fixer.dist.php`
- Parallel execution, cache enabled
- Run: `vendor/bin/php-cs-fixer fix`

### PHPStan

- **Level 9** with bleeding edge rules and symfony extension
- Config: `phpstan.neon.dist`
- Zero errors

### PHPUnit

- Unit tests: `UrlSigner`, `FormatNegotiator`, `QualityResolver`, `CachePathResolver`, `SourceSizeValidator`,
  `ColorProfile`, `ExifInteroperability`, `LocalFilesystemSource`,
  `NamedImageSource`,
  `SourcePath`, `IdSignImageExtension` (`monolog.logger` channel tag on the logging services, `sources`, `formats`, `device_sizes` and `format_quality` config, a container
  compiled with an `%env()%` value per option, tagged
  registration, compiled-container wiring — needs `symfony/yaml`, cache directory holding a source or a watermark
  refused, `..` folded, `route_prefix` from a parameter),
  `PurgeCacheCommand` (non-numeric or zero days refused, an age purge survives a file it cannot delete),
  `LocalFilesystemCacheStorage` (a write survives its directory being purged while it waited for the lock —
  `pcntl_fork`, skipped when fork fails or without pcntl; a purge survives a file it cannot delete and does not count
  it),
  `SrcsetGenerator`,
  `Placeholder` (type list, base64 body, `fromBinary()`, a 1 MiB body refused in linear time), `ImageAttributes` (JSON shape, `data-blur-placeholder` follows the
  placeholder, withers), `ImageAttributesResolver` (no generator call without blur, SVG, sizes, argument checks),
  `ImageAttributesExtension`/`ImageAttributesRuntime` (container-wired: decorator changes component and JSON alike, a custom generator over
  the alias changes component, `image_attributes()` and `image_placeholder()`, `image_attributes()` message),
  `ImageComponentSnapshotTest` (the HTML of the component cases pinned in `tests/Twig/Component/snapshots/`, rendered
  like ux-twig-component does through `RendersImageComponent`, no attribute printed twice; `UPDATE_SNAPSHOTS=1`
  rewrites them — review the diff),
  `ImageComponentSizesTest` (`sizes` on every `<source>` and `<img>` for each combination of `loading`, `fit`, given
  and computed height, smaller and larger `scale-down` source; SVG without `sizes`),
  `ImageUsageCheckerTest` (each development warning and its negatives through the component; off outside debug, no
  metadata read then),
  `ImageComponent` (per-format quality, map prop, broken source with `autoDimensions`/`scale-down` renders without
  height),
  `ImageUrlRuntime` (+ the extension declares the function on the runtime), `ImageUrlGenerator` (format gate, height/fit and `max_width` rules for width and height, SVG
  passthrough, quality resolved per negotiated format),
  `ImagickProcessor`
  (AVIF/WebP quality + AVIF lossless regression — skips when no AVIF encoder; + srcset breakpoint width; a watermark
  narrower than 1 px; a watermark taller than the output stays inside it with its margins, all 9 positions; the
  margin capped at a quarter of the side, a negative one counts as 0; opacity on a JPEG watermark, the first frame
  of a GIF watermark, a watermark's EXIF orientation, an Adobe RGB camera watermark),
  `ImageMetadataReader` (scale-down fit, EXIF orientation, broken source → `0×0`, warning, nothing cached),
  `BlurPlaceholderGenerator` (bitmap dimensions by the longer side and EXIF orientation, 1200×1, sRGB from P3/Adobe
  RGB, 4:4:4, edge colour, transparency per fixture, `blur.transparent`, cache key, broken header/body) —
  `ExifOrientation` is covered through these two; `PlaceholderCache` (key in the file name, read back, `none`, memo,
  custom generator gets transparent sources, missing source and both limits never reach the generator, broken header
  in memory until fixed, broken body cached, foreign exception passes, invalid cache content regenerated, settings
  switch → new files, key validation)
- Functional test: `ImageController` — caching headers per serve mode (controller: `private, no-cache`, 304 with an
  unchanged `If-Modified-Since`, 200 after a re-encode, SVG too; public: immutable also on a conditional request),
  cache hit/miss, invalid path (400), invalid signature (403), missing source (
  404), source above `max_source_pixels`/`max_source_bytes` (413, nothing cached), cached variant of a deleted source
  still served (cache before source, raster and SVG), avif/webp format
  generation, watermark processing, SVG passthrough (+ `sandbox`/`nosniff` headers), named sources
  (`@reference/` cache directory, unknown source 404, `@default/` 403/404, `@reference//x` 404), signed URL + `%0A`
  (400), signed URL with a leading zero (400)
- Route test: `ImageRouteTest` — `config/routes.yaml` through FrameworkBundle's router, the route path follows
  `route_prefix` and matches the URLs `CachePathResolver` generates (default and nested prefix, encoded src)
- Test fixtures: `tests/Fixtures/test.jpg` (100x75 red), `tests/Fixtures/detailed.jpg` (512x512 random noise — high
  entropy survives resize so quality has a large, encoder-version-independent effect; used by quality-sensitivity
  tests), `tests/Fixtures/rotated.jpg` (stored 40x30 with EXIF Orientation=6, displayed 30x40),
  `tests/Fixtures/rotated.webp` (same, as WebP with EXIF chunk), `tests/Fixtures/plain.webp` (40x30, no EXIF),
  `tests/Fixtures/p3.jpg` (64x48 flat rgb(100,199,80) with an embedded Display P3 profile — rgb(46,202,57) in sRGB),
  `tests/Fixtures/srgb-tagged.jpg` (same pixels with a compact sRGB profile; both profiles CC0 from
  Compact-ICC-Profiles), `tests/Fixtures/adobergb-r03.jpg` (same pixels, no profile, EXIF `InteropIndex=R03` written
  with exiftool — rgb(0,200,67) in sRGB), `tests/Fixtures/frames.gif` (two frames, 60x40 first and 1x1 last —
  `pingImage()` stops on the last frame; the all-frames `max_source_pixels` and first-frame tests),
  `tests/Fixtures/not-an-image.png` (text — `pingImage()` fails with "improper image header"),
  `tests/Fixtures/truncated.jpg` (`test.jpg` cut before its SOS marker — "missing SOS marker", IM6 and IM7),
  `tests/Fixtures/truncated.png` (64×64 PNG cut in half — header intact, `readImage()` fails),
  `tests/Fixtures/transparent-pixel.png` (40×30 opaque blue, one transparent corner pixel), `tests/Fixtures/opaque-rgba.png`
  (40×30 RGBA, fully opaque), `tests/Fixtures/transparent.gif` (palette with a transparent colour), `tests/Fixtures/tall.jpg`
  (20×100), `tests/Fixtures/logo.svg`, `tests/Fixtures/watermark.png`

## Configuration reference

```yaml
id_sign_image:
    device_sizes: [ 320, 480, 640, 750, 828, 1080, 1200, 1920, 2048, 3840 ]  # ≥ 1, each once; later file replaces
    default_quality: 80
    format_quality:                 # example; default none. format => 1-100, unlisted formats use default_quality
        avif: 55
        webp: 75
    sources:                        # name => absolute path; "@name/path" in src, no prefix = default
        default: '%kernel.project_dir%/data'
        reference: '%kernel.project_dir%/assets/reference'
    formats: [ 'avif', 'webp' ]       # FormatNegotiator::OUTPUT_FORMATS, each once; a later file replaces the list
    cache:
        ttl: 2592000                    # 30 days (controller mode only), ≥ 0; 0 = re-encode every request
        path: ~                         # absolute; default: %kernel.project_dir%/public + route_prefix
    blur:
        enabled: false
        size: 10                        # 1-64, longer side of the sample
        quality: 90                     # 1-100
        transparent: false              # true needs the application's script (README)
    default_watermark: ~                # Profile name from watermarks, or null
    watermarks:                         # names [A-Za-z0-9_-]+, kept verbatim
        copyright:
            path: '%kernel.project_dir%/data/watermark.png'   # absolute
            position: 'bottom-right'
            opacity: 50
            size: 20                    # 1-100, % of output width; fits the output minus margins, scales up too
            margin: 10                  # ≥ 0, output pixels, at most a quarter of the side
    auto_dimensions: false
    lossless: false                     # true lossless encoding for webp/avif (ignored for jpeg/png)
    max_width: 4096                     # guard against memory exhaustion; caps width and an explicit height
    max_source_bytes: 20971520          # 20 MiB, 0 disables
    max_source_pixels: 64000000         # 64 MP, width × height from the header before decoding, 0 disables
    file_permissions: 0o660             # owner rw; null = use umask default (YAML: 0660 is a string)
    directory_permissions: 0o770        # owner rwx
    serve_mode: 'public'                # 'public' or 'controller'; picks Cache-Control (controller: private, no-cache)
    route_prefix: '/_image'             # leading "/", no trailing "/"; route path and default cache.path follow it
```

Custom source implementations are services tagged `id_sign_image.source` with a `name` attribute; a custom default
re-points the `id_sign_image.source.default` alias. The pre-0.4 override of `LocalFilesystemSource`'s `$basePath`
argument still works and takes precedence over `sources.default`.

## Release process

When releasing a new version:

1. Update `version` in `composer.json`
2. Tag the release in git
