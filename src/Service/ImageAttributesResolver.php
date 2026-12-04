<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Service;

use IdSign\ImageBundle\Cache\CachePathResolver;
use IdSign\ImageBundle\Source\SourcePath;

final class ImageAttributesResolver implements ImageAttributesResolverInterface
{
    /**
     * <img> attributes the bundle sets unless the image gives its own.
     */
    private const DEFAULT_ATTRIBUTES = ['decoding' => 'async'];

    /**
     * @param list<string> $formats
     */
    public function __construct(
        private readonly SrcsetGenerator $srcsetGenerator,
        private readonly CachePathResolver $cachePathResolver,
        private readonly PlaceholderCache $placeholders,
        private readonly ImageMetadataReader $metadataReader,
        private readonly QualityResolver $qualityResolver,
        private readonly ImageUrlGenerator $urlGenerator,
        private readonly array $formats,
        private readonly string $routePrefix,
        private readonly bool $blurEnabled,
        private readonly bool $globalAutoDimensions,
        private readonly ?string $defaultWatermark,
        private readonly bool $globalLossless,
    ) {
    }

    /**
     * "auto, 100vw" lets a lazy image pick its candidate by its laid-out width instead of the viewport's (a 400 px
     * column on a 1280 px screen: 480w instead of 1280w). Only when it is safe: browsers apply sizes="auto" only to
     * loading="lazy" images, and their UA rule `img:is([sizes="auto" i], [sizes^="auto," i]) { contain: size;
     * contain-intrinsic-size: 300px 150px }` takes the aspect ratio from width/height alone — a height that is only a
     * hint (no fit; contain or a larger scale-down source with a given height) would squash or distort the image.
     * Browsers without sizes="auto" (Safari) use the 100vw after the comma. Not with a single candidate (a width below
     * the smallest device_sizes entry, or formats: []): there is nothing to pick, only the UA rule to risk.
     */
    private static function defaultSizes(?string $loading, bool $ratioKnown, bool $severalCandidates): string
    {
        // loading is an enumerated attribute: ASCII case-insensitive, no trimming.
        return $severalCandidates && $ratioKnown && null !== $loading && 0 === strcasecmp($loading, 'lazy') ? 'auto, 100vw' : '100vw';
    }

    public function resolve(
        string $src,
        int $width,
        ?int $height = null,
        ?string $fit = null,
        int|array|null $quality = null,
        string|false|null $watermark = null,
        ?bool $lossless = null,
        ?bool $autoDimensions = null,
        ?bool $blur = null,
        ?string $sizes = null,
        ?string $loading = null,
    ): ImageAttributes {
        $src = SourcePath::normalize($src);

        // The component checks first with its prop-specific messages; this covers direct callers (a fraction of a μs).
        $this->urlGenerator->assertArguments($src, $width, $height, $fit, $quality, 'ImageAttributesResolver::resolve()');

        if (SourcePath::isSvg($src)) {
            return new ImageAttributes($this->routePrefix.'/'.CachePathResolver::encodeForUrl($src), $width, $height, null, [], null, self::DEFAULT_ATTRIBUTES);
        }

        $resolvedWatermark = match (true) {
            false === $watermark => null,
            \is_string($watermark) => $watermark,
            default => $this->defaultWatermark,
        };
        $resolvedLossless = $lossless ?? $this->globalLossless;

        // Whether width × height on <img> has the aspect ratio of the file — set where it becomes known, not derived from
        // fit and height later: sizes="auto" sizes the image by it (see sizes() below).
        $ratioKnown = false;

        $resolvedHeight = $height;
        if (null === $height && ($autoDimensions ?? $this->globalAutoDimensions)) {
            $resolvedHeight = $this->metadataReader->calculateHeight($src, $width);
            $ratioKnown = null !== $resolvedHeight; // the source ratio; contain/scale-down keep it
        }

        if ('scale-down' === $fit) {
            $sourceDimensions = $this->metadataReader->resolveScaleDownDimensions($src, $width, $resolvedHeight);

            if (null !== $sourceDimensions) {
                $width = $sourceDimensions['width'];
                $resolvedHeight = $sourceDimensions['height'];
                $ratioKnown = true; // the file is the source size
            }
        }

        if ('cover' === $fit && null !== $resolvedHeight) {
            $ratioKnown = true; // cropped to the box exactly
        }

        // height without fit is a layout hint only, see "Height semantics" in CLAUDE.md
        $processingHeight = null !== $fit ? $resolvedHeight : null;

        $sources = [];
        $severalCandidates = false; // the same breakpoints for every format
        foreach ($this->formats as $format) {
            $formatQuality = $this->qualityResolver->resolve($format, $quality);
            $srcset = $this->srcsetGenerator->generateSrcsetString($src, $width, $processingHeight, $fit, $formatQuality, $format, $resolvedWatermark, $resolvedLossless);
            $severalCandidates = '' !== $srcset;
            $mainPath = $this->cachePathResolver->resolve($src, $width, $processingHeight, $fit, $formatQuality, $format, $resolvedWatermark, $resolvedLossless);

            $sources[] = [
                'type' => FormatNegotiator::getMimeType($format),
                'srcset' => ('' !== $srcset ? $srcset.', ' : '').$this->routePrefix.'/'.CachePathResolver::encodeForUrl($mainPath).' '.$width.'w',
            ];
        }

        $fallbackFormat = FormatNegotiator::getFallbackFormat(pathinfo($src, \PATHINFO_EXTENSION));
        $fallbackPath = $this->cachePathResolver->resolve($src, $width, $processingHeight, $fit, $this->qualityResolver->resolve($fallbackFormat, $quality), $fallbackFormat, $resolvedWatermark, $resolvedLossless);

        // Only when the image asks for one: a cache miss decodes the source.
        $placeholder = ($blur ?? $this->blurEnabled) ? $this->placeholders->get($src) : null;

        return new ImageAttributes(
            $this->routePrefix.'/'.CachePathResolver::encodeForUrl($fallbackPath),
            $width,
            $resolvedHeight,
            $sizes ?? self::defaultSizes($loading, $ratioKnown, $severalCandidates),
            $sources,
            $placeholder,
            self::DEFAULT_ATTRIBUTES,
        );
    }
}
