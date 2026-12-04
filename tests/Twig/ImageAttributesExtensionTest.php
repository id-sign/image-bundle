<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Twig;

use IdSign\ImageBundle\DependencyInjection\IdSignImageExtension;
use IdSign\ImageBundle\Service\ImageAttributes;
use IdSign\ImageBundle\Service\ImageAttributesResolverInterface;
use IdSign\ImageBundle\Service\Placeholder;
use IdSign\ImageBundle\Service\PlaceholderGeneratorInterface;
use IdSign\ImageBundle\Tests\Twig\Component\RendersImageComponent;
use IdSign\ImageBundle\Twig\Component\ImageComponent;
use IdSign\ImageBundle\Twig\ImageAttributesExtension;
use IdSign\ImageBundle\Twig\ImageAttributesRuntime;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Wired by the bundle's services.yaml, like an application gets it.
 */
class ImageAttributesExtensionTest extends TestCase
{
    use RendersImageComponent;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAE=';

    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir().'/id_sign_image_attributes_'.uniqid();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->cacheDir)) {
            exec('rm -rf '.escapeshellarg($this->cacheDir));
        }
    }

    private function container(bool $decorated = false, bool $generatorDecorated = false): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', \dirname(__DIR__, 2));
        $container->setParameter('kernel.secret', 'test-secret');
        $container->register(RequestStack::class);

        (new IdSignImageExtension())->load([[
            'sources' => ['default' => \dirname(__DIR__).'/Fixtures'],
            'cache' => ['path' => $this->cacheDir],
        ]], $container);

        if ($decorated) {
            $container->register('app.image_attributes', SizesAndPlaceholderDecorator::class)
                ->setDecoratedService(ImageAttributesResolverInterface::class)
                ->setArguments([new Reference('.inner')]);
        }

        if ($generatorDecorated) {
            $container->register('app.placeholders', FlatPlaceholderGenerator::class)
                ->setDecoratedService(PlaceholderGeneratorInterface::class);
        }

        $container->getDefinition(ImageComponent::class)->setPublic(true)->setShared(false);
        $container->getDefinition(ImageAttributesExtension::class)->setPublic(true);
        $container->getDefinition(ImageAttributesRuntime::class)->setPublic(true);
        $container->compile();

        return $container;
    }

    private function twig(ContainerBuilder $container, string $template): string
    {
        $twig = new Environment(new ArrayLoader(['page' => $template]), ['strict_variables' => true]);
        $extension = $container->get(ImageAttributesExtension::class);
        self::assertInstanceOf(ImageAttributesExtension::class, $extension);
        $twig->addExtension($extension);
        // As TwigBundle's runtime loader does for services tagged twig.runtime.
        $twig->addRuntimeLoader(new \Twig\RuntimeLoader\FactoryRuntimeLoader([ImageAttributesRuntime::class => static fn () => $container->get(ImageAttributesRuntime::class)]));

        return $twig->render('page');
    }

    private function component(ContainerBuilder $container): ImageComponent
    {
        $component = $container->get(ImageComponent::class);
        self::assertInstanceOf(ImageComponent::class, $component);

        return $component;
    }

    public function testImageAttributesMatchTheComponent(): void
    {
        $container = $this->container();

        $json = $this->twig($container, "{{ image_attributes('test.jpg', 640, sizes: '50vw')|json_encode|raw }}");
        $html = self::renderComponent($this->component($container), ['src' => 'test.jpg', 'width' => 640, 'sizes' => '50vw']);

        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame(640, $data['width']);
        self::assertSame('50vw', $data['sizes']);
        self::assertNull($data['placeholder']);
        self::assertIsString($data['src']);
        self::assertIsArray($data['sources']);
        self::assertStringContainsString('src="'.$data['src'].'"', $html);
        foreach ($data['sources'] as $source) {
            self::assertIsArray($source);
            self::assertIsString($source['srcset']);
            self::assertStringContainsString('srcset="'.$source['srcset'].'" sizes="50vw"', self::normalizeHtml($html));
        }
    }

    /**
     * The template renders from the resolver's result only, so one decorator changes the component and JSON alike.
     */
    public function testDecoratorChangesComponentAndJsonAlike(): void
    {
        $container = $this->container(decorated: true);

        $html = self::normalizeHtml(self::renderComponent($this->component($container), ['src' => 'test.jpg', 'width' => 640, 'alt' => '']));
        $json = $this->twig($container, "{{ image_attributes('test.jpg', 640)|json_encode|raw }}");

        self::assertSame(3, substr_count($html, 'sizes="42vw"'), 'every <source> and <img>');
        self::assertStringContainsString('style="background-image:url(&quot;'.self::PNG.'&quot;);', $html);
        self::assertStringContainsString(' data-blur-placeholder=""', $html);

        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('42vw', $data['sizes']);
        self::assertSame(self::PNG, $data['placeholder']);
        self::assertSame(['decoding' => 'async', 'data-blur-placeholder' => ''], $data['attributes']);
    }

    /**
     * A generator registered over the interface alias changes the placeholder of the component, image_attributes()
     * and image_placeholder() alike; the bundle still builds the data URI and caches under the generator's key.
     */
    public function testCustomGeneratorChangesThePlaceholderEverywhere(): void
    {
        $container = $this->container(generatorDecorated: true);

        $html = self::normalizeHtml(self::renderComponent($this->component($container), ['src' => 'test.jpg', 'width' => 640, 'blur' => true, 'alt' => '']));
        $output = $this->twig($container, "{{ image_attributes('test.jpg', 640, blur: true).placeholder }}|{{ image_placeholder('test.jpg') }}");

        self::assertStringContainsString('url(&quot;'.FlatPlaceholderGenerator::GIF.'&quot;)', $html);
        self::assertSame(FlatPlaceholderGenerator::GIF.'|'.FlatPlaceholderGenerator::GIF, $output);
        self::assertFileExists($this->cacheDir.'/test.jpg/placeholder-flat-1.txt');
    }

    public function testImageAttributesChecksArgumentsWithItsOwnName(): void
    {
        $this->expectException(\Twig\Error\RuntimeError::class);
        $this->expectExceptionMessage('image_attributes() requires width > 0');

        $this->twig($this->container(), "{{ image_attributes('test.jpg', 0).src }}");
    }

    public function testImagePlaceholderIgnoresBlurEnabledAndPrintsTheDataUri(): void
    {
        $output = $this->twig($this->container(), "{{ image_placeholder('test.jpg') }}|{{ image_placeholder('logo.svg') is null ? 'none' }}|{{ image_placeholder('missing.jpg') is null ? 'none' }}");

        [$placeholder, $svg, $missing] = explode('|', $output);
        self::assertStringStartsWith('data:image/jpeg;base64,', $placeholder);
        self::assertSame('none', $svg);
        self::assertSame('none', $missing);
    }
}

/**
 * A one-colour placeholder as an application could write it.
 */
final class FlatPlaceholderGenerator implements PlaceholderGeneratorInterface
{
    public const GIF = 'data:image/gif;base64,R0lGODlhAQABAIAAAP///wAAACwAAAAAAQABAAACAkQBADs=';

    public function generate(string $src): ?Placeholder
    {
        return Placeholder::fromBinary('image/gif', (string) base64_decode(substr(self::GIF, 22), true));
    }

    public function getCacheKey(): string
    {
        return 'flat-1';
    }
}

/**
 * A decorator as an application would write it: one rule for sizes, a fixed placeholder.
 */
final class SizesAndPlaceholderDecorator implements ImageAttributesResolverInterface
{
    public function __construct(private readonly ImageAttributesResolverInterface $inner)
    {
    }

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
    ): ImageAttributes {
        return $this->inner->resolve($src, $width, $height, $fit, $quality, $watermark, $lossless, $autoDimensions, $blur, $sizes, $loading)
            ->withSizes('42vw')
            ->withPlaceholder(Placeholder::fromDataUri('data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAE='));
    }
}
