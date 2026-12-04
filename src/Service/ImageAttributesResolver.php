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
        private readonly BlurPlaceholderGenerator $blurGenerator,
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

        $resolvedHeight = $height;
        if (null === $height && ($autoDimensions ?? $this->globalAutoDimensions)) {
            $resolvedHeight = $this->metadataReader->calculateHeight($src, $width);
        }

        if ('scale-down' === $fit) {
            $sourceDimensions = $this->metadataReader->resolveScaleDownDimensions($src, $width, $resolvedHeight);

            if (null !== $sourceDimensions) {
                $width = $sourceDimensions['width'];
                $resolvedHeight = $sourceDimensions['height'];
            }
        }

        // height without fit is a layout hint only, see "Height semantics" in CLAUDE.md
        $processingHeight = null !== $fit ? $resolvedHeight : null;

        $sources = [];
        foreach ($this->formats as $format) {
            $formatQuality = $this->qualityResolver->resolve($format, $quality);
            $srcset = $this->srcsetGenerator->generateSrcsetString($src, $width, $processingHeight, $fit, $formatQuality, $format, $resolvedWatermark, $resolvedLossless);
            $mainPath = $this->cachePathResolver->resolve($src, $width, $processingHeight, $fit, $formatQuality, $format, $resolvedWatermark, $resolvedLossless);

            $sources[] = [
                'type' => FormatNegotiator::getMimeType($format),
                'srcset' => ('' !== $srcset ? $srcset.', ' : '').$this->routePrefix.'/'.CachePathResolver::encodeForUrl($mainPath).' '.$width.'w',
            ];
        }

        $fallbackFormat = FormatNegotiator::getFallbackFormat(pathinfo($src, \PATHINFO_EXTENSION));
        $fallbackPath = $this->cachePathResolver->resolve($src, $width, $processingHeight, $fit, $this->qualityResolver->resolve($fallbackFormat, $quality), $fallbackFormat, $resolvedWatermark, $resolvedLossless);

        // Only when the image asks for one: generate() reads blur.txt or decodes the source.
        $placeholder = null;
        if ($blur ?? $this->blurEnabled) {
            $dataUri = $this->blurGenerator->generate($src);
            $placeholder = '' !== $dataUri ? Placeholder::fromDataUri($dataUri) : null;
        }

        return new ImageAttributes(
            $this->routePrefix.'/'.CachePathResolver::encodeForUrl($fallbackPath),
            $width,
            $resolvedHeight,
            $sizes ?? '100vw',
            $sources,
            $placeholder,
            self::DEFAULT_ATTRIBUTES,
        );
    }
}
