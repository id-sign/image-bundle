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
use IdSign\ImageBundle\Twig\Component\ImageUsageChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * The development warnings, through the component as ux-twig-component renders it. Fixtures: test.jpg 100×75 (a height
 * of 480 at width 640), detailed.jpg 512×512. device_sizes [320, 640].
 */
class ImageUsageCheckerTest extends TestCase
{
    use RendersImageComponent;

    private string $cacheDir;

    /** @var list<array{mixed, string, array<mixed>}> */
    private array $records = [];

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir().'/id_sign_image_usage_'.uniqid();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->cacheDir)) {
            exec('rm -rf '.escapeshellarg($this->cacheDir));
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function usageProvider(): iterable
    {
        // lazy + fetchpriority="high"
        yield 'lazy and high' => [['src' => 'test.jpg', 'width' => 640, 'sizes' => '50vw', 'loading' => 'lazy', 'fetchpriority' => 'high'], ['loading="lazy" and fetchpriority="high"']];
        yield 'lazy and high, other case, in the attributes key' => [['src' => 'test.jpg', 'width' => 640, 'sizes' => '50vw', 'attributes' => ['loading' => 'LAZY', 'fetchpriority' => 'High']], ['loading="lazy" and fetchpriority="high"']];
        yield 'eager and high' => [['src' => 'test.jpg', 'width' => 640, 'sizes' => '50vw', 'fetchpriority' => 'high'], []];
        yield 'lazy and auto priority' => [['src' => 'test.jpg', 'width' => 640, 'sizes' => '50vw', 'loading' => 'lazy', 'fetchpriority' => 'auto'], []];

        // a height the file does not get
        yield 'height hint, other ratio' => [['src' => 'test.jpg', 'width' => 640, 'height' => 300, 'sizes' => '50vw'], ['renders width="640" height="300", but the source ratio gives height 480']];
        yield 'height hint, source ratio' => [['src' => 'test.jpg', 'width' => 640, 'height' => 480, 'sizes' => '50vw'], []];
        yield 'height hint, 1 px off (rounding)' => [['src' => 'test.jpg', 'width' => 640, 'height' => 481, 'sizes' => '50vw'], []];
        yield 'contain with a given height, other ratio' => [['src' => 'test.jpg', 'width' => 640, 'height' => 300, 'fit' => 'contain', 'sizes' => '50vw'], ['height="300", but the source ratio gives height 480']];
        yield 'cover crops to the box' => [['src' => 'test.jpg', 'width' => 640, 'height' => 300, 'fit' => 'cover', 'sizes' => '50vw'], []];
        yield 'scale-down replaced by the source size' => [['src' => 'test.jpg', 'width' => 800, 'height' => 300, 'fit' => 'scale-down', 'sizes' => '50vw'], []];
        yield 'scale-down, larger source, other ratio' => [['src' => 'detailed.jpg', 'width' => 300, 'height' => 200, 'fit' => 'scale-down', 'sizes' => '50vw'], ['renders width="300" height="200", but the source ratio gives height 300']];
        yield 'height hint, missing source' => [['src' => 'missing.jpg', 'width' => 640, 'height' => 300, 'sizes' => '50vw'], []];

        // no sizes
        yield 'no sizes, several candidates' => [['src' => 'test.jpg', 'width' => 640], ['has no sizes']];
        yield 'no sizes, lazy with a known ratio gets auto' => [['src' => 'test.jpg', 'width' => 640, 'autoDimensions' => true, 'loading' => 'lazy'], []];
        yield 'no sizes, lazy without a known ratio' => [['src' => 'test.jpg', 'width' => 640, 'loading' => 'lazy'], ['has no sizes']];
        yield 'no sizes, a single candidate' => [['src' => 'test.jpg', 'width' => 160], []];
        yield 'sizes given' => [['src' => 'test.jpg', 'width' => 640, 'sizes' => '100vw'], []];

        // SVG: no srcset, no metadata
        yield 'SVG' => [['src' => 'logo.svg', 'width' => 120, 'height' => 999, 'loading' => 'lazy', 'fetchpriority' => 'high'], []];
    }

    /**
     * @param array<string, mixed> $props
     * @param list<string>         $expected a fragment of each expected warning, in order
     */
    #[DataProvider('usageProvider')]
    public function testWarnings(array $props, array $expected): void
    {
        self::renderComponent($this->component(true), $props);

        self::assertCount(\count($expected), $this->records, implode("\n", array_column($this->records, 1)));
        foreach ($expected as $i => $fragment) {
            self::assertSame('warning', $this->records[$i][0]);
            self::assertStringContainsString($fragment, self::interpolate($this->records[$i][1], $this->records[$i][2]));
        }
    }

    /**
     * Production (no kernel.debug): nothing is checked, and the height check reads no metadata.
     */
    public function testDisabledOutsideDebug(): void
    {
        self::renderComponent($this->component(false), ['src' => 'test.jpg', 'width' => 640, 'height' => 300, 'loading' => 'lazy', 'fetchpriority' => 'high']);

        self::assertSame([], $this->records);
        self::assertDirectoryDoesNotExist($this->cacheDir.'/test.jpg');
    }

    /**
     * The message as a PSR-3 logger shows it: {key} replaced from the context.
     *
     * @param array<mixed> $context
     */
    private static function interpolate(string $message, array $context): string
    {
        $replacements = [];
        foreach ($context as $key => $value) {
            if (\is_scalar($value)) {
                $replacements['{'.$key.'}'] = (string) $value;
            }
        }

        return strtr($message, $replacements);
    }

    private function component(bool $enabled): ImageComponent
    {
        $records = &$this->records;
        $logger = new class($records) extends AbstractLogger {
            /**
             * @param list<array{mixed, string, array<mixed>}> $records
             */
            public function __construct(private array &$records)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };

        $resolver = new CachePathResolver(new UrlSigner('test-secret'));
        $qualityResolver = new QualityResolver(80);
        $source = new LocalFilesystemSource(__DIR__.'/../../Fixtures');
        $storage = new LocalFilesystemCacheStorage($this->cacheDir, 3600, null, 0o770);
        $metadataReader = new ImageMetadataReader($source, new SourceSizeValidator(0), $storage);

        return new ImageComponent(
            new ImageAttributesResolver(
                new SrcsetGenerator($resolver, [320, 640], '/_image'),
                $resolver,
                new PlaceholderCache($this->createStub(PlaceholderGeneratorInterface::class), $source, new SourceSizeValidator(0), $storage),
                $metadataReader,
                $qualityResolver,
                new ImageUrlGenerator($resolver, new FormatNegotiator(['avif', 'webp']), $qualityResolver, '/_image', 4096),
                ['avif', 'webp'],
                '/_image',
                false,
                false,
                null,
                false,
            ),
            $qualityResolver,
            4096,
            new ImageUsageChecker($metadataReader, $enabled, $logger),
        );
    }
}
