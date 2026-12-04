<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Service;

use IdSign\ImageBundle\Cache\LocalFilesystemCacheStorage;
use IdSign\ImageBundle\Service\BlurPlaceholderGenerator;
use IdSign\ImageBundle\Service\SourceSizeValidator;
use IdSign\ImageBundle\Source\LocalFilesystemSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BlurPlaceholderGeneratorTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir().'/id_sign_image_blur_test_'.uniqid();
    }

    protected function tearDown(): void
    {
        @unlink($this->cacheDir.'/rotated.jpg/blur.txt');
        @rmdir($this->cacheDir.'/rotated.jpg');
        @unlink($this->cacheDir.'/p3.jpg/blur.txt');
        @rmdir($this->cacheDir.'/p3.jpg');
        @unlink($this->cacheDir.'/adobergb-r03.jpg/blur.txt');
        @rmdir($this->cacheDir.'/adobergb-r03.jpg');
        @rmdir($this->cacheDir);
    }

    public function testPlaceholderFollowsExifOrientation(): void
    {
        $generator = new BlurPlaceholderGenerator(
            new LocalFilesystemSource(__DIR__.'/../Fixtures'),
            new SourceSizeValidator(0),
            new LocalFilesystemCacheStorage($this->cacheDir, 3600, null, 0o770),
            10,
            30,
        );

        $dataUri = $generator->generate('rotated.jpg');

        $imagick = new \Imagick();
        $imagick->readImageBlob((string) base64_decode(substr($dataUri, \strlen('data:image/jpeg;base64,')), true));

        self::assertSame(10, $imagick->getImageWidth());
        self::assertGreaterThan(10, $imagick->getImageHeight());
    }

    /**
     * The placeholder sits under the real variant while it loads, so it needs the same colours: p3.jpg stores
     * rgb(100,199,80) with a Display P3 profile, rgb(46,202,57) in sRGB (tolerance for the q30 JPEG).
     */
    public function testPlaceholderIsConvertedToSrgb(): void
    {
        $generator = new BlurPlaceholderGenerator(
            new LocalFilesystemSource(__DIR__.'/../Fixtures'),
            new SourceSizeValidator(0),
            new LocalFilesystemCacheStorage($this->cacheDir, 3600, null, 0o770),
            10,
            30,
        );

        $dataUri = $generator->generate('p3.jpg');

        $imagick = new \Imagick();
        $imagick->readImageBlob((string) base64_decode(substr($dataUri, \strlen('data:image/jpeg;base64,')), true));

        self::assertEqualsWithDelta([46, 202, 57], $imagick->exportImagePixels(5, 3, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 8);
    }

    public function testPlaceholderOfACameraJpegInAdobeRgbModeIsConverted(): void
    {
        $generator = new BlurPlaceholderGenerator(
            new LocalFilesystemSource(__DIR__.'/../Fixtures'),
            new SourceSizeValidator(0),
            new LocalFilesystemCacheStorage($this->cacheDir, 3600, null, 0o770),
            10,
            30,
        );

        $dataUri = $generator->generate('adobergb-r03.jpg');

        $imagick = new \Imagick();
        $imagick->readImageBlob((string) base64_decode(substr($dataUri, \strlen('data:image/jpeg;base64,')), true));

        self::assertEqualsWithDelta([0, 200, 67], $imagick->exportImagePixels(5, 3, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 8);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBlurTxtProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'truncated mid-body' => ['data:image/jpeg;base64,/9j/4AAQSk'];
        yield 'not a data URI' => ['<html>'];
        // Passed the 0.5 check (prefix data:image/) but would throw in Placeholder::fromDataUri() on every render.
        yield 'type outside the list' => ['data:image/bmp;base64,Qk0='];
        yield 'quote in the body' => ['data:image/jpeg;base64,/9j/");x:url("'];
    }

    #[DataProvider('invalidBlurTxtProvider')]
    public function testInvalidBlurTxtIsTreatedAsMissAndRewritten(string $content): void
    {
        mkdir($this->cacheDir.'/rotated.jpg', 0o775, true);
        file_put_contents($this->cacheDir.'/rotated.jpg/blur.txt', $content);
        $generator = new BlurPlaceholderGenerator(
            new LocalFilesystemSource(__DIR__.'/../Fixtures'),
            new SourceSizeValidator(0),
            new LocalFilesystemCacheStorage($this->cacheDir, 3600, null, 0o770),
            10,
            30,
        );

        $dataUri = $generator->generate('rotated.jpg');

        self::assertStringStartsWith('data:image/jpeg;base64,', $dataUri);
        self::assertSame($dataUri, file_get_contents($this->cacheDir.'/rotated.jpg/blur.txt'));
    }

    public function testSourceAbovePixelLimitYieldsEmptyPlaceholderWithoutCacheWrite(): void
    {
        $generator = new BlurPlaceholderGenerator(
            new LocalFilesystemSource(__DIR__.'/../Fixtures'),
            new SourceSizeValidator(0, 1_000), // rotated.jpg is 40x30 = 1 200 pixels
            new LocalFilesystemCacheStorage($this->cacheDir, 3600, null, 0o770),
            10,
            30,
        );

        self::assertSame('', $generator->generate('rotated.jpg'));
        self::assertDirectoryDoesNotExist($this->cacheDir.'/rotated.jpg');
    }

    public function testMissingSourceYieldsEmptyPlaceholderWithoutCacheWrite(): void
    {
        $generator = new BlurPlaceholderGenerator(
            new LocalFilesystemSource(__DIR__.'/../Fixtures'),
            new SourceSizeValidator(0),
            new LocalFilesystemCacheStorage($this->cacheDir, 3600, null, 0o770),
            10,
            30,
        );

        self::assertSame('', $generator->generate('missing.jpg'));
        self::assertDirectoryDoesNotExist($this->cacheDir.'/missing.jpg');
    }
}
