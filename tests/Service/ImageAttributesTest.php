<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Service;

use IdSign\ImageBundle\Service\ImageAttributes;
use IdSign\ImageBundle\Service\Placeholder;
use PHPUnit\Framework\TestCase;

class ImageAttributesTest extends TestCase
{
    private const DATA_URI = 'data:image/jpeg;base64,/9j/4AAQ';

    private static function attributes(?Placeholder $placeholder = null): ImageAttributes
    {
        return new ImageAttributes(
            '/_image/a.jpg/0123456789abcdef_640_auto_none_80.jpeg',
            640,
            480,
            '100vw',
            [['type' => 'image/webp', 'srcset' => '/_image/a.jpg/fedcba9876543210_640_auto_none_80.webp 640w']],
            $placeholder,
        );
    }

    public function testJsonCarriesThePlaceholderAndItsAttribute(): void
    {
        $json = json_encode(self::attributes(Placeholder::fromDataUri(self::DATA_URI)), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);

        self::assertSame(
            '{"src":"/_image/a.jpg/0123456789abcdef_640_auto_none_80.jpeg","width":640,"height":480,"sizes":"100vw",'
            .'"sources":[{"type":"image/webp","srcset":"/_image/a.jpg/fedcba9876543210_640_auto_none_80.webp 640w"}],'
            .'"placeholder":"'.self::DATA_URI.'","placeholderStyle":{"background-image":"url(\\"'.self::DATA_URI.'\\")",'
            .'"background-size":"cover","background-position":"center","background-repeat":"no-repeat",'
            .'"background-clip":"content-box","background-origin":"content-box"},"attributes":{"data-blur-placeholder":""}}',
            $json,
        );
    }

    public function testJsonWithoutPlaceholderHasNoPlaceholderAttribute(): void
    {
        $data = json_decode(json_encode(self::attributes(), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);

        self::assertIsArray($data);
        self::assertNull($data['placeholder']);
        self::assertSame([], $data['attributes']);
        // An object, not a list: client code iterates it with Object.entries().
        self::assertStringContainsString('"attributes":{}', json_encode(self::attributes(), \JSON_THROW_ON_ERROR));
    }

    public function testPlaceholderAttributeFollowsThePlaceholder(): void
    {
        $without = self::attributes();
        $with = $without->withPlaceholder(Placeholder::fromDataUri(self::DATA_URI));

        self::assertFalse($without->hasPlaceholder());
        self::assertSame([], $without->getImgAttributes());
        self::assertTrue($with->hasPlaceholder());
        self::assertSame([ImageAttributes::PLACEHOLDER_ATTRIBUTE => ''], $with->getImgAttributes());
        self::assertSame([], $with->withPlaceholder(null)->getImgAttributes());
    }

    /**
     * The template renders these from their own fields: set through withAttribute() they would appear twice in the
     * component (the browser keeps the first) but once in JSON.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['style'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['SRC'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['sizes'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['srcset'])]
    public function testWithAttributeRefusesNamesTheComponentRendersItself(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be set through withAttribute()');

        self::attributes()->withAttribute($name, 'x');
    }

    /**
     * The template prints no onload since the placeholder needs no script, so a decorator may add one.
     */
    public function testWithAttributeAllowsAnAttributeTheTemplateDoesNotPrint(): void
    {
        self::assertSame('x()', self::attributes()->withAttribute('onload', 'x()')->getImgAttributes()['onload']);
    }

    public function testWithersReturnACopy(): void
    {
        $original = self::attributes();
        $changed = $original->withSizes('auto, 100vw')->withAttribute('data-id', '7');

        self::assertSame('100vw', $original->sizes);
        self::assertSame([], $original->attributes);
        self::assertSame('auto, 100vw', $changed->sizes);
        self::assertSame(['data-id' => '7'], $changed->getImgAttributes());
        self::assertSame($original->sources, $changed->sources);
        self::assertSame(480, $changed->height);
    }

    /**
     * A decorator that drops a format with array_filter() leaves a gap in the keys: re-indexed, so the JSON keeps
     * "sources" an array and sources[0] is the first <source>.
     */
    public function testFilteredSourcesAreReindexed(): void
    {
        $all = [
            ['type' => 'image/avif', 'srcset' => '/a.avif 640w'],
            ['type' => 'image/webp', 'srcset' => '/a.webp 640w'],
        ];
        $image = new ImageAttributes('/a.jpeg', 640, 480, '100vw', array_filter($all, static fn (array $s): bool => 'image/avif' !== $s['type']));

        self::assertSame([['type' => 'image/webp', 'srcset' => '/a.webp 640w']], $image->sources);
        self::assertStringContainsString('"sources":[{"type":"image/webp"', json_encode($image, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
    }
}
