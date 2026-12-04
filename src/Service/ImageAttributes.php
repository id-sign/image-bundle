<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Service;

/**
 * Everything <twig:Image> renders for one image, also for code outside Twig (JSON for Alpine or other client code,
 * CSS backgrounds). Returned by ImageAttributesResolverInterface; the component template renders from nothing else,
 * so a decorator of the resolver changes the component and JSON alike.
 *
 * For an SVG source: src is the passthrough URL, sources is empty, sizes and placeholder are null.
 */
final class ImageAttributes implements \JsonSerializable
{
    /**
     * Set on <img> when the image has a placeholder: a hook for the application's script, which must not rely on the
     * inline style or a class. Client code that inserts the image from JSON sets it together with the background.
     */
    public const PLACEHOLDER_ATTRIBUTE = 'data-blur-placeholder';

    private const RENDERED_ATTRIBUTES = ['src', 'width', 'height', 'sizes', 'srcset', 'style'];

    /**
     * The background under the image, besides background-image. content-box: the default border-box would draw the
     * placeholder under padding and border too.
     */
    private const PLACEHOLDER_STYLE = [
        'background-size' => 'cover',
        'background-position' => 'center',
        'background-repeat' => 'no-repeat',
        'background-clip' => 'content-box',
        'background-origin' => 'content-box',
    ];

    /**
     * @param string                                    $src        URL of the <img> (the fallback format, or the SVG)
     * @param int                                       $width      <img width>, the intrinsic width of the largest candidate
     * @param int|null                                  $height     <img height>; null when unknown
     * @param string|null                               $sizes      sizes of every <source>; null for SVG
     * @param list<array{type: string, srcset: string}> $sources    one <source> per configured format, in priority order
     * @param array<string, string>                     $attributes further <img> attributes: decoding="async" from the
     *                                                              resolver, others from a decorator; attributes given
     *                                                              on <twig:Image> override them, except class,
     *                                                              data-controller and data-action, which
     *                                                              ux-twig-component joins (both values). Not src,
     *                                                              width, height, sizes, srcset or style: the template
     *                                                              prints those from their own fields, a second copy
     *                                                              is ignored by the browser (not checked here — see
     *                                                              withAttribute())
     */
    public function __construct(
        public readonly string $src,
        public readonly int $width,
        public readonly ?int $height,
        public readonly ?string $sizes,
        public readonly array $sources,
        public readonly ?Placeholder $placeholder = null,
        public readonly array $attributes = [],
    ) {
    }

    public function hasPlaceholder(): bool
    {
        return null !== $this->placeholder;
    }

    /**
     * The attributes for <img> beyond src, width, height, sizes and style: $attributes, then PLACEHOLDER_ATTRIBUTE
     * when there is a placeholder.
     *
     * @return array<string, string>
     */
    public function getImgAttributes(): array
    {
        return null !== $this->placeholder ? [...$this->attributes, self::PLACEHOLDER_ATTRIBUTE => ''] : $this->attributes;
    }

    /**
     * The CSS of the placeholder as property => value, background-image first; empty without a placeholder. Client
     * code sets each with el.style.setProperty() — one value per property, nothing in it can add a declaration.
     *
     * @return array<string, string>
     */
    public function getPlaceholderStyle(): array
    {
        if (null === $this->placeholder) {
            return [];
        }

        // The data URI is [A-Za-z0-9+/=] after a type from a fixed list (Placeholder): it cannot leave url("…").
        return ['background-image' => 'url("'.$this->placeholder->getDataUri().'")', ...self::PLACEHOLDER_STYLE];
    }

    /**
     * getPlaceholderStyle() as declarations for a style attribute, each ending with ";"; empty without a placeholder.
     */
    public function getPlaceholderCss(): string
    {
        $css = '';
        foreach ($this->getPlaceholderStyle() as $property => $value) {
            $css .= $property.':'.$value.';';
        }

        return $css;
    }

    public function withSizes(?string $sizes): self
    {
        return new self($this->src, $this->width, $this->height, $sizes, $this->sources, $this->placeholder, $this->attributes);
    }

    /**
     * PLACEHOLDER_ATTRIBUTE follows the placeholder — set it or remove it here, never separately. The component draws
     * no placeholder for an SVG source (no <picture>, no background); on an SVG result it reaches JSON only.
     */
    public function withPlaceholder(?Placeholder $placeholder): self
    {
        return new self($this->src, $this->width, $this->height, $this->sizes, $this->sources, $placeholder, $this->attributes);
    }

    /**
     * Names the component renders itself — src, width, height, sizes, srcset, style — are refused: the template
     * would print them twice (the browser keeps the first) while JSON clients would apply them, so the two outputs
     * would differ. Use the constructor arguments or withSizes() / withPlaceholder() for those.
     *
     * @throws \InvalidArgumentException for a name the component renders itself
     */
    public function withAttribute(string $name, string $value): self
    {
        if (\in_array(strtolower($name), self::RENDERED_ATTRIBUTES, true)) {
            throw new \InvalidArgumentException(\sprintf('The <img> attribute "%s" is rendered from its own field of ImageAttributes and cannot be set through withAttribute().', $name));
        }

        return new self($this->src, $this->width, $this->height, $this->sizes, $this->sources, $this->placeholder, [...$this->attributes, $name => $value]);
    }

    /**
     * placeholder is the data URI, placeholderStyle the CSS to set on <img> with el.style.setProperty() (never by
     * concatenating style text); attributes includes PLACEHOLDER_ATTRIBUTE when there is one.
     *
     * @return array{src: string, width: int, height: int|null, sizes: string|null, sources: list<array{type: string, srcset: string}>, placeholder: string|null, placeholderStyle: object, attributes: object}
     */
    public function jsonSerialize(): array
    {
        return [
            'src' => $this->src,
            'width' => $this->width,
            'height' => $this->height,
            'sizes' => $this->sizes,
            'sources' => $this->sources,
            'placeholder' => $this->placeholder?->getDataUri(),
            'placeholderStyle' => (object) $this->getPlaceholderStyle(),
            'attributes' => (object) $this->getImgAttributes(),
        ];
    }
}
