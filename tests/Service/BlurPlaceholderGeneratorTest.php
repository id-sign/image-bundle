<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Service;

use IdSign\ImageBundle\Service\BlurPlaceholderGenerator;
use IdSign\ImageBundle\Service\Placeholder;
use IdSign\ImageBundle\Service\UnreadableSourceException;
use IdSign\ImageBundle\Source\LocalFilesystemSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * The default generator alone; PlaceholderCacheTest covers the cache, the source checks and the "none" marker.
 */
class BlurPlaceholderGeneratorTest extends TestCase
{
    private static function generator(int $size = 10, int $quality = 90, bool $transparent = false, ?AbstractLogger $logger = null, string $dir = __DIR__.'/../Fixtures'): BlurPlaceholderGenerator
    {
        return new BlurPlaceholderGenerator(new LocalFilesystemSource($dir), $size, $quality, $transparent, $logger);
    }

    private static function decode(?Placeholder $placeholder): \Imagick
    {
        self::assertNotNull($placeholder);
        self::assertSame('image/jpeg', $placeholder->getMimeType());
        $imagick = new \Imagick();
        $imagick->readImageBlob((string) base64_decode(substr($placeholder->getDataUri(), \strlen('data:image/jpeg;base64,')), true));

        return $imagick;
    }

    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function dimensionsProvider(): iterable
    {
        yield 'landscape 100x75: sample 10x8' => ['test.jpg', 40, 32];
        yield 'EXIF orientation, displayed 30x40: sample 8x10' => ['rotated.jpg', 32, 40];
        yield 'tall 20x100: the longer side limits the sample to 2x10' => ['tall.jpg', 8, 40];
    }

    /**
     * The bitmap is the sample enlarged 4× exactly; the sample is blur.size on the longer side, so a tall image does
     * not blow up the HTML.
     */
    #[DataProvider('dimensionsProvider')]
    public function testBitmapIsTheSampleOnItsLongerSideEnlargedFourTimes(string $src, int $width, int $height): void
    {
        $imagick = self::decode(self::generator()->generate($src));

        self::assertSame([$width, $height], [$imagick->getImageWidth(), $imagick->getImageHeight()]);
    }

    public function testExtremeAspectRatioKeepsAtLeastOnePixel(): void
    {
        $dir = sys_get_temp_dir().'/id_sign_image_blur_strip_'.uniqid();
        mkdir($dir);
        $strip = new \Imagick();
        $strip->newImage(1200, 1, 'black');
        $strip->setImageFormat('png');
        $strip->writeImage($dir.'/strip.png');

        try {
            $imagick = self::decode(self::generator(dir: $dir)->generate('strip.png'));
        } finally {
            unlink($dir.'/strip.png');
            rmdir($dir);
        }

        self::assertSame([40, 4], [$imagick->getImageWidth(), $imagick->getImageHeight()]);
    }

    /**
     * The placeholder sits under the real variant while it loads, so it needs the same colours: p3.jpg stores
     * rgb(100,199,80) with a Display P3 profile, rgb(46,202,57) in sRGB.
     */
    public function testPlaceholderIsConvertedToSrgb(): void
    {
        $imagick = self::decode(self::generator()->generate('p3.jpg'));

        self::assertEqualsWithDelta([46, 202, 57], $imagick->exportImagePixels(20, 15, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 6);
    }

    public function testPlaceholderOfACameraJpegInAdobeRgbModeIsConverted(): void
    {
        $imagick = self::decode(self::generator()->generate('adobergb-r03.jpg'));

        self::assertEqualsWithDelta([0, 200, 67], $imagick->exportImagePixels(20, 15, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 6);
    }

    /**
     * Subsampled chroma stretched ~25× shows as colour blocks; ImageMagick subsamples below q90 on its own.
     */
    public function testJpegIsWrittenWithoutChromaSubsampling(): void
    {
        $imagick = self::decode(self::generator(quality: 60)->generate('test.jpg'));

        self::assertSame('1x1,1x1,1x1', $imagick->identifyFormat('%[jpeg:sampling-factor]'));
    }

    /**
     * Without "edge" the blur pulls black in from outside the image: the border of a flat image would darken.
     */
    public function testBordersKeepTheColourOfTheImage(): void
    {
        $imagick = self::decode(self::generator()->generate('test.jpg')); // flat red 100x75

        self::assertEqualsWithDelta([254, 0, 0], $imagick->exportImagePixels(0, 0, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 6);
        self::assertEqualsWithDelta([254, 0, 0], $imagick->exportImagePixels(39, 31, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 6);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function transparencyProvider(): iterable
    {
        yield 'one transparent pixel in a corner' => ['transparent-pixel.png', false];
        yield 'GIF with a transparent palette colour' => ['transparent.gif', false];
        yield 'RGBA PNG without a transparent pixel' => ['opaque-rgba.png', true];
        yield 'JPEG' => ['test.jpg', true];
    }

    /**
     * A placeholder under a transparent image would show through for good: decided on the fully decoded source.
     */
    #[DataProvider('transparencyProvider')]
    public function testTransparentSourceGetsNoPlaceholder(string $src, bool $expected): void
    {
        self::assertSame($expected, null !== self::generator()->generate($src));
    }

    public function testBlurTransparentGivesTransparentSourcesAPlaceholder(): void
    {
        $imagick = self::decode(self::generator(transparent: true)->generate('transparent-pixel.png'));

        self::assertSame([40, 32], [$imagick->getImageWidth(), $imagick->getImageHeight()]);
    }

    /**
     * JPEG has no alpha: without flattening onto white, transparent pixels come out in whatever colour they hold —
     * black for a fully transparent PNG — under a product photo.
     */
    public function testBlurTransparentFlattensOntoWhite(): void
    {
        $dir = sys_get_temp_dir().'/id_sign_image_blur_clear_'.uniqid();
        mkdir($dir);
        $clear = new \Imagick();
        $clear->newImage(40, 30, new \ImagickPixel('rgba(0,0,0,0)'));
        $clear->setImageFormat('png32');
        $clear->writeImage($dir.'/clear.png');

        try {
            $imagick = self::decode(self::generator(transparent: true, dir: $dir)->generate('clear.png'));
        } finally {
            unlink($dir.'/clear.png');
            rmdir($dir);
        }

        self::assertEqualsWithDelta([255, 255, 255], $imagick->exportImagePixels(20, 15, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 4);
    }

    public function testCacheKeyCarriesVersionSettingsAndTheTransparentSwitch(): void
    {
        self::assertSame('v1-10-90', self::generator()->getCacheKey());
        self::assertSame('v1-16-80-t', self::generator(16, 80, true)->getCacheKey());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function brokenHeaderProvider(): iterable
    {
        yield 'text with a .png extension' => ['not-an-image.png'];
        yield 'JPEG cut before its scan data' => ['truncated.jpg'];
    }

    /**
     * Cheap to retry: the cache keeps it in memory only, a fixed file gets a placeholder without a purge.
     */
    #[DataProvider('brokenHeaderProvider')]
    public function testBrokenHeaderIsATemporaryFailure(string $src): void
    {
        $this->expectException(UnreadableSourceException::class);
        $this->expectExceptionMessage(\sprintf('The source image "%s" cannot be read', $src));

        self::generator()->generate($src);
    }

    /**
     * A resource limit of policy.xml ("cache resources exhausted") is not a broken file: it must not be cached as "no
     * placeholder" for good, so the generator reports it as temporary.
     */
    public function testResourceLimitIsATemporaryFailure(): void
    {
        $limits = [];
        foreach ([\Imagick::RESOURCETYPE_AREA, \Imagick::RESOURCETYPE_MEMORY, \Imagick::RESOURCETYPE_DISK] as $type) {
            $limits[$type] = \Imagick::getResourceLimit($type);
            \Imagick::setResourceLimit($type, 1000);
        }

        try {
            self::generator()->generate('detailed.jpg');
            self::fail('The resource limit must surface as UnreadableSourceException.');
        } catch (UnreadableSourceException $e) {
            self::assertNotContains($e->getPrevious()?->getCode(), [425, 450]);
        } finally {
            foreach ($limits as $type => $limit) {
                \Imagick::setResourceLimit($type, (int) $limit);
            }
        }
    }

    /**
     * Header fine, body broken: expensive to retry, so "no placeholder" is the answer (cached as "none") and a warning.
     */
    public function testBrokenBodyGivesNoPlaceholderAndAWarning(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string, array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };

        self::assertNull(self::generator(logger: $logger)->generate('truncated.png'));
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0][0]);
        self::assertSame('truncated.png', $logger->records[0][2]['src']);
    }
}
