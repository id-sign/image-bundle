# Upgrading

What an application has to check or change when it upgrades `id-sign/image-bundle`, newest version first. Each
section covers an upgrade from the named version or an earlier one — read every section between your version and the
one you upgrade to.

## From v0.6.1 or earlier

### Web server: caching header for cached files (public mode)

PHP sends `Cache-Control: public, max-age=31536000, immutable` with the first response of a variant only; the web
server serves the file after it and, with the README's examples up to 0.6.1, sent no `Cache-Control`. The examples in
README "Public mode" now add it — recommended, not required:

- **nginx:** `location ^~ /_image/` with `add_header Cache-Control …`. When you switch an existing block to `^~`, move
  the SVG security headers into it (`map $uri $image_svg_csp`, see the README) and remove the old
  `location ~* ^/_image/.+\.svg$`: under `^~` it never applies, and cached SVGs would be served without
  `Content-Security-Policy: sandbox`.
- **Caddy / FrankenPHP:** `header @image ?Cache-Control …` (with the `?`).
- **Apache:** `Header always setifempty Cache-Control …` in `<Location "/_image/">`, and `ExpiresActive Off` for the
  image URLs if `mod_expires` is on.

### Templates: `:blur="false"`

With `blur.enabled: true`, a false value of `blur` on `<twig:Image>` now switches the placeholder off for that image;
it was ignored and the placeholder rendered anyway. That covers `:blur="false"` and every other false-like value —
`:blur="0"`, `blur=""` — and, the case to look for, a wrapper component that passes its own `bool $blur = false` on
(`:blur="blur"`): every image rendered through it loses its placeholder. Make such a prop `?bool $blur = null` (null
follows the configuration) or leave it out. `blur="false"` without the colon is the string `"false"` and still means
`true`.

### Cache: watermarks larger than the output

A watermark is now kept inside the output with its margins. It was sized by the output width alone, so on a wide
variant (a `fit="cover"` banner) a watermark taller than the variant lost its top, or for `center-*` its top and
bottom. Two more changes follow from it: with `size` near 100 the watermark is now narrower by the two side margins,
and a `margin` is capped at a quarter of the variant's side (it pushed the watermark out of small variants). The
watermark image itself is read like a source now: `opacity` also applies to one without an alpha channel (a JPEG was
composited fully opaque), an animated one contributes its first frame (it was the last), and its EXIF orientation and
an Adobe RGB camera tag (EXIF R03 without a profile) are applied.

Variants already cached keep the old watermark until they are re-encoded — their URLs do not change, so one srcset can
mix both. If a profile is affected (a large `size`, a tall watermark image, wide crops, a `margin` above a quarter of
the smallest variant's side, a JPEG, animated or EXIF-rotated watermark image), purge the watermarked sources with
`php bin/console image:purge <src> --force` each (a directory prefix such as `uploads/gallery` covers everything
below it). `image:purge --force` without a source empties the whole cache — every variant, dimension and placeholder:
then open pages with many images once before the traffic does, a cold placeholder cache can run into
`max_execution_time` (see README, `blur`). In public mode browsers and CDNs keep the old variants (`immutable`) until
they expire.

## From v0.6.0 or earlier

### Security: caching headers in controller mode

Controller mode — the one for access-controlled images — answered `Cache-Control: public, max-age=31536000,
immutable`. With a firewall that uses the session Symfony rewrote it to `private`, but a stateless one (a token, HTTP
Basic, an API key) left it public, so a CDN or reverse proxy in front of the application could store a protected image
and serve it to anyone with the URL. Controller mode now answers `Cache-Control: private, no-cache` and `304 Not
Modified` while the variant is unchanged.

- **A CDN in front of controller mode no longer caches the images.** If you use controller mode for `cache.ttl` only,
  with no access control on the image route, a response listener can put `public` back — README, "Shared caches and
  CDN". If your CDN caches everything regardless of `Cache-Control`, exclude the image route for protected images.
  Purge the CDN once if it may already hold protected images.
- **Browsers ask on every view**, so the firewall decides every time: revoked access and a logout take effect at
  once. An unchanged variant costs a 304 without the file. With a session firewall that is cheaper than before
  (Symfony turned the response into `private, max-age=0` and every view was a full 200); with a stateless one it
  replaces a year in the browser cache — the hole this fixes. A variant re-encoded after the TTL (a replaced source, a
  changed watermark) now reaches the browser. Responses already in a browser cache keep the old `immutable` header
  until they expire.
- **`serve_mode` now matters at runtime.** It used to change nothing in the bundle's code; the headers now follow it.
  A cache outside the document root with `serve_mode` left at its default `public` keeps the old public headers — set
  `serve_mode: controller`.
- `ImageController` has a new constructor argument, `$serveMode` (wired in `services.yaml`); only a service
  definition of your own that builds the controller needs it.

## From v0.5.0 or earlier

### Bug fixes

A source whose header ImageMagick cannot read — a text file or an HTML error page saved with an image extension, a
JPEG cut off before its image data — threw an `ImagickException` out of `ImageMetadataReader`. With `autoDimensions`
(or `auto_dimensions: true`) or `fit="scale-down"`, every page showing such an image answered 500. It now renders like
a missing source: no `height`, nothing written to `meta.json` (a replaced file is picked up without
`deleteBySource()`), and a warning in the log on every render that shows it. The image URL still fails in the
controller (500).

The blur placeholder had the same failure: a broken source with `blur` answered 500 on every page showing it — and so
did any ImageMagick error while making the placeholder, or a cache directory that could not be written. Now an
unreadable source renders without the placeholder and without the height, with a warning. A cache directory that
cannot be written keeps the height (the source is pinged again on the next render) and skips the placeholder (it would
be decoded on every render), with a warning; a write that still fails (a full disk) keeps both. A broken header (cheap to
retry) is kept in memory only, so a fixed file is picked up on the next request; a failure after the header (a PNG cut
in half, a resource limit, a read error — expensive to decode again) is cached as `broken` for 10 minutes and then
tried again, logged at each attempt. Find such sources with `grep -rlx broken --include='placeholder-*.txt'` in
the cache directory. Write uploads atomically (temp file in the
target directory, then `rename()`) and call `deleteBySource()` after replacing a file: a page rendered while a
JPEG or WebP is half written caches a half-empty variant, dimensions and placeholder.

### Logging

The bundle's services log to their own Monolog channel, `id_sign_image` (tag `monolog.logger`; ignored without
MonologBundle). The warnings about ICC profiles that cannot be converted used to go to the default `app` channel: a
handler that lists channels explicitly (`channels: ['app']`) no longer receives them — add `id_sign_image` there, or
route the channel on its own (README, Logging).

### Blur placeholder

The placeholder is blurred on the server and stays under the image: `<img>` no longer gets `filter: blur(20px)` nor an
inline `onload` (which a CSP without `'unsafe-inline'` in `script-src-attr` blocked, leaving the image blurred for
good). Check what this changes for you:

- **Sources with transparent pixels lose their placeholder** by default — it would show through. `blur.transparent:
  true` brings it back, but then your application has to remove the background after load with its own script
  (README, `blur` → Transparent sources).
- `blur.size` is now the **longer side** of the sample (it was the width): landscape photos are unchanged, portrait
  ones get a slightly coarser placeholder (3:4 was 10×13, now 8×10), tall images no longer blow up the HTML.
- The default `blur.quality` is **90** (was 30): q30 shifted colours and showed blocks. A value you set yourself stays;
  below 90 the placeholder gets blotchy. Each placeholder grows to ~330 B of HTML after gzip (was ~140 B).
- **A `blur.size` above the default now costs much more HTML:** the inlined bitmap is 4× the sample at q90 4:4:4, so a
  data URI is about 2.5 kB at `blur.size: 32` and 6 kB or more at 64 (per image, per page). If you raised `blur.size`,
  check the table in README (`blur`) and consider going back to 10–16.
- `object-fit: contain` in a box of another aspect ratio shows the blurred background beside the image.
- The placeholder needs `style-src 'unsafe-inline'` and `img-src data:`; without them it is dropped and the image is
  sharp.

### Templates and output

- `<img>` with a placeholder: `style="background-image:url(&quot;data:…&quot;);background-size:cover;
  background-position:center;background-repeat:no-repeat;background-clip:content-box;background-origin:content-box;…"`
  (your `style` is appended) and `data-blur-placeholder=""`, a hook for scripts and CSS. No `onload`, no `filter`.
- `sizes` and `style` are printed once: values you give on the component are merged (`style`) or used by the bundle
  (`sizes`). A `data-blur-placeholder` you give yourself is printed as you give it (instead of the bundle's).
- `sizes` given inside the `attributes` key (`{{ component('Image', {…, attributes: {sizes: '50vw'}}) }}`) is used as
  before; see `sizes` below for where it is printed now.
- The component template renders from one variable, `image` (`ImageAttributes`, see below). The variables of 0.5 —
  `sources`, `fallbackSrc`, `svgSrc`, `resolvedHeight`, `showBlur`, `blurDataUri` — are gone. Overriding the bundle
  template (`templates/bundles/IdSignImageBundle/`) is not a promised API; an override has to be rewritten on `image`.

### `sizes`

- `sizes` now goes on `<img>` too, with the value of the `<source>` elements. Up to 0.5 the template consumed it and
  `<img>` got it only with a blur placeholder (as a side effect), so elsewhere a `sizes="auto, …"` you wrote did not
  work (browsers ignore `auto` on a `<source>` unless `<img>` has it). Mind the other side: browsers lay out an `<img>`
  whose `sizes` starts with `auto` from its `width`/`height` alone (`contain: size`, 300×150 without them), lazy or
  not — one written by hand without a `height` of the file's real ratio, harmless until now, squashes or distorts the
  image after the upgrade.
- Without `sizes` the default is `auto, 100vw` when the image is `loading="lazy"` and the bundle knows the file's
  aspect ratio (`fit="cover"` with a height, a height from `autoDimensions`, `scale-down` with a source that fits the
  box) and the srcset has more than one candidate; otherwise `100vw` as before. Such lazy images then download the candidate for their laid-out width instead of
  the viewport's — usually a smaller one: expect **a wave of encodes** for breakpoints not cached yet after the deploy
  (noticeable on a large site, controller mode included). Images with their own `sizes` are not affected; to keep
  `100vw` everywhere, decorate `ImageAttributesResolverInterface` (README, Picking sizes).
- Check your CSS before the deploy: an `<img>` with `sizes="auto…"` takes its width from the `width` attribute only,
  so a stylesheet rule `img { width: auto }` (some CMS themes and older resets) shrinks such images to 300×150.
  `max-width: 100%; height: auto` and `width: 100%` are fine.
- SVG images get no `sizes` (a given one is dropped; without `srcset` it meant nothing).

### Development warnings

With `kernel.debug` the component logs warnings (channel `id_sign_image`, profiler) for `loading="lazy"` with
`fetchpriority="high"`, a hint `height` whose ratio differs from the source, and a missing `sizes` where `auto` does
not apply — README, Logging → Development warnings. Nothing changes in production; in development the height check
reads source dimensions (and writes `meta.json`) for images that set a height.

### Configuration

- New `blur.transparent` (default `false`), see above.
- `blur.quality` defaults to 90, `blur.size` means the longer side.

### Cache

- Placeholders are cached as `placeholder-{key}.txt` (e.g. `placeholder-v1-10-90.txt`; the key holds the encoding
  version and the settings) next to the variants; `none` in such a file means "no placeholder" (e.g. a transparent
  source), `broken` a source that failed (tried again after 10 minutes). After the deploy
  every image with `blur` gets its placeholder generated once, on the first render that shows it (a full source
  decode per image — tens of ms for a JPEG photo, 0.3–1 s for a 12–24 MP PNG, WebP or HEIC). A page generates all
  its missing placeholders in one request, so a listing of dozens of large non-JPEG sources can hit
  `max_execution_time` on the first render: open such pages once right after the deploy, or raise the limit for that
  time. Only one worker generates a given source; pages rendered meanwhile by other workers show that image without
  a placeholder. Deploy outside peak hours if many pages use `blur`. Changing `blur.size`, `blur.quality` or `blur.transparent` later regenerates them without a purge.
- The old `blur.txt` files are no longer read; they stay until `image:purge` or `deleteBySource()` removes them.

### PHP API

- New: `ImageAttributesResolverInterface` (service alias, decoratable) with `ImageAttributes` and `Placeholder`, and
  the Twig functions `image_attributes()` and `image_placeholder()` — README, "Image attributes outside the
  component". Public API: breaking changes only with a minor version and an entry here.
- New: `PlaceholderGeneratorInterface` (service alias; `generate(string $src): ?Placeholder`, `getCacheKey()`) and
  `UnreadableSourceException` — README, `blur` → Custom placeholders.
- `BlurPlaceholderGenerator` is no longer the service to call for a placeholder: it is the `final` default
  implementation of `PlaceholderGeneratorInterface`, with a new constructor (`ImageSourceInterface`, size, quality,
  transparent, logger) and `generate()` returning `?Placeholder`; the cache around it is internal. The service is no
  longer registered under its class name (id `id_sign_image.placeholder_generator.default`, behind the
  `PlaceholderGeneratorInterface` alias), so code that autowires `BlurPlaceholderGenerator` fails at container build
  ("no such service exists") rather than running without the cache and the source limits. Code that called
  `generate()` for a data URI uses `ImageAttributesResolverInterface` (`->placeholder`) or `image_placeholder()`; code
  that built, extended or decorated it for other placeholders implements or decorates `PlaceholderGeneratorInterface`.
  An external URL as a placeholder is no longer possible.
- `image_url()` is implemented by the new `ImageUrlRuntime` (a Twig runtime, autoconfigured): `ImageUrlExtension` only
  declares the function and takes no arguments. Code that called `ImageUrlExtension::imageUrl()` or built the extension
  by hand uses `ImageUrlRuntime` (same constructor and method). The services behind `image_url()` are now built only
  when it is called.
- `ImageComponent`'s constructor takes `(ImageAttributesResolverInterface, QualityResolver, int $maxWidth)`; the
  configuration it used to receive goes to `ImageAttributesResolver`, and `postMount()` takes `array $data = []` (the
  attributes left after the props). Only code that builds or extends the component is affected — a subclass that
  overrides `postMount(): void` no longer matches the signature; decorate `ImageAttributesResolverInterface` instead.
  Its getters `getShowBlur()` and `getBlurDataUri()` are gone (`getImage()->placeholder`).

## From v0.4.0 or earlier

### Security

A number with a leading zero in a signed URL (`_0800_` for `_800_`) verified like the original and was encoded and
cached as another file, so a single public image URL could fill the disk. Such URLs — the bundle never generates them
— now answer 400, as does a width, height or quality of `0`, which earlier versions put into a URL when `0` was passed.
Variants already created that way stay on disk until the next `image:purge`.

### Configuration values that now fail the container build

These used to pass and break only when an image was rendered or requested:

- `default_quality`, `format_quality` or `blur.quality` outside 1-100.
- `formats` with anything but `avif`, `webp`, `jpeg` and `png`, or with a format twice — `jpg`, `AVIF` or `gif`
  rendered a `<source>` whose URLs answered 400.
- `device_sizes` with a breakpoint below 1 or listed twice — a `0` rendered `0w`, which makes browsers drop the whole
  srcset.
- A `default_watermark` that names no profile in `watermarks` — every image URL answered 400.
- A watermark profile name with characters other than letters, digits, `_` and `-`, a relative watermark `path`, a
  watermark `size` outside 1-100 or a negative `margin`.
- `blur.size` outside 1-64.
- A negative `cache.ttl`. `0` stays valid: in controller mode it re-encodes on every request (debugging only).
- A relative or empty `cache.path` — under PHP-FPM it resolved against `public/`, so a cache meant to be private was
  served without the firewall.
- `file_permissions` or `directory_permissions` that are negative or do not give the owner read/write (files) or
  read/write/execute (directories). Write `0o660`: `660` is decimal, and the `0660` of earlier READMEs is a string in
  YAML and never built.
- A `route_prefix` that does not start with `/`, ends with one, has a `.` or `..` segment or characters other than
  letters, digits and `._~-`. A `%parameter%` is resolved first and its value is what has to pass.
- A cache directory (`cache.path`, or the new default `public/<route_prefix>`) that is a source directory or contains
  one — `image:purge` empties the cache directory and would delete the source images — or that holds a watermark
  `path`, which the first purge would delete (500 for every watermarked variant afterwards). `//`, `/./` and `/../`
  segments are folded before the comparison, so `public/images/../_image/uploads` counts as inside `public/_image`.

### Configuration merging and environment variables

A `formats` or `device_sizes` list in a later config file (e.g. `when@prod`) now replaces the earlier one. It used to
be appended (`[avif, webp]` + `[webp]` gave `[avif, webp, webp]`), so a file that relied on appending must list every
value it wants.

Watermark profile names are kept verbatim. Symfony used to turn `brand-logo` into `brand_logo`, so
`default_watermark: brand-logo` and `watermark="brand-logo"` answered 400 while `brand_logo` worked. If your templates
use the underscore form of a dashed profile name, rename the profile to that form or change the templates — an unknown
name in `default_watermark` fails the build, an unknown `watermark` attribute still answers 400 per image. A profile
defined with a dash and partially overridden in another config file under its underscore form (`brand-logo` in the
base file, `brand_logo` in `when@prod`) no longer merges into one profile: the override is a new profile, which fails
the build for its missing `path`. Use the same spelling in every file.

Options set through `%env()%` build — as in v0.4, and now also `sources` and `max_width`, which did not; their values
are checked only when written literally. A permission mode from `%env(int:…)%` is decimal: `432` for 0o660, `504` for
0o770. The exception is `route_prefix`: it is now the path of the bundle route and of the default cache directory,
both fixed when the container is built, so an `%env()%` value fails the build with that explanation.

### `image:purge`

`--modified-before` and `--accessed-before` take a whole number of days, at least 1; anything else fails with an
error. A value such as `thirty` used to count as 0 days and purged the whole cache — and `0` itself means the same, so
it is refused too (run `image:purge --force` without the option to purge everything).

A purge no longer aborts when a file or directory vanishes while it runs (a request renaming its staging file, a second
purge, the application's `deleteBySource()`): under Symfony's ErrorHandler the warning became an exception that left
the rest of the cache untouched — in public mode stale variants served forever. A file the purge cannot delete is no
longer counted in "Deleted N cached file(s)".

### Route and cache directory

The image route now takes its path from `route_prefix`. The custom-prefix recipe of earlier READMEs — importing the
routes with `prefix: /media/images` — produced the route `/media/images/_image/{path}` while the URLs were
`/media/images/…`, so every uncached image answered 404. Drop the `prefix:` from the import and keep `route_prefix`.
If you worked around it with `route_prefix: '/media/images/_image'` and the import prefix, drop the import prefix and
keep that `route_prefix`.

Without an explicit `cache.path`, a custom prefix now caches under `public/<route_prefix>` (where `try_files` looks)
instead of `public/_image`; the old directory can be deleted. That directory belongs to the bundle: `image:purge`
empties it, files of your own included — with `route_prefix: /images` over a `public/images/` that holds your static
images, move either the images or the prefix.

### Templates, `image_url()` and `ImageUrlGenerator`

A `fit` other than `cover`, `contain` or `scale-down`, or a `height` below 1, now throws an `InvalidArgumentException`
in the component, `image_url()` and `ImageUrlGenerator`. It used to render URLs that answered 400 (`fit="none"`: 403),
so every `<source>` of the image was broken without an error anywhere. A height calculated from the aspect ratio is at
least 1 px (a 1200×1 separator at 400 px rounded to 0).

An explicit `height` above `max_width` throws there as well, like a `width` above it: the controller trusts the
signature, and with `fit="cover"` a mistyped `height="60000"` scaled the source to cover that box before the crop —
minutes of disk-backed processing while holding the variants-directory lock. Raise `max_width` if an output really
needs to be taller than that.

A `quality` outside 1-100 passed to the component, `image_url()` or `ImageUrlGenerator` throws an
`InvalidArgumentException` instead of producing a URL.

`ImageUrlGenerator::generate()` and `generateFromRequest()` without a `quality` argument used a hard-coded `80`; they
now use the configured quality of the format (`format_quality`, then `default_quality`), like `<twig:Image>` and
`image_url()`. With `default_quality: 80` and no `format_quality` nothing changes; otherwise those URLs change once.

### PHP API

`ImageComponent` takes a `QualityResolver` in place of `int $defaultQuality`, `ImageUrlGenerator` takes one after the
`FormatNegotiator`, and `ImageUrlExtension` lost both `$defaultQuality` and `$maxWidth` — it delegates the argument
checks to the new `ImageUrlGenerator::assertArguments()`. `CachePathResolver::assertHeight()` takes the maximum as its
second argument (`assertHeight(?int $height, int $maxHeight, string $context)`). This matters only if you construct
them yourself or override their service definitions: a definition that binds `$defaultQuality` or `$maxWidth` on the
extension no longer compiles — drop the binding and set `default_quality` / `format_quality` / `max_width` in the
bundle configuration instead.

## From v0.3.0 or earlier

A leading `@` in `src` now selects a named source. A file of the default source whose first path segment starts with
`@` (`data/@scope/hero.jpg`, rendered as `src="@scope/hero.jpg"`) is read as a reference to a source named `scope` and
returns 404. Either rename the directory, or register it as that source —
`sources: { scope: '%kernel.project_dir%/data/@scope' }` — which keeps the existing URLs and cache entries valid
because `src`, signature and cache directory stay the same.

The default `device_sizes` gained `320` and `480`. Images rendered with a larger `width` get up to two new srcset
candidates per format; browsers on narrow viewports request them and they are generated on first request like any
other variant, so expect a small, one-off wave of cache misses. Set `device_sizes` explicitly to the previous list
(`[640, 750, 828, 1080, 1200, 1920, 2048, 3840]`) to keep the old markup.

Variant generation now locks the variant's directory instead of a `.lock` file next to each variant. `*.lock` files
left behind by earlier versions are unused; the next `image:purge --force` removes them. Large JPEG sources are decoded
at a reduced size when they are much larger than the output; dimensions are unchanged, so cached variants stay valid.

If you construct `ImagickProcessor`, `ImageMetadataReader` or `BlurPlaceholderGenerator` yourself rather than through
the container, their cache-directory and permission arguments are gone: the two readers take a `CacheStorageInterface`
and write `meta.json`/`blur.txt` atomically through it, the processor writes to the path it is given.

In controller mode the controller now checks the cache before the source, so a cache hit costs no source lookup. A
cached variant of a deleted source is served until `cache.ttl` expires or the cache is purged — the same behaviour
public mode has always had with `try_files`. Call `deleteBySource()` when you delete a source image.

A new `max_source_pixels` limit (default 64 million pixels) rejects source images above 64 MP before they are
decoded. Raise it or set it to `0` if you serve larger sources (medium-format photography, 200 MP phone modes). A
source above `max_source_bytes` or `max_source_pixels` now answers `413` instead of a server error, and a page that
renders it is no longer broken: it renders without `height` and blur, like for a missing source.

Sources with an embedded non-sRGB ICC profile — Display P3 (every iPhone photo), Adobe RGB, CMYK — and camera JPEGs
in Adobe RGB mode (EXIF `R03`, no profile) are now converted to sRGB before the metadata is stripped. Earlier
versions stripped the profile without converting, so their variants and blur placeholders of such sources have
washed-out colours. The URLs are unchanged, so purge them:
`image:purge <src> --force` per source, or `image:purge --force` for everything.

Formats, URLs and responses:

- The controller generates only the configured `formats` plus the source's fallback format; a URL with another
  extension answers `404` (it used to produce the variant), and `.jpg` is no longer accepted as a variant extension
  (the bundle always generated `.jpeg`).
- `image_url(format=…)` and `ImageUrlGenerator::generate()` throw an `InvalidArgumentException` for a format the
  controller would not serve — the typical hit is an `og:image` requested as `jpeg` from a WebP or PNG source, switch
  it to `webp` (see [`image_url()`](README.md#twig-function-image_url)) — and without a request they return the
  source's fallback format when `webp` is not configured (previously always `.webp`).
- A multi-frame source (GIF, APNG, animated WebP, multi-page TIFF) is now processed from its first frame — it used to
  be the last — and all frames count towards `max_source_pixels`.
- `image_url()` and `ImageUrlGenerator` return the passthrough URL for an `.svg` source instead of a signed raster URL.
- Responses carry an explicit `Content-Type` (previously guessed through `symfony/mime`, which the bundle never
  required), and SVG responses from the controller add `Content-Security-Policy: sandbox` and
  `X-Content-Type-Options: nosniff`.
- `ImageUrlGenerator::generate()` and `generateFromRequest()` now follow the component's rules: a `height` without
  `fit` is no longer part of the URL (such URLs used to resize to the exact box and distort the image — the new URL is
  a new cache variant), and a `width` above `max_width` or below 1 throws.
- A leading slash in `src` is dropped like `@default/`, so `/photo.jpg` and `photo.jpg` share one URL; a `src` with a
  leading slash used to produce `/_image//…` URLs.
- If a custom `ImageSourceInterface` enforced per-image authorization in `exists()`, move it in front of the route —
  see [Security model](README.md#security-model).

## From v0.2.4 or earlier

Cached dimensions (`meta.json`) and blur placeholders (`blur.txt`) now follow EXIF orientation. Entries cached by an
older version keep the stored (unrotated) size of rotated photos, so purge once after upgrading — everything with
`php bin/console image:purge --force`, or only the affected sources with `image:purge <src> --force`.

Srcset breakpoints for `fit="contain"` and `fit="scale-down"` now round the box height up, so every candidate is
exactly as wide as its `w` descriptor. Their URLs changed; the old variants stay in the cache until `image:purge`.
