<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Twig\Component;

use IdSign\ImageBundle\Cache\CachePathResolver;
use IdSign\ImageBundle\Cache\LocalFilesystemCacheStorage;
use IdSign\ImageBundle\Service\BlurPlaceholderGenerator;
use IdSign\ImageBundle\Service\ImageMetadataReader;
use IdSign\ImageBundle\Service\QualityResolver;
use IdSign\ImageBundle\Service\SourceSizeValidator;
use IdSign\ImageBundle\Service\SrcsetGenerator;
use IdSign\ImageBundle\Service\UrlSigner;
use IdSign\ImageBundle\Source\LocalFilesystemSource;
use IdSign\ImageBundle\Twig\Component\ImageComponent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\UX\TwigComponent\Attribute\ExposeInTemplate;
use Symfony\UX\TwigComponent\ComponentAttributes;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Runtime\EscaperRuntime;

/**
 * The HTML of <twig:Image> pinned to what 0.5.0 rendered (tests/Twig/Component/snapshots/). A change of the output has
 * to update a snapshot on purpose — set UPDATE_SNAPSHOTS=1 to rewrite them, then review the diff.
 *
 * Renders the bundle template the way ux-twig-component's ComponentRenderer does — props written through the
 * PropertyAccessor, the rest as attributes, postMount(), public properties and #[ExposeInTemplate] methods as
 * variables, the component as "this" — without TwigBundle, which the bundle does not depend on. Whitespace is
 * collapsed before the comparison. The blur placeholder is a fixed stub: the JPEG bytes differ between ImageMagick 6
 * and 7, BlurPlaceholderGeneratorTest covers them.
 */
class ImageComponentSnapshotTest extends TestCase
{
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
        $html = self::normalize($this->render($props, $config));
        $file = __DIR__.'/snapshots/'.$this->dataName().'.html';

        if ('1' === getenv('UPDATE_SNAPSHOTS')) {
            if (!is_dir(\dirname($file))) {
                mkdir(\dirname($file), 0o775, true);
            }
            file_put_contents($file, $html."\n");
        }

        self::assertFileExists($file);
        self::assertSame(rtrim((string) file_get_contents($file), "\n"), $html);
    }

    /**
     * @param array<string, mixed>                             $props
     * @param array{blurEnabled?: bool, autoDimensions?: bool} $config
     */
    private function render(array $props, array $config): string
    {
        $component = $this->createComponent($config['blurEnabled'] ?? false, $config['autoDimensions'] ?? false);

        $accessor = PropertyAccess::createPropertyAccessor();
        $attributes = [];
        foreach ($props as $name => $value) {
            if (property_exists($component, $name) && (new \ReflectionProperty($component, $name))->isPublic()) {
                $accessor->setValue($component, $name, $value);
            } else {
                $attributes[$name] = $value;
            }
        }
        $component->postMount();

        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../../../templates', 'IdSignImage');
        $twig = new Environment($loader, ['strict_variables' => true]);
        // As TwigComponentExtension does: the attributes object prints its own escaped HTML.
        $twig->getRuntime(EscaperRuntime::class)->addSafeClass(ComponentAttributes::class, ['html']);

        return $twig->render('@IdSignImage/components/Image.html.twig', [
            ...self::exposedVariables($component),
            'attributes' => new ComponentAttributes($attributes, $twig->getRuntime(EscaperRuntime::class)),
            'this' => $component,
        ]);
    }

    private function createComponent(bool $blurEnabled, bool $autoDimensions): ImageComponent
    {
        $resolver = new CachePathResolver(new UrlSigner('test-secret'));
        $blur = $this->createStub(BlurPlaceholderGenerator::class);
        $blur->method('generate')->willReturnCallback(static fn (string $src): string => 'missing.jpg' === $src ? '' : self::BLUR);

        return new ImageComponent(
            new SrcsetGenerator($resolver, [320, 640, 1080, 1920], '/_image'),
            $resolver,
            $blur,
            new ImageMetadataReader(
                new LocalFilesystemSource(__DIR__.'/../../Fixtures'),
                new SourceSizeValidator(0),
                new LocalFilesystemCacheStorage($this->cacheDir, 3600, null, 0o770),
            ),
            new QualityResolver(80, ['webp' => 75]),
            ['avif', 'webp'],
            '/_image',
            $blurEnabled,
            $autoDimensions,
            null,
            4096,
            false,
        );
    }

    /**
     * Public properties and #[ExposeInTemplate] methods, as ux-twig-component's ComponentProperties collects them.
     *
     * @return array<string, mixed>
     */
    private static function exposedVariables(object $component): array
    {
        $class = new \ReflectionClass($component);
        $variables = [];

        foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $variables[$property->getName()] = $property->getValue($component);
        }

        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(ExposeInTemplate::class) as $attribute) {
                $name = $attribute->newInstance()->name ?? lcfirst((string) preg_replace('/^(get|is|has)/', '', $method->getName()));
                $variables[$name] = $method->invoke($component);
            }
        }

        return $variables;
    }

    private static function normalize(string $html): string
    {
        $html = trim((string) preg_replace('/\s+/', ' ', $html));

        return (string) preg_replace(['/\s+(\/?>)/', '/>\s+</'], ['$1', '><'], $html);
    }
}
