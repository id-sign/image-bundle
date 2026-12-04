<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Service;

use IdSign\ImageBundle\Cache\CachePathResolver;
use IdSign\ImageBundle\Service\BlurPlaceholderGenerator;
use IdSign\ImageBundle\Service\FormatNegotiator;
use IdSign\ImageBundle\Service\ImageAttributesResolver;
use IdSign\ImageBundle\Service\ImageMetadataReader;
use IdSign\ImageBundle\Service\ImageUrlGenerator;
use IdSign\ImageBundle\Service\QualityResolver;
use IdSign\ImageBundle\Service\SrcsetGenerator;
use IdSign\ImageBundle\Service\UrlSigner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImageAttributesResolverTest extends TestCase
{
    private const DATA_URI = 'data:image/jpeg;base64,/9j/4AAQ';

    private function resolver(bool $blurEnabled = false, ?BlurPlaceholderGenerator $blurGenerator = null): ImageAttributesResolver
    {
        $cachePathResolver = new CachePathResolver(new UrlSigner('test-secret'));
        $qualityResolver = new QualityResolver(80);
        $metadataReader = $this->createStub(ImageMetadataReader::class);
        $metadataReader->method('calculateHeight')->willReturn(75);

        return new ImageAttributesResolver(
            new SrcsetGenerator($cachePathResolver, [320, 640], '/_image'),
            $cachePathResolver,
            $blurGenerator ?? $this->createStub(BlurPlaceholderGenerator::class),
            $metadataReader,
            $qualityResolver,
            new ImageUrlGenerator($cachePathResolver, new FormatNegotiator(['avif', 'webp']), $qualityResolver, '/_image', 4096),
            ['avif', 'webp'],
            '/_image',
            $blurEnabled,
            false,
            null,
            false,
        );
    }

    /**
     * @return iterable<string, array{bool, ?bool}>
     */
    public static function blurOffProvider(): iterable
    {
        yield 'blur.enabled off, no argument' => [false, null];
        yield 'blur.enabled off, false' => [false, false];
        yield 'blur.enabled on, false' => [true, false];
    }

    /**
     * The placeholder reads blur.txt or decodes the source: never for an image that does not ask for one.
     */
    #[DataProvider('blurOffProvider')]
    public function testPlaceholderIsNotGeneratedWhenBlurIsOff(bool $blurEnabled, ?bool $blur): void
    {
        $generator = $this->createMock(BlurPlaceholderGenerator::class);
        $generator->expects($this->never())->method('generate');
        $resolver = $this->resolver($blurEnabled, $generator);

        $attributes = $resolver->resolve('test.jpg', 640, blur: $blur);

        self::assertNull($attributes->placeholder);
        self::assertSame(['decoding' => 'async'], $attributes->getImgAttributes());
    }

    /**
     * @return iterable<string, array{bool, ?bool}>
     */
    public static function blurOnProvider(): iterable
    {
        yield 'blur.enabled on, no argument' => [true, null];
        yield 'blur.enabled off, true' => [false, true];
    }

    #[DataProvider('blurOnProvider')]
    public function testPlaceholderComesFromTheGenerator(bool $blurEnabled, ?bool $blur): void
    {
        $generator = $this->createMock(BlurPlaceholderGenerator::class);
        $generator->expects($this->once())->method('generate')->with('test.jpg')->willReturn(self::DATA_URI);
        $resolver = $this->resolver($blurEnabled, $generator);

        $attributes = $resolver->resolve('test.jpg', 640, blur: $blur);

        self::assertSame(self::DATA_URI, $attributes->placeholder?->getDataUri());
    }

    public function testNoPlaceholderWhenTheGeneratorHasNone(): void
    {
        $generator = $this->createStub(BlurPlaceholderGenerator::class);
        $generator->method('generate')->willReturn('');
        $resolver = $this->resolver(false, $generator);

        self::assertNull($resolver->resolve('missing.jpg', 640, blur: true)->placeholder);
    }

    public function testRasterAttributes(): void
    {
        $attributes = $this->resolver()->resolve('/test.jpg', 640, autoDimensions: true, sizes: '50vw');

        self::assertSame('/_image/test.jpg/2b2e0dcb6a07ec17_640_auto_none_80.jpeg', $attributes->src);
        self::assertSame(640, $attributes->width);
        self::assertSame(75, $attributes->height);
        self::assertSame('50vw', $attributes->sizes);
        self::assertSame(['image/avif', 'image/webp'], array_column($attributes->sources, 'type'));
        self::assertSame(
            '/_image/test.jpg/f1db8df95c205e88_320_auto_none_80.avif 320w, /_image/test.jpg/2b2e0dcb6a07ec17_640_auto_none_80.avif 640w',
            $attributes->sources[0]['srcset'],
        );
    }

    public function testSizesDefaultsTo100vw(): void
    {
        self::assertSame('100vw', $this->resolver()->resolve('test.jpg', 640)->sizes);
    }

    public function testSvgHasNoSourcesSizesOrPlaceholder(): void
    {
        $generator = $this->createMock(BlurPlaceholderGenerator::class);
        $generator->expects($this->never())->method('generate');
        $resolver = $this->resolver(true, $generator);

        $attributes = $resolver->resolve('@default/icons/logo.svg', 120, 40, blur: true, sizes: '50vw');

        self::assertSame('/_image/icons/logo.svg', $attributes->src);
        self::assertSame(120, $attributes->width);
        self::assertSame(40, $attributes->height);
        self::assertSame([], $attributes->sources);
        self::assertNull($attributes->sizes);
        self::assertNull($attributes->placeholder);
    }

    public function testDirectCallersGetTheArgumentChecks(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ImageAttributesResolver::resolve() requires width > 0');

        $this->resolver()->resolve('test.jpg', 0);
    }

    public function testUnknownFitIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->resolver()->resolve('test.jpg', 640, 480, 'fill');
    }
}
