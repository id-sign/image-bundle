<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Service;

use IdSign\ImageBundle\Cache\LocalFilesystemCacheStorage;
use IdSign\ImageBundle\Service\BlurPlaceholderGenerator;
use IdSign\ImageBundle\Service\Placeholder;
use IdSign\ImageBundle\Service\PlaceholderCache;
use IdSign\ImageBundle\Service\PlaceholderGeneratorInterface;
use IdSign\ImageBundle\Service\SourceSizeValidator;
use IdSign\ImageBundle\Source\LocalFilesystemSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class PlaceholderCacheTest extends TestCase
{
    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAE=';

    private string $cacheDir;
    private string $sourceDir = __DIR__.'/../Fixtures';

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir().'/id_sign_image_placeholder_'.uniqid();
    }

    protected function tearDown(): void
    {
        foreach ([$this->cacheDir, $this->sourceDir] as $dir) {
            if (str_starts_with($dir, sys_get_temp_dir()) && is_dir($dir)) {
                exec('rm -rf '.escapeshellarg($dir));
            }
        }
    }

    private function cache(PlaceholderGeneratorInterface $generator, SourceSizeValidator $validator = new SourceSizeValidator(0), ?AbstractLogger $logger = null): PlaceholderCache
    {
        return new PlaceholderCache(
            $generator,
            new LocalFilesystemSource($this->sourceDir),
            $validator,
            new LocalFilesystemCacheStorage($this->cacheDir, 3600, null, 0o770),
            $logger,
        );
    }

    private function generator(?Placeholder $result, string $key = 'custom-1', int $calls = 1): PlaceholderGeneratorInterface
    {
        $generator = $this->createMock(PlaceholderGeneratorInterface::class);
        $generator->expects($this->exactly($calls))->method('generate')->willReturn($result);
        $generator->method('getCacheKey')->willReturn($key);

        return $generator;
    }

    private static function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{mixed, string, array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
    }

    public function testPlaceholderIsCachedUnderTheGeneratorKeyAndReadBack(): void
    {
        $placeholder = $this->cache($this->generator(Placeholder::fromDataUri(self::PNG)))->get('test.jpg');

        self::assertSame(self::PNG, $placeholder?->getDataUri());
        self::assertSame(self::PNG, file_get_contents($this->cacheDir.'/test.jpg/placeholder-custom-1.txt'));

        // A new request (new instance): read from disk, the generator is not called; what was written passes the check.
        self::assertSame(self::PNG, $this->cache($this->generator(null, calls: 0))->get('test.jpg')?->getDataUri());
    }

    /**
     * The default generator's real output survives the read check — a mismatch (line breaks in base64, say) would
     * regenerate on every render.
     */
    public function testDefaultGeneratorOutputPassesTheReadCheck(): void
    {
        $written = $this->cache(new BlurPlaceholderGenerator(new LocalFilesystemSource($this->sourceDir), 10, 90))->get('test.jpg');

        self::assertNotNull($written);
        self::assertSame($written->getDataUri(), $this->cache($this->generator(null, 'v1-10-90', 0))->get('test.jpg')?->getDataUri());
    }

    /**
     * "No placeholder" is cached as a marker, so a transparent or broken source is not decoded on every render.
     */
    public function testNoPlaceholderIsCachedAsMarker(): void
    {
        self::assertNull($this->cache($this->generator(null))->get('transparent-pixel.png'));
        self::assertSame(PlaceholderCache::NONE, file_get_contents($this->cacheDir.'/transparent-pixel.png/placeholder-custom-1.txt'));

        self::assertNull($this->cache($this->generator(null, calls: 0))->get('transparent-pixel.png'));
    }

    public function testResultIsKeptInMemoryForTheRequest(): void
    {
        $cache = $this->cache($this->generator(Placeholder::fromDataUri(self::PNG)));

        $cache->get('test.jpg');
        $cache->get('test.jpg');
        unlink($this->cacheDir.'/test.jpg/placeholder-custom-1.txt');
        self::assertNotNull($cache->get('test.jpg'));
    }

    /**
     * A custom generator decides about transparent sources itself: the bundle runs no transparency check around it.
     */
    public function testCustomGeneratorGetsTransparentSources(): void
    {
        $generator = $this->createMock(PlaceholderGeneratorInterface::class);
        $generator->expects($this->once())->method('generate')->with('transparent-pixel.png')->willReturn(Placeholder::fromDataUri(self::PNG));
        $generator->method('getCacheKey')->willReturn('mine');

        self::assertNotNull($this->cache($generator)->get('transparent-pixel.png'));
        self::assertFileExists($this->cacheDir.'/transparent-pixel.png/placeholder-mine.txt');
    }

    public function testMissingSourceIsNotGeneratedNorCached(): void
    {
        self::assertNull($this->cache($this->generator(null, calls: 0))->get('missing.jpg'));
        self::assertDirectoryDoesNotExist($this->cacheDir.'/missing.jpg');
    }

    /**
     * @return iterable<string, array{SourceSizeValidator}>
     */
    public static function limitProvider(): iterable
    {
        yield 'max_source_pixels' => [new SourceSizeValidator(0, 1_000)]; // test.jpg is 7 500 pixels
        yield 'max_source_bytes' => [new SourceSizeValidator(100)]; // test.jpg is 385 bytes
    }

    /**
     * The limits hold for every generator: checked from the header before the generator runs.
     */
    #[DataProvider('limitProvider')]
    public function testSourceAboveTheLimitsNeverReachesTheGenerator(SourceSizeValidator $validator): void
    {
        self::assertNull($this->cache($this->generator(null, calls: 0), $validator)->get('test.jpg'));
        self::assertDirectoryDoesNotExist($this->cacheDir.'/test.jpg');
    }

    /**
     * Header broken: nothing is cached, a warning per render; the fixed file gets a placeholder without a purge.
     */
    public function testBrokenHeaderIsKeptInMemoryUntilTheFileIsFixed(): void
    {
        $this->sourceDir = sys_get_temp_dir().'/id_sign_image_placeholder_source_'.uniqid();
        mkdir($this->sourceDir);
        copy(__DIR__.'/../Fixtures/not-an-image.png', $this->sourceDir.'/upload.png');
        $logger = self::logger();
        $cache = $this->cache(new BlurPlaceholderGenerator(new LocalFilesystemSource($this->sourceDir), 10, 90), logger: $logger);

        self::assertNull($cache->get('upload.png'));
        self::assertDirectoryDoesNotExist($this->cacheDir.'/upload.png');
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0][0]);

        copy(__DIR__.'/../Fixtures/opaque-rgba.png', $this->sourceDir.'/upload.png');
        $cache->reset();
        self::assertNotNull($cache->get('upload.png'));
    }

    /**
     * Body broken: the default generator answers null, "none" is cached and the source is not read again.
     */
    public function testBrokenBodyIsCachedAsMarker(): void
    {
        $logger = self::logger();
        self::assertNull($this->cache(new BlurPlaceholderGenerator(new LocalFilesystemSource($this->sourceDir), 10, 90, false, $logger))->get('truncated.png'));
        self::assertSame(PlaceholderCache::NONE, file_get_contents($this->cacheDir.'/truncated.png/placeholder-v1-10-90.txt'));
        self::assertCount(1, $logger->records);

        self::assertNull($this->cache($this->generator(null, 'v1-10-90', 0))->get('truncated.png'));
    }

    /**
     * Other exceptions of a generator are bugs: they reach the page.
     */
    public function testForeignExceptionOfAGeneratorIsNotSwallowed(): void
    {
        $generator = $this->createStub(PlaceholderGeneratorInterface::class);
        $generator->method('generate')->willThrowException(new \RuntimeException('bug in the generator'));
        $generator->method('getCacheKey')->willReturn('buggy');

        $this->expectExceptionMessage('bug in the generator');

        $this->cache($generator)->get('test.jpg');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidCacheContentProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'none with a line break' => ["none\n"];
        yield 'old blur.txt style, type outside the list' => ['data:image/bmp;base64,Qk0='];
        yield 'quote in the body' => ['data:image/jpeg;base64,/9j/");x:url("'];
        yield 'not a data URI' => ['<html>'];
    }

    /**
     * A corrupt or planted file is neither used nor kept: generated again.
     */
    #[DataProvider('invalidCacheContentProvider')]
    public function testInvalidCacheContentIsGeneratedAgain(string $content): void
    {
        mkdir($this->cacheDir.'/test.jpg', 0o770, true);
        file_put_contents($this->cacheDir.'/test.jpg/placeholder-custom-1.txt', $content);

        self::assertSame(self::PNG, $this->cache($this->generator(Placeholder::fromDataUri(self::PNG)))->get('test.jpg')?->getDataUri());
        self::assertSame(self::PNG, file_get_contents($this->cacheDir.'/test.jpg/placeholder-custom-1.txt'));
    }

    /**
     * blur.transparent, blur.size and blur.quality are in the default key: switching them makes new files, no purge.
     */
    public function testChangedSettingsUseNewCacheFiles(): void
    {
        $source = new LocalFilesystemSource($this->sourceDir);
        self::assertNull($this->cache(new BlurPlaceholderGenerator($source, 10, 90))->get('transparent-pixel.png'));
        self::assertNotNull($this->cache(new BlurPlaceholderGenerator($source, 10, 90, true))->get('transparent-pixel.png'));
        self::assertNotNull($this->cache(new BlurPlaceholderGenerator($source, 16, 80, true))->get('transparent-pixel.png'));

        $files = array_values(array_diff((array) scandir($this->cacheDir.'/transparent-pixel.png'), ['.', '..']));
        sort($files);
        self::assertSame(['placeholder-v1-10-90-t.txt', 'placeholder-v1-10-90.txt', 'placeholder-v1-16-80-t.txt'], $files);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidKeyProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'path separator' => ['../x'];
        yield 'too long' => [str_repeat('a', 65)];
        yield 'space' => ['v 1'];
    }

    #[DataProvider('invalidKeyProvider')]
    public function testInvalidCacheKeyIsAProgrammingError(string $key): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('getCacheKey() must return 1-64 characters');

        $this->cache($this->generator(null, $key, 0))->get('test.jpg');
    }
}
