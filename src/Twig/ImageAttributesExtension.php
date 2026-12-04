<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Twig;

use IdSign\ImageBundle\Service\BlurPlaceholderGenerator;
use IdSign\ImageBundle\Service\ImageAttributes;
use IdSign\ImageBundle\Service\ImageAttributesResolverInterface;
use IdSign\ImageBundle\Service\ImageUrlGenerator;
use IdSign\ImageBundle\Service\Placeholder;
use IdSign\ImageBundle\Source\SourcePath;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * image_attributes(): what <twig:Image> renders, as an object (|json_encode for client code).
 * image_placeholder(): the placeholder alone, e.g. for a CSS background.
 */
class ImageAttributesExtension extends AbstractExtension
{
    public function __construct(
        private readonly ImageAttributesResolverInterface $attributesResolver,
        private readonly ImageUrlGenerator $urlGenerator,
        private readonly BlurPlaceholderGenerator $blurGenerator,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('image_attributes', $this->imageAttributes(...)),
            new TwigFunction('image_placeholder', $this->imagePlaceholder(...)),
        ];
    }

    /**
     * Arguments as the <twig:Image> props; $sizes and $loading as the attributes of the same name.
     *
     * @param int|array<string, int>|null $quality
     */
    public function imageAttributes(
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

        // With the function's name in the message; the resolver runs the same checks again for its PHP callers.
        $this->urlGenerator->assertArguments($src, $width, $height, $fit, $quality, 'image_attributes()');

        return $this->attributesResolver->resolve($src, $width, $height, $fit, $quality, $watermark, $lossless, $autoDimensions, $blur, $sizes, $loading);
    }

    /**
     * The placeholder of a source whatever blur.enabled says, null for SVG and when there is none (missing source).
     * Prints as its data URI. Comes from the placeholder generator, not through the resolver: a decorator of
     * ImageAttributesResolverInterface does not see this call.
     */
    public function imagePlaceholder(string $src): ?Placeholder
    {
        $src = SourcePath::normalize($src);

        if (SourcePath::isSvg($src)) {
            return null;
        }

        $dataUri = $this->blurGenerator->generate($src);

        return '' !== $dataUri ? Placeholder::fromDataUri($dataUri) : null;
    }
}
