<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Service;

use IdSign\ImageBundle\Cache\LocalFilesystemCacheStorage;
use IdSign\ImageBundle\Service\ImageMetadataReader;
use IdSign\ImageBundle\Service\SourceSizeValidator;
use IdSign\ImageBundle\Source\LocalFilesystemSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class ImageMetadataReaderTest extends TestCase
{
    private ImageMetadataReader $reader;
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir().'/id_sign_image_meta_test_'.uniqid();
        mkdir($this->cacheDir, 0o775, true);

        $this->reader = new ImageMetadataReader(
            new LocalFilesystemSource(__DIR__.'/../Fixtures'),
            new SourceSizeValidator(0),
            new LocalFilesystemCacheStorage($this->cacheDir, 3600, 0o660, 0o770),
        );
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->cacheDir);
    }

    /**
     * frames.gif: 60x40 first frame, 1x1 last frame. pingImage() stops on the last frame, so the dimensions must come
     * from the first frame and the pixel limit must count both (2 401 pixels).
     */
    /**
     * A 1200×1 separator at 400 px rounds to 0; the processor makes it 400×1, the URL height has to match.
     */
    public function testCalculatedHeightIsAtLeastOnePixel(): void
    {
        $sourceDir = $this->cacheDir.'-source';
        mkdir($sourceDir, 0o775, true);
        $strip = new \Imagick();
        $strip->newImage(1200, 1, 'black');
        $strip->setImageFormat('png');
        $strip->writeImage($sourceDir.'/strip.png');
        $strip->clear();

        try {
            $reader = new ImageMetadataReader(
                new LocalFilesystemSource($sourceDir),
                new SourceSizeValidator(0),
                new LocalFilesystemCacheStorage($this->cacheDir.'-strip', 3600, 0o660, 0o770),
            );

            self::assertSame(1, $reader->calculateHeight('strip.png', 400));
        } finally {
            unlink($sourceDir.'/strip.png');
            rmdir($sourceDir);
            $this->removeDir($this->cacheDir.'-strip');
        }
    }

    public function testMultiFrameSourceReportsTheFirstFrameAndCountsAllFramesTowardsTheLimit(): void
    {
        self::assertSame(['width' => 60, 'height' => 40], $this->reader->getDimensions('frames.gif'));

        $limited = new ImageMetadataReader(
            new LocalFilesystemSource(__DIR__.'/../Fixtures'),
            new SourceSizeValidator(0, 2_400),
            new LocalFilesystemCacheStorage($this->cacheDir.'-limited', 3600, 0o660, 0o770),
        );

        self::assertSame(['width' => 0, 'height' => 0], $limited->getDimensions('frames.gif'));
        self::assertFileDoesNotExist($this->cacheDir.'-limited/frames.gif/meta.json');
    }

    /**
     * @return iterable<string, array{int, ?int}>
     */
    public static function fittingBoxProvider(): iterable
    {
        yield 'wider box, unknown height' => [200, null];
        yield 'wider and taller box' => [200, 100];
        yield 'box equal to source' => [100, 75];
    }

    #[DataProvider('fittingBoxProvider')]
    public function testScaleDownReturnsSourceDimensionsWhenSourceFitsBox(int $width, ?int $height): void
    {
        self::assertSame(
            ['width' => 100, 'height' => 75],
            $this->reader->resolveScaleDownDimensions('test.jpg', $width, $height),
        );
    }

    /**
     * @return iterable<string, array{int, ?int}>
     */
    public static function nonFittingBoxProvider(): iterable
    {
        yield 'box lower than source' => [200, 50];
        yield 'box narrower than source' => [80, null];
    }

    #[DataProvider('nonFittingBoxProvider')]
    public function testScaleDownReturnsNullWhenSourceDoesNotFitBox(int $width, ?int $height): void
    {
        self::assertNull($this->reader->resolveScaleDownDimensions('test.jpg', $width, $height));
    }

    public function testDimensionsFollowExifOrientation(): void
    {
        self::assertSame(['width' => 30, 'height' => 40], $this->reader->getDimensions('rotated.jpg'));
    }

    public function testDimensionsFollowExifOrientationOfWebp(): void
    {
        // ImageMagick 6 (Ubuntu 24.04 / CI) never exposes WebP EXIF orientation, not even on a full
        // read — the processor then does not rotate either, so reader and output stay consistent.
        $probe = new \Imagick(__DIR__.'/../Fixtures/rotated.webp');
        $orientation = $probe->getImageOrientation();
        $probe->clear();
        if (\Imagick::ORIENTATION_RIGHTTOP !== $orientation) {
            self::markTestSkipped('This ImageMagick build does not read EXIF orientation from WebP.');
        }

        self::assertSame(['width' => 30, 'height' => 40], $this->reader->getDimensions('rotated.webp'));
    }

    public function testDimensionsOfWebpWithoutExif(): void
    {
        self::assertSame(['width' => 40, 'height' => 30], $this->reader->getDimensions('plain.webp'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function missingSourceProvider(): iterable
    {
        yield 'missing file' => ['missing.jpg'];
        yield 'path traversal' => ['../test.jpg'];
        yield 'empty segment' => ['a//b.jpg'];
    }

    #[DataProvider('missingSourceProvider')]
    public function testMissingSourceYieldsZeroDimensionsWithoutCacheWrite(string $src): void
    {
        self::assertSame(['width' => 0, 'height' => 0], $this->reader->getDimensions($src));
        self::assertNull($this->reader->calculateHeight($src, 800));
        self::assertNull($this->reader->resolveScaleDownDimensions($src, 800, null));
        self::assertSame([], array_diff((array) scandir($this->cacheDir), ['.', '..']));
    }

    public function testEmptyOrCorruptMetaJsonIsTreatedAsMissAndRewritten(): void
    {
        // A reader that raced a non-atomic writer used to get '' here, json_decode() null and a warning.
        mkdir($this->cacheDir.'/test.jpg', 0o775, true);
        file_put_contents($this->cacheDir.'/test.jpg/meta.json', '');

        self::assertSame(['width' => 100, 'height' => 75], $this->reader->getDimensions('test.jpg'));
        self::assertSame('{"width":100,"height":75}', file_get_contents($this->cacheDir.'/test.jpg/meta.json'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function brokenSourceProvider(): iterable
    {
        yield 'text with a .png extension' => ['not-an-image.png'];
        yield 'JPEG cut before its scan data' => ['truncated.jpg'];
    }

    /**
     * pingImage() throws an ImagickException on these; up to 0.5.0 it went through the component and every page
     * showing the image with autoDimensions or scale-down answered 500.
     */
    #[DataProvider('brokenSourceProvider')]
    public function testBrokenSourceBehavesLikeAMissingSourceAndIsLogged(string $src): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string, array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
        $reader = new ImageMetadataReader(
            new LocalFilesystemSource(__DIR__.'/../Fixtures'),
            new SourceSizeValidator(0),
            new LocalFilesystemCacheStorage($this->cacheDir, 3600, null, 0o770),
            $logger,
        );

        self::assertSame(['width' => 0, 'height' => 0], $reader->getDimensions($src));
        self::assertNull($reader->calculateHeight($src, 800));
        self::assertNull($reader->resolveScaleDownDimensions($src, 800, null));
        self::assertSame([], array_diff((array) scandir($this->cacheDir), ['.', '..']), 'nothing is cached on disk');

        self::assertCount(1, $logger->records, 'logged once per request (in-memory cache)');
        [$level, , $context] = $logger->records[0];
        self::assertSame('warning', $level);
        self::assertSame($src, $context['src']);
        self::assertInstanceOf(\ImagickException::class, $context['exception']);

        $reader->reset();
        $reader->getDimensions($src);
        self::assertCount(2, $logger->records, 'not cached across requests, so a fixed file is picked up');
    }

    /**
     * Permissions, a full disk, a purge racing the write: the dimensions are known, the page keeps them.
     */
    public function testDimensionsAreReturnedWhenTheCacheCannotBeWritten(): void
    {
        $storage = $this->createStub(\IdSign\ImageBundle\Cache\CacheStorageInterface::class);
        $storage->method('getAbsolutePath')->willReturn($this->cacheDir.'/nowhere/meta.json');
        $storage->method('write')->willThrowException(new \RuntimeException('Failed to create directory'));
        $reader = new ImageMetadataReader(new LocalFilesystemSource(__DIR__.'/../Fixtures'), new SourceSizeValidator(0), $storage);

        self::assertSame(['width' => 100, 'height' => 75], $reader->getDimensions('test.jpg'));
    }

    /**
     * A WebP with EXIF is read fully (its ping skips EXIF): when that read fails after the header (here a resource
     * limit, also a damaged body), it is treated like a broken header — 0×0 in memory, nothing cached, a warning.
     */
    public function testFullReadFailureBehavesLikeABrokenSource(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string, array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
        $reader = new ImageMetadataReader(new LocalFilesystemSource(__DIR__.'/../Fixtures'), new SourceSizeValidator(0), new LocalFilesystemCacheStorage($this->cacheDir, 3600, 0o660, 0o770), $logger);

        $limits = [];
        foreach ([\Imagick::RESOURCETYPE_AREA, \Imagick::RESOURCETYPE_MEMORY, \Imagick::RESOURCETYPE_DISK] as $type) {
            $limits[$type] = \Imagick::getResourceLimit($type);
            \Imagick::setResourceLimit($type, 100);
        }

        try {
            // ImageMagick 6 does not enforce these limits when reading a small WebP: nothing fails there to test.
            $probe = new \Imagick();
            try {
                $probe->readImage(__DIR__.'/../Fixtures/rotated.webp');
                self::markTestSkipped('This ImageMagick does not enforce resource limits on a WebP read.');
            } catch (\ImagickException) {
            } finally {
                $probe->clear();
            }

            self::assertSame(['width' => 0, 'height' => 0], $reader->getDimensions('rotated.webp'));
        } finally {
            foreach ($limits as $type => $limit) {
                \Imagick::setResourceLimit($type, (int) $limit);
            }
        }

        self::assertFileDoesNotExist($this->cacheDir.'/rotated.webp/meta.json');
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0][0]);

        $reader->reset();
        self::assertGreaterThan(0, $reader->getDimensions('rotated.webp')['width'], 'read again on the next request');
    }

    /**
     * A custom source may accept a path the cache refuses: the developer's to fix, so the exception reaches the page —
     * and the staged temp file is removed all the same.
     */
    public function testPathTheCacheRefusesThrows(): void
    {
        $storage = $this->createStub(\IdSign\ImageBundle\Cache\CacheStorageInterface::class);
        $storage->method('getAbsolutePath')->willReturn($this->cacheDir.'/meta.json');
        $staged = [];
        $storage->method('write')->willReturnCallback(static function (string $cachePath, string $sourcePath) use (&$staged): void {
            $staged[] = $sourcePath;
            throw new \InvalidArgumentException('Invalid cache path segment');
        });

        try {
            (new ImageMetadataReader(new LocalFilesystemSource(__DIR__.'/../Fixtures'), new SourceSizeValidator(0), $storage))->getDimensions('test.jpg');
            self::fail('An InvalidArgumentException was expected.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Invalid cache path segment', $e->getMessage());
        }

        self::assertCount(1, $staged);
        self::assertFileDoesNotExist($staged[0]);
    }

    /**
     * write() leaves the staged temp file behind when it fails before moving it; the reader removes it.
     */
    public function testStagedFileIsRemovedWhenTheCacheCannotBeWritten(): void
    {
        $storage = $this->createStub(\IdSign\ImageBundle\Cache\CacheStorageInterface::class);
        $storage->method('getAbsolutePath')->willReturn($this->cacheDir.'/nowhere/meta.json');
        $staged = [];
        $storage->method('write')->willReturnCallback(static function (string $cachePath, string $sourcePath) use (&$staged): void {
            $staged[] = $sourcePath;
            throw new \RuntimeException('Failed to create directory');
        });

        (new ImageMetadataReader(new LocalFilesystemSource(__DIR__.'/../Fixtures'), new SourceSizeValidator(0), $storage))->getDimensions('test.jpg');

        self::assertCount(1, $staged);
        self::assertFileDoesNotExist($staged[0]);
    }

    public function testUnreadableMetaJsonIsAMiss(): void
    {
        if (0 === posix_geteuid()) {
            self::markTestSkipped('root reads a file without read permission');
        }

        mkdir($this->cacheDir.'/test.jpg', 0o775, true);
        file_put_contents($this->cacheDir.'/test.jpg/meta.json', '{"width":1,"height":1}');
        chmod($this->cacheDir.'/test.jpg/meta.json', 0o000);

        self::assertSame(['width' => 100, 'height' => 75], $this->reader->getDimensions('test.jpg'));
    }

    public function testSourceAbovePixelLimitBehavesLikeAMissingSource(): void
    {
        $reader = new ImageMetadataReader(
            new LocalFilesystemSource(__DIR__.'/../Fixtures'),
            new SourceSizeValidator(0, 1_000), // test.jpg is 7 500 pixels
            new LocalFilesystemCacheStorage($this->cacheDir, 3600, null, 0o770),
        );

        self::assertSame(['width' => 0, 'height' => 0], $reader->getDimensions('test.jpg'));
        self::assertNull($reader->calculateHeight('test.jpg', 800));
        self::assertSame([], array_diff((array) scandir($this->cacheDir), ['.', '..']), 'nothing is cached on disk');
    }

    public function testSourceAddedAfterMissIsReadAfterReset(): void
    {
        $sourceDir = sys_get_temp_dir().'/id_sign_image_meta_source_'.uniqid();
        mkdir($sourceDir, 0o775, true);
        $reader = new ImageMetadataReader(new LocalFilesystemSource($sourceDir), new SourceSizeValidator(0), new LocalFilesystemCacheStorage($this->cacheDir, 3600, null, 0o770));

        try {
            self::assertSame(['width' => 0, 'height' => 0], $reader->getDimensions('late.jpg'));

            copy(__DIR__.'/../Fixtures/test.jpg', $sourceDir.'/late.jpg');
            self::assertSame(['width' => 0, 'height' => 0], $reader->getDimensions('late.jpg'));

            $reader->reset();
            self::assertSame(['width' => 100, 'height' => 75], $reader->getDimensions('late.jpg'));
            self::assertFileExists($this->cacheDir.'/late.jpg/meta.json');
        } finally {
            $this->removeDir($sourceDir);
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }

        rmdir($dir);
    }
}
