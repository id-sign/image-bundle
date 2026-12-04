<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Twig\Component;

use IdSign\ImageBundle\Cache\CachePathResolver;
use IdSign\ImageBundle\Service\FormatNegotiator;
use IdSign\ImageBundle\Service\ImageAttributes;
use IdSign\ImageBundle\Service\ImageAttributesResolverInterface;
use IdSign\ImageBundle\Service\QualityResolver;
use IdSign\ImageBundle\Source\SourcePath;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Symfony\UX\TwigComponent\Attribute\ExposeInTemplate;
use Symfony\UX\TwigComponent\Attribute\PostMount;
use Symfony\UX\TwigComponent\ComponentAttributes;

#[AsTwigComponent('Image', template: '@IdSignImage/components/Image.html.twig')]
class ImageComponent
{
    public string $src = '';
    public int $width = 0;
    public ?int $height = null;
    public ?string $fit = null;
    public bool $blur = false;

    /**
     * Output quality 1-100: an int for every format, or a map of format => quality for the formats it names
     * (the others keep format_quality / default_quality). Null = configuration.
     *
     * @var int|array<string, int>|null
     */
    public int|array|null $quality = null;

    /**
     * Auto-calculate height from source aspect ratio. Null = use global config.
     */
    public ?bool $autoDimensions = null;

    /**
     * Watermark profile name, false to disable, or null for global default.
     */
    public string|false|null $watermark = null;

    /**
     * Lossless encoding for the output (webp/avif only). Null = use global config.
     */
    public ?bool $lossless = null;

    private bool $svg = false;
    private ?ImageAttributes $image = null;

    public function __construct(
        private readonly ImageAttributesResolverInterface $attributesResolver,
        private readonly QualityResolver $qualityResolver,
        private readonly int $maxWidth,
        private readonly ?ImageUsageChecker $usageChecker = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data the attributes left after the props (ux-twig-component passes them in)
     */
    #[PostMount]
    public function postMount(array $data = []): void
    {
        $this->src = SourcePath::normalize($this->src);
        $this->svg = SourcePath::isSvg($this->src);

        if ($this->width <= 0) {
            throw new \InvalidArgumentException(\sprintf('The "width" prop is required and must be > 0 on <twig:Image src="%s" />. It is the intrinsic width of the generated image file in pixels — pick the largest size the image will ever render at. See docs for guidance.', $this->src));
        }

        if ($this->width > $this->maxWidth) {
            throw new \InvalidArgumentException(\sprintf('The "width" prop (%d) on <twig:Image src="%s" /> exceeds the configured id_sign_image.max_width (%d). Either lower the width or raise max_width in the bundle config.', $this->width, $this->src, $this->maxWidth));
        }

        $this->qualityResolver->assertValid($this->quality, $this->src);
        CachePathResolver::assertFit($this->fit, \sprintf('<twig:Image src="%s" />', $this->src));
        CachePathResolver::assertHeight($this->height, $this->maxWidth, \sprintf('<twig:Image src="%s" />', $this->src));

        $sizes = self::sizesAttribute($data, $this->src);
        $loading = self::stringAttribute($data, 'loading');

        $this->image = $this->attributesResolver->resolve(
            $this->src,
            $this->width,
            $this->height,
            $this->fit,
            $this->quality,
            $this->watermark,
            $this->lossless,
            $this->autoDimensions,
            // blur="false" never switched off blur.enabled; kept that way.
            $this->blur ?: null,
            $sizes,
            $loading,
        );

        // kernel.debug only (a no-op otherwise): warnings in the profiler about costly usage.
        $this->usageChecker?->check($this->src, $this->height, $this->fit, $sizes, $loading, self::stringAttribute($data, 'fetchpriority'), $this->image);

        // scale-down may have replaced the width with the source width; templates written for 0.5 read the prop.
        $this->width = $this->image->width;
    }

    public function isSvg(): bool
    {
        return $this->svg;
    }

    /**
     * Everything the template renders, from ImageAttributesResolverInterface.
     */
    #[ExposeInTemplate('image')]
    public function getImage(): ImageAttributes
    {
        return $this->image ?? throw new \LogicException('The Image component is not mounted yet.');
    }

    public function getResolvedHeight(): ?int
    {
        return $this->getImage()->height;
    }

    public function getFallbackFormat(): string
    {
        return FormatNegotiator::getFallbackFormat(pathinfo($this->src, \PATHINFO_EXTENSION));
    }

    /**
     * @return list<array{type: string, srcset: string}>
     */
    public function getSources(): array
    {
        return $this->getImage()->sources;
    }

    public function getFallbackSrc(): string
    {
        return $this->svg ? '' : $this->getImage()->src;
    }

    public function getSvgSrc(): string
    {
        return $this->svg ? $this->getImage()->src : '';
    }

    /**
     * An attribute as ux-twig-component will render it: given directly, or inside the "attributes" key, which the
     * factory unpacks only after postMount() (a direct one wins).
     *
     * @param array<string, mixed> $data
     */
    private static function attribute(array $data, string $name): mixed
    {
        if (\array_key_exists($name, $data)) {
            return $data[$name];
        }

        // An array, or a ComponentAttributes object that a wrapper component passes on (attributes: attributes) — the
        // factory spreads any iterable.
        $attributes = $data['attributes'] ?? null;
        if ($attributes instanceof ComponentAttributes) {
            $attributes = $attributes->all();
        } elseif ($attributes instanceof \Traversable) {
            $attributes = iterator_to_array($attributes);
        }

        return \is_array($attributes) ? $attributes[$name] ?? null : null;
    }

    /**
     * A bare attribute (true) or another non-string value counts as not given; a Stringable is printed as a string by
     * ux-twig-component, so it counts as that string.
     *
     * @param array<string, mixed> $data
     */
    private static function stringAttribute(array $data, string $name): ?string
    {
        $value = self::attribute($data, $name);

        return \is_string($value) || $value instanceof \Stringable ? (string) $value : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function sizesAttribute(array $data, string $src): ?string
    {
        $sizes = self::attribute($data, 'sizes');

        if ($sizes instanceof \Stringable) {
            return (string) $sizes;
        }

        // 0.5 threw here too (ComponentAttributes::render() takes strings only); falling back to 100vw would hide it.
        if (null !== $sizes && !\is_string($sizes)) {
            throw new \InvalidArgumentException(\sprintf('The "sizes" attribute on <twig:Image src="%s" /> must be a string, %s given.', $src, get_debug_type($sizes)));
        }

        return $sizes;
    }
}
