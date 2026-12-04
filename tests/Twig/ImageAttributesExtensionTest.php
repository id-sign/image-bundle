<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Twig;

use IdSign\ImageBundle\DependencyInjection\IdSignImageExtension;
use IdSign\ImageBundle\Service\ImageAttributes;
use IdSign\ImageBundle\Service\ImageAttributesResolverInterface;
use IdSign\ImageBundle\Service\Placeholder;
use IdSign\ImageBundle\Tests\Twig\Component\RendersImageComponent;
use IdSign\ImageBundle\Twig\Component\ImageComponent;
use IdSign\ImageBundle\Twig\ImageAttributesExtension;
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

    private function container(bool $decorated = false): ContainerBuilder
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

        $container->getDefinition(ImageComponent::class)->setPublic(true)->setShared(false);
        $container->getDefinition(ImageAttributesExtension::class)->setPublic(true);
        $container->compile();

        return $container;
    }

    private function twig(ContainerBuilder $container, string $template): string
    {
        $twig = new Environment(new ArrayLoader(['page' => $template]), ['strict_variables' => true]);
        $extension = $container->get(ImageAttributesExtension::class);
        self::assertInstanceOf(ImageAttributesExtension::class, $extension);
        $twig->addExtension($extension);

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

        self::assertSame(2, substr_count($html, 'sizes="42vw"'), 'every <source>');
        self::assertStringContainsString('style="background-image:url('.self::PNG.');', $html);
        self::assertStringContainsString(' data-blur-placeholder=""', $html);

        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('42vw', $data['sizes']);
        self::assertSame(self::PNG, $data['placeholder']);
        self::assertSame(['decoding' => 'async', 'data-blur-placeholder' => ''], $data['attributes']);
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
