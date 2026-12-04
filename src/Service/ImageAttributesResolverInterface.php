<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Service;

/**
 * The one place that decides <source>, srcset, sizes and the placeholder of an image — for <twig:Image>,
 * image_attributes() and PHP callers alike. Decorate the service (alias of this interface) to change the output for
 * all of them at once, per request, route or source.
 */
interface ImageAttributesResolverInterface
{
    /**
     * Arguments as the <twig:Image> props of the same name; null takes the bundle configuration. $sizes is the sizes
     * attribute (null = the bundle's default: "auto, 100vw" for a lazy image whose file aspect ratio is known, else
     * "100vw"), $loading the loading attribute the image is rendered with.
     *
     * @param int|array<string, int>|null $quality
     *
     * @throws \InvalidArgumentException for an argument <twig:Image> would refuse (width, height, fit, quality)
     */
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
    ): ImageAttributes;
}
