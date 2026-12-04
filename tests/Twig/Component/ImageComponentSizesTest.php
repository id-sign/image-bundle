<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Twig\Component;

use IdSign\ImageBundle\Cache\CachePathResolver;
use IdSign\ImageBundle\Cache\LocalFilesystemCacheStorage;
use IdSign\ImageBundle\Service\FormatNegotiator;
use IdSign\ImageBundle\Service\ImageAttributesResolver;
use IdSign\ImageBundle\Service\ImageMetadataReader;
use IdSign\ImageBundle\Service\ImageUrlGenerator;
use IdSign\ImageBundle\Service\PlaceholderCache;
use IdSign\ImageBundle\Service\PlaceholderGeneratorInterface;
use IdSign\ImageBundle\Service\QualityResolver;
use IdSign\ImageBundle\Service\SourceSizeValidator;
use IdSign\ImageBundle\Service\SrcsetGenerator;
use IdSign\ImageBundle\Service\UrlSigner;
use IdSign\ImageBundle\Source\LocalFilesystemSource;
use IdSign\ImageBundle\Twig\Component\ImageComponent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * sizes on every <source> and on <img>, and when the default is "auto, 100vw": no sizes given, loading="lazy", and the
 * file's aspect ratio known — otherwise the UA rule for sizes="auto" (contain-intrinsic-size from width/height) would
 * squash or distort the image — and when the srcset offers more than one candidate. Fixtures: test.jpg 100×75,
 * detailed.jpg 512×512; device_sizes [80, 320, 640].
 */
class ImageComponentSizesTest extends TestCase
{
    use RendersImageComponent;

    private const AUTO = 'auto, 100vw';

    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir().'/id_sign_image_sizes_'.uniqid();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->cacheDir)) {
            exec('rm -rf '.escapeshellarg($this->cacheDir));
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function sizesProvider(): iterable
    {
        // the aspect ratio is known
        yield 'autoDimensions, lazy' => [['src' => 'test.jpg', 'width' => 640, 'autoDimensions' => true, 'loading' => 'lazy'], self::AUTO];
        yield 'loading compared case-insensitively' => [['src' => 'test.jpg', 'width' => 640, 'autoDimensions' => true, 'loading' => 'LAZY'], self::AUTO];
        yield 'cover with a height' => [['src' => 'test.jpg', 'width' => 640, 'height' => 200, 'fit' => 'cover', 'loading' => 'lazy'], self::AUTO];
        yield 'contain with a computed height' => [['src' => 'detailed.jpg', 'width' => 300, 'fit' => 'contain', 'autoDimensions' => true, 'loading' => 'lazy'], self::AUTO];
        yield 'scale-down, smaller source, given height' => [['src' => 'test.jpg', 'width' => 800, 'height' => 600, 'fit' => 'scale-down', 'loading' => 'lazy'], self::AUTO];
        yield 'scale-down, smaller source, no height' => [['src' => 'test.jpg', 'width' => 800, 'fit' => 'scale-down', 'loading' => 'lazy'], self::AUTO];
        yield 'scale-down, larger source, computed height' => [['src' => 'detailed.jpg', 'width' => 300, 'fit' => 'scale-down', 'autoDimensions' => true, 'loading' => 'lazy'], self::AUTO];
        yield 'loading inside the attributes key' => [['src' => 'test.jpg', 'width' => 640, 'autoDimensions' => true, 'attributes' => ['loading' => 'lazy']], self::AUTO];

        // not lazy
        yield 'no loading' => [['src' => 'test.jpg', 'width' => 640, 'autoDimensions' => true], '100vw'];
        yield 'eager' => [['src' => 'test.jpg', 'width' => 640, 'autoDimensions' => true, 'loading' => 'eager'], '100vw'];
        yield 'bare loading attribute (true, eager in HTML)' => [['src' => 'test.jpg', 'width' => 640, 'autoDimensions' => true, 'loading' => true], '100vw'];
        yield 'direct loading beats the attributes key' => [['src' => 'test.jpg', 'width' => 640, 'autoDimensions' => true, 'loading' => 'eager', 'attributes' => ['loading' => 'lazy']], '100vw'];
        yield 'attributes key as a ComponentAttributes object (a wrapper passing its own on)' => [['src' => 'test.jpg', 'width' => 640, 'autoDimensions' => true, 'attributes' => new \Symfony\UX\TwigComponent\ComponentAttributes(['loading' => 'lazy'], new \Twig\Runtime\EscaperRuntime())], self::AUTO];
        yield 'given sizes in a ComponentAttributes object' => [['src' => 'test.jpg', 'width' => 640, 'attributes' => new \Symfony\UX\TwigComponent\ComponentAttributes(['sizes' => '50vw'], new \Twig\Runtime\EscaperRuntime())], '50vw'];
        yield 'loading as a Stringable' => [['src' => 'test.jpg', 'width' => 640, 'autoDimensions' => true, 'loading' => new \Twig\Markup('lazy', 'UTF-8')], self::AUTO];
        yield 'lazy with spaces is not lazy' => [['src' => 'test.jpg', 'width' => 640, 'autoDimensions' => true, 'loading' => ' lazy'], '100vw'];

        // the aspect ratio is not known
        yield 'no height' => [['src' => 'test.jpg', 'width' => 640, 'loading' => 'lazy'], '100vw'];
        yield 'height without fit is a hint' => [['src' => 'test.jpg', 'width' => 640, 'height' => 300, 'loading' => 'lazy'], '100vw'];
        yield 'cover without a height' => [['src' => 'test.jpg', 'width' => 640, 'fit' => 'cover', 'loading' => 'lazy'], '100vw'];
        yield 'contain with a given height' => [['src' => 'test.jpg', 'width' => 640, 'height' => 300, 'fit' => 'contain', 'loading' => 'lazy'], '100vw'];
        yield 'scale-down, larger source, given height' => [['src' => 'detailed.jpg', 'width' => 300, 'height' => 200, 'fit' => 'scale-down', 'loading' => 'lazy'], '100vw'];
        yield 'autoDimensions, missing source' => [['src' => 'missing.jpg', 'width' => 640, 'autoDimensions' => true, 'loading' => 'lazy'], '100vw'];

        // a single candidate: nothing to pick, auto would only bring the UA rule
        yield 'width below the smallest breakpoint' => [['src' => 'test.jpg', 'width' => 60, 'autoDimensions' => true, 'loading' => 'lazy'], '100vw'];

        // given sizes always win
        yield 'given sizes, lazy, ratio known' => [['src' => 'test.jpg', 'width' => 640, 'autoDimensions' => true, 'loading' => 'lazy', 'sizes' => '50vw'], '50vw'];
        yield 'given auto' => [['src' => 'test.jpg', 'width' => 640, 'sizes' => 'auto, 50vw'], 'auto, 50vw'];
    }

    /**
     * @param array<string, mixed> $props
     */
    #[DataProvider('sizesProvider')]
    public function testSizesOnEverySourceAndOnImg(array $props, string $expected): void
    {
        $html = self::normalizeHtml(self::renderComponent($this->component(), $props));

        preg_match_all('/<(source|img)\b[^>]*\ssizes="([^"]*)"/', $html, $matches);
        self::assertSame(['source', 'source', 'img'], $matches[1], $html);
        self::assertSame([$expected, $expected, $expected], $matches[2]);
    }

    /**
     * formats: [] — no <source>, <img> without srcset: one candidate, so no auto.
     */
    public function testNoAutoWithoutSources(): void
    {
        $html = self::normalizeHtml(self::renderComponent($this->component([]), ['src' => 'test.jpg', 'width' => 640, 'autoDimensions' => true, 'loading' => 'lazy']));

        self::assertStringNotContainsString('<source', $html);
        self::assertMatchesRegularExpression('/<img\b[^>]*\ssizes="100vw"/', $html);
    }

    public function testSvgHasNoSizes(): void
    {
        $html = self::renderComponent($this->component(), ['src' => 'logo.svg', 'width' => 120, 'loading' => 'lazy', 'sizes' => '50vw', 'blur' => true]);

        self::assertStringNotContainsString('sizes=', $html);
        self::assertStringNotContainsString('background-image', $html);
    }

    /**
     * @param list<string> $formats
     */
    private function component(array $formats = ['avif', 'webp']): ImageComponent
    {
        $resolver = new CachePathResolver(new UrlSigner('test-secret'));
        $qualityResolver = new QualityResolver(80);
        $source = new LocalFilesystemSource(__DIR__.'/../../Fixtures');
        $storage = new LocalFilesystemCacheStorage($this->cacheDir, 3600, null, 0o770);

        return new ImageComponent(
            new ImageAttributesResolver(
                new SrcsetGenerator($resolver, [80, 320, 640], '/_image'), // 80: the scale-down and 300 px cases keep several candidates
                $resolver,
                new PlaceholderCache($this->createStub(PlaceholderGeneratorInterface::class), $source, new SourceSizeValidator(0), $storage),
                new ImageMetadataReader($source, new SourceSizeValidator(0), $storage),
                $qualityResolver,
                new ImageUrlGenerator($resolver, new FormatNegotiator($formats), $qualityResolver, '/_image', 4096),
                $formats,
                '/_image',
                false,
                false,
                null,
                false,
            ),
            $qualityResolver,
            4096,
        );
    }
}
