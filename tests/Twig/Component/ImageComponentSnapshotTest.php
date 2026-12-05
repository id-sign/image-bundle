<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Twig\Component;

use IdSign\ImageBundle\Cache\CachePathResolver;
use IdSign\ImageBundle\Cache\LocalFilesystemCacheStorage;
use IdSign\ImageBundle\Service\FormatNegotiator;
use IdSign\ImageBundle\Service\ImageAttributesResolver;
use IdSign\ImageBundle\Service\ImageMetadataReader;
use IdSign\ImageBundle\Service\ImageUrlGenerator;
use IdSign\ImageBundle\Service\Placeholder;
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
 * The HTML of <twig:Image> pinned to what 0.5.0 rendered (tests/Twig/Component/snapshots/). A change of the output has
 * to update a snapshot on purpose — set UPDATE_SNAPSHOTS=1 to rewrite them, then review the diff.
 *
 * Rendered through RendersImageComponent; whitespace is collapsed before the comparison. The blur placeholder is a
 * fixed stub: the JPEG bytes differ between ImageMagick 6
 * and 7, BlurPlaceholderGeneratorTest covers them; the cache around the generator is the real one (a missing source
 * gets none).
 */
class ImageComponentSnapshotTest extends TestCase
{
    use RendersImageComponent;

    private const BLUR = 'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAEB';

    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir().'/id_sign_image_snapshot_'.uniqid();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->cacheDir)) {
            exec('rm -rf '.escapeshellarg($this->cacheDir));
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, 1?: array{blurEnabled?: bool, autoDimensions?: bool}}>
     */
    public static function componentProvider(): iterable
    {
        yield 'raster' => [['src' => 'test.jpg', 'width' => 800, 'alt' => '']];
        yield 'raster-attributes' => [['src' => '/test.jpg', 'width' => 1200, 'alt' => 'A "red" <box>', 'class' => 'hero', 'loading' => 'lazy', 'decoding' => 'sync', 'sizes' => '(min-width: 800px) 50vw, 100vw', 'data-id' => '7']];
        yield 'cover' => [['src' => 'test.jpg', 'width' => 640, 'height' => 320, 'fit' => 'cover', 'quality' => ['avif' => 50], 'watermark' => 'copyright', 'lossless' => true, 'alt' => '']];
        yield 'height-hint' => [['src' => 'test.jpg', 'width' => 640, 'height' => 300, 'alt' => '']];
        yield 'blur' => [['src' => 'test.jpg', 'width' => 640, 'blur' => true, 'alt' => '']];
        yield 'blur-style' => [['src' => 'test.jpg', 'width' => 640, 'blur' => true, 'style' => 'border:0', 'alt' => '']];
        yield 'blur-global' => [['src' => 'test.jpg', 'width' => 640, 'alt' => ''], ['blurEnabled' => true]];
        // :blur="false" switches blur.enabled off for one image; blur="false" is the string "false", i.e. true.
        yield 'blur-false-over-global' => [['src' => 'test.jpg', 'width' => 640, 'blur' => false, 'alt' => ''], ['blurEnabled' => true]];
        yield 'blur-string-false' => [['src' => 'test.jpg', 'width' => 640, 'blur' => 'false', 'alt' => ''], ['blurEnabled' => true]];
        // 0.5 also put sizes on <img> here (ComponentAttributes::without() resets what render() marked); harmless, an
        // <img> without srcset ignores sizes. UPGRADE lists it.
        yield 'blur-sizes' => [['src' => 'test.jpg', 'width' => 640, 'blur' => true, 'sizes' => '50vw', 'alt' => '']];
        // ux-twig-component unpacks the "attributes" key only after postMount(); a direct attribute wins.
        yield 'attributes-key' => [['src' => 'test.jpg', 'width' => 640, 'attributes' => ['sizes' => '50vw', 'loading' => 'lazy', 'class' => 'a'], 'class' => 'b', 'alt' => '']];
        // sizes, style and data-blur-placeholder come from the value object only, each printed once.
        yield 'blur-own-attributes' => [['src' => 'test.jpg', 'width' => 640, 'blur' => true, 'sizes' => '50vw', 'style' => 'border:0', 'data-blur-placeholder' => 'x', 'alt' => '']];
        yield 'own-placeholder-attribute' => [['src' => 'test.jpg', 'width' => 640, 'data-blur-placeholder' => 'x', 'style' => 'border:0', 'alt' => '']];
        yield 'blur-missing-source' => [['src' => 'missing.jpg', 'width' => 640, 'blur' => true, 'alt' => '']];
        yield 'scale-down' => [['src' => 'test.jpg', 'width' => 800, 'height' => 600, 'fit' => 'scale-down', 'alt' => '']];
        yield 'scale-down-larger-source' => [['src' => 'detailed.jpg', 'width' => 300, 'height' => 200, 'fit' => 'scale-down', 'alt' => '']];
        yield 'auto-dimensions' => [['src' => 'test.jpg', 'width' => 640, 'autoDimensions' => true, 'alt' => '']];
        yield 'auto-dimensions-global' => [['src' => 'rotated.jpg', 'width' => 300, 'alt' => ''], ['autoDimensions' => true]];
        yield 'auto-dimensions-missing-source' => [['src' => 'missing.jpg', 'width' => 640, 'autoDimensions' => true, 'alt' => '']];
        yield 'svg' => [['src' => 'logo.svg', 'width' => 120, 'alt' => 'Logo', 'blur' => true, 'autoDimensions' => true]];
        yield 'svg-attributes' => [['src' => 'logo.svg', 'width' => 120, 'height' => 40, 'alt' => 'Logo', 'class' => 'logo', 'sizes' => '50vw', 'style' => 'color:red']];
    }

    /**
     * @param array<string, mixed>                             $props
     * @param array{blurEnabled?: bool, autoDimensions?: bool} $config
     */
    #[DataProvider('componentProvider')]
    public function testOutputMatchesSnapshot(array $props, array $config = []): void
    {
        $html = self::normalizeHtml($this->render($props, $config));
        $file = __DIR__.'/snapshots/'.$this->dataName().'.html';

        if ('1' === getenv('UPDATE_SNAPSHOTS')) {
            if (!is_dir(\dirname($file))) {
                mkdir(\dirname($file), 0o775, true);
            }
            file_put_contents($file, $html."\n");
        }

        self::assertFileExists($file);
        self::assertSame(rtrim((string) file_get_contents($file), "\n"), $html);

        // An HTML parser keeps the first of two equal attributes: whether the user or a decorator won would depend on
        // the order in the template.
        preg_match_all('/<(?:img|source)\b[^>]*>/', $html, $tags);
        foreach ($tags[0] as $tag) {
            preg_match_all('/\s([a-z-]+)=/', $tag, $names);
            self::assertSame(array_unique($names[1]), $names[1], 'attribute printed twice in '.$tag);
        }
    }

    /**
     * @param array<string, mixed>                             $props
     * @param array{blurEnabled?: bool, autoDimensions?: bool} $config
     */
    private function render(array $props, array $config): string
    {
        return self::renderComponent($this->createComponent($config['blurEnabled'] ?? false, $config['autoDimensions'] ?? false), $props);
    }

    private function createComponent(bool $blurEnabled, bool $autoDimensions): ImageComponent
    {
        $resolver = new CachePathResolver(new UrlSigner('test-secret'));
        $qualityResolver = new QualityResolver(80, ['webp' => 75]);
        $generator = $this->createStub(PlaceholderGeneratorInterface::class);
        $generator->method('generate')->willReturn(Placeholder::fromDataUri(self::BLUR));
        $generator->method('getCacheKey')->willReturn('snapshot');
        $source = new LocalFilesystemSource(__DIR__.'/../../Fixtures');
        $storage = new LocalFilesystemCacheStorage($this->cacheDir, 3600, null, 0o770);

        return new ImageComponent(
            new ImageAttributesResolver(
                new SrcsetGenerator($resolver, [320, 640, 1080, 1920], '/_image'),
                $resolver,
                new PlaceholderCache($generator, $source, new SourceSizeValidator(0), $storage),
                new ImageMetadataReader($source, new SourceSizeValidator(0), $storage),
                $qualityResolver,
                new ImageUrlGenerator($resolver, new FormatNegotiator(['avif', 'webp']), $qualityResolver, '/_image', 4096),
                ['avif', 'webp'],
                '/_image',
                $blurEnabled,
                $autoDimensions,
                null,
                false,
            ),
            $qualityResolver,
            4096,
        );
    }
}
