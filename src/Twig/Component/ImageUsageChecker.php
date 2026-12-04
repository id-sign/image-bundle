<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Twig\Component;

use IdSign\ImageBundle\Service\ImageAttributes;
use IdSign\ImageBundle\Service\ImageMetadataReader;
use Psr\Log\LoggerInterface;

/**
 * Warnings about a <twig:Image> that renders but costs bandwidth or layout stability, logged to the "id_sign_image"
 * channel (visible in the profiler). With kernel.debug only: the height check reads source metadata — and writes
 * meta.json — where production would not.
 *
 * @internal
 */
final class ImageUsageChecker
{
    public function __construct(
        private readonly ImageMetadataReader $metadataReader,
        private readonly bool $enabled = false,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param int|null    $height        the height prop as given
     * @param string|null $sizes         the sizes attribute as given (null = none)
     * @param string|null $loading       the loading attribute as given
     * @param string|null $fetchPriority the fetchpriority attribute as given
     */
    public function check(string $src, ?int $height, ?string $fit, ?string $sizes, ?string $loading, ?string $fetchPriority, ImageAttributes $image): void
    {
        if (!$this->enabled || null === $this->logger || null === $image->sizes) {
            return; // SVG: no srcset, no metadata
        }

        $context = ['src' => $src];

        if (null !== $loading && 0 === strcasecmp($loading, 'lazy') && null !== $fetchPriority && 0 === strcasecmp($fetchPriority, 'high')) {
            $this->logger->warning('<twig:Image src="{src}"> has loading="lazy" and fetchpriority="high": a lazy image waits for layout, so the priority is lost. The main image of the page gets fetchpriority="high" without loading="lazy".', $context);
        }

        // A height the file does not get (no fit; contain or a larger scale-down source with a given height) is only a
        // hint: with another ratio the layout shifts once the image loads, with sizes="auto" it is distorted. cover crops
        // the file to the box. calculateHeight() rounds, hence ±1 px.
        if (null !== $height && 'cover' !== $fit && null !== $image->height) {
            $fileHeight = $this->metadataReader->calculateHeight($src, $image->width);

            if (null !== $fileHeight && abs($fileHeight - $image->height) > 1) {
                $this->logger->warning('<twig:Image src="{src}"> renders width="{width}" height="{height}", but the source ratio gives height {fileHeight} at that width: the layout shifts once the image loads (distorted with sizes="auto"). Use the source ratio (autoDimensions), or fit="cover" to crop to the box.', $context + [
                    'height' => $image->height,
                    'width' => $image->width,
                    'fileHeight' => $fileHeight,
                ]);
            }
        }

        // Without sizes the browser picks by the viewport width — unless the bundle used "auto" or a decorator set one.
        // With a single candidate (width below the smallest device_sizes entry, or no <source> with formats: []) there
        // is nothing to pick, so no warning.
        if (null === $sizes && '100vw' === $image->sizes && [] !== $image->sources && substr_count($image->sources[0]['srcset'], ', ') > 0) {
            $this->logger->warning('<twig:Image src="{src}"> has no sizes: the browser downloads the candidate for the full viewport width (100vw). Set sizes to the rendered width (e.g. sizes="(min-width: 1024px) 33vw, 100vw"); sizes="auto" is added only to lazy images with a known aspect ratio.', $context);
        }
    }
}
