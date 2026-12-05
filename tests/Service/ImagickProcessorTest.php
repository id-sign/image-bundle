<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Service;

use IdSign\ImageBundle\Cache\CachePathResolver;
use IdSign\ImageBundle\Service\ExifOrientation;
use IdSign\ImageBundle\Service\ImagickProcessor;
use IdSign\ImageBundle\Service\SourceSizeValidator;
use IdSign\ImageBundle\Service\SourceTooLargeException;
use IdSign\ImageBundle\Service\SrcsetGenerator;
use IdSign\ImageBundle\Service\UrlSigner;
use IdSign\ImageBundle\Service\WatermarkOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImagickProcessorTest extends TestCase
{
    // 512x512 random noise. The fixture MUST stay high-entropy: noise is near-incompressible,
    // so quality has a large effect (~2x size between q20 and q90) that holds across libwebp /
    // libheif versions. A smooth or low-detail image can compress to the same size at q20 and
    // q90 on some encoder builds, making the quality-sensitivity assertions flaky.
    private const FIXTURE = __DIR__.'/../Fixtures/detailed.jpg';

    private ImagickProcessor $processor;

    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        if (!class_exists(\Imagick::class)) {
            self::markTestSkipped('ext-imagick is not installed.');
        }

        $this->processor = new ImagickProcessor(new SourceSizeValidator(0));
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tmpFiles = [];
    }

    /**
     * AVIF must honor the quality argument. Before the fix only the per-image quality setter
     * was used, which the HEIC/AVIF delegate ignores — every quality produced a byte-identical
     * file at the encoder default. This test fails against that regression.
     */
    public function testAvifRespectsQuality(): void
    {
        $this->requireAvifEncoder();

        $low = $this->renderSize('avif', 20);
        $high = $this->renderSize('avif', 90);

        self::assertLessThan(
            $high,
            $low,
            'AVIF at quality=20 must produce a smaller file than quality=90.',
        );
    }

    /**
     * Regression guard: the AVIF quality fix added a second quality setter; WebP must keep
     * responding to quality.
     *
     * Note the wide quality spread (10 vs 100). libwebp on ImageMagick 6.9.12 (Ubuntu 24.04, our
     * CI) has a near-flat quality curve for lossy WebP — q1..q95 encode to an identical size and
     * only q100 breaks away. A narrower pair (e.g. 20 vs 90) lands on the same plateau and is
     * byte-identical there, so the assertion must straddle the q100 cliff to hold across builds.
     */
    public function testWebpRespectsQuality(): void
    {
        $low = $this->renderSize('webp', 10);
        $high = $this->renderSize('webp', 100);

        self::assertLessThan(
            $high,
            $low,
            'WebP at quality=10 must produce a smaller file than quality=100.',
        );
    }

    /**
     * Lossless AVIF must produce a substantially larger file than a lossy variant. On builds
     * with the AV1 lossless encoder this is true lossless; on builds without it the quality=100
     * floor still guarantees a much larger, high-quality file (never the lossy default).
     */
    public function testAvifLosslessIsLargerThanLossy(): void
    {
        $this->requireAvifEncoder();

        $lossy = $this->renderSize('avif', 80, false);
        $lossless = $this->renderSize('avif', 80, true);

        self::assertGreaterThan(
            $lossy,
            $lossless,
            'Lossless AVIF must be larger than lossy AVIF at the same quality.',
        );
    }

    #[DataProvider('wideSources')]
    public function testSrcsetBreakpointDeliversDescriptorWidth(int $sourceWidth, int $sourceHeight): void
    {
        $source = $this->tmpPath('png');
        $image = new \Imagick();
        $image->newImage($sourceWidth, $sourceHeight, 'red');
        $image->setImageFormat('png');
        $image->writeImage($source);
        $image->clear();

        $resolver = new CachePathResolver(new UrlSigner('test-secret'));
        $generator = new SrcsetGenerator($resolver, [640, 750, 828, 1080, 1200], '');
        $entries = $generator->generate('photo.png', $sourceWidth, $sourceHeight, 'scale-down', 80, 'png');

        self::assertCount(5, $entries);

        foreach ($entries as $entry) {
            $params = $resolver->parse(ltrim($entry['url'], '/'));
            self::assertNotNull($params);

            $output = $this->tmpPath('png');
            $this->processor->process($source, $output, $params['width'], $params['height'], $params['fit'], $params['format'], $params['quality']);

            $size = getimagesize($output);
            self::assertNotFalse($size);
            self::assertSame($entry['width'], $size[0]);
        }
    }

    /**
     * Shrink-on-load: a JPEG at least twice the output box is decoded at a DCT fraction of its size.
     * The output must keep the exact dimensions of a full decode, and a rotated source must use the
     * displayed (swapped) size for the proportional height — the same number ImageMetadataReader
     * puts into <img height>.
     *
     * @return iterable<string, array{string, int, int, int}>
     */
    public static function shrinkOnLoadSources(): iterable
    {
        yield '512x512 → 128 (hint 256x256, decoded at 1/2)' => [self::FIXTURE, 128, 128, 128];
        yield '100x75 → 40 (hint 80x60 within the source)' => [__DIR__.'/../Fixtures/test.jpg', 40, 40, 30];
        yield '100x75 → 60 (source smaller than twice the box: no hint)' => [__DIR__.'/../Fixtures/test.jpg', 60, 60, 45];
        yield 'rotated 40x30 EXIF 6 → 10 (displayed 30x40, hint in stored orientation)' => [__DIR__.'/../Fixtures/rotated.jpg', 10, 10, 13];
    }

    #[DataProvider('shrinkOnLoadSources')]
    public function testJpegShrinkOnLoadKeepsOutputDimensions(string $source, int $width, int $expectedWidth, int $expectedHeight): void
    {
        $output = $this->tmpPath('webp');

        $this->processor->process($source, $output, $width, null, null, 'webp', 80);

        $size = getimagesize($output);
        self::assertNotFalse($size);
        self::assertSame([$expectedWidth, $expectedHeight], [$size[0], $size[1]]);
    }

    public function testSourceAbovePixelLimitIsRejected(): void
    {
        // test.jpg is 100x75 = 7 500 pixels
        $processor = new ImagickProcessor(new SourceSizeValidator(0, 1_000));

        $this->expectException(SourceTooLargeException::class);

        $processor->process(__DIR__.'/../Fixtures/test.jpg', $this->tmpPath('webp'), 50, null, null, 'webp', 80);
    }

    /**
     * p3.jpg stores flat rgb(100,199,80) with a Display P3 profile, which is rgb(46,202,57) in sRGB. The variant
     * must carry the sRGB values and no profile; before the fix it kept the stored values (washed-out colours for
     * every iPhone photo), because transformImageColorspace() is a no-op for an RGB-encoded image.
     */
    public function testEmbeddedProfileIsConvertedToSrgbBeforeStripping(): void
    {
        $output = $this->tmpPath('png');

        $this->processor->process(__DIR__.'/../Fixtures/p3.jpg', $output, 32, null, null, 'png', 80);

        $result = new \Imagick($output);
        self::assertEqualsWithDelta([46, 202, 57], $result->exportImagePixels(16, 12, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 3);
        self::assertSame([], $result->getImageProfiles('icc', false));
    }

    /**
     * A watermark PNG exported in Display P3 (Figma, Affinity, Photoshop) is composited onto the sRGB image: it must
     * be converted too, or its colours shift while the image's do not. The watermark is flat rgb(100,200,80) in P3,
     * rgb(45,203,56) in sRGB, 50 % of the width at the top-left corner of the 100x75 red source.
     */
    public function testWatermarkWithAnEmbeddedProfileIsConvertedToSrgb(): void
    {
        $watermarkPath = $this->tmpPath('png');
        $source = new \Imagick(__DIR__.'/../Fixtures/p3.jpg');
        $watermark = new \Imagick();
        $watermark->newImage(20, 20, 'rgb(100,200,80)');
        $watermark->setImageFormat('png');
        $watermark->setImageProfile('icc', $source->getImageProfiles('icc', true)['icc']);
        $watermark->writeImage($watermarkPath);
        $watermark->clear();
        $source->clear();
        $output = $this->tmpPath('png');

        $this->processor->process(
            __DIR__.'/../Fixtures/test.jpg',
            $output,
            100,
            null,
            null,
            'png',
            80,
            new WatermarkOptions($watermarkPath, 'top-left', 100, 50, 0),
        );

        $result = new \Imagick($output);
        self::assertEqualsWithDelta([45, 203, 56], $result->exportImagePixels(10, 10, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 3);
        self::assertEqualsWithDelta([255, 0, 0], $result->exportImagePixels(90, 65, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 3);
    }

    /**
     * size × output width below 50 rounded the watermark width to 0, and thumbnailImage(0, 0) threw.
     */
    #[DataProvider('tinyWatermarks')]
    public function testWatermarkNarrowerThanOnePixelStillRenders(int $width, int $size): void
    {
        $output = $this->tmpPath('png');

        $this->processor->process(
            __DIR__.'/../Fixtures/test.jpg',
            $output,
            $width,
            null,
            null,
            'png',
            80,
            new WatermarkOptions(__DIR__.'/../Fixtures/watermark.png', 'bottom-right', 50, $size, 0),
        );

        self::assertSame($width, (new \Imagick($output))->getImageWidth());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function tinyWatermarks(): iterable
    {
        yield '2 % of 24 px' => [24, 2];
        yield '20 % of 2 px' => [2, 20];
    }

    /**
     * The watermark is sized by the output width, but must stay inside the output with its margins: by the width
     * alone a square at size 40 on a 400x100 banner would be 160x160 and lose 70 px at the top (bottom-*) or 30 px at
     * both ends (center-*). A margin is at most a quarter of the side, so a small output keeps a visible watermark.
     * A black opaque watermark on a white source; its bounding box in the variant must be the whole scaled watermark.
     *
     * @param array{int, int}           $sourceSize
     * @param array{int, int}           $watermarkSize
     * @param array{int, int, int, int} $expectedBox   x, y, width, height
     */
    #[DataProvider('watermarksLargerThanTheOutput')]
    public function testWatermarkStaysInsideTheOutput(array $sourceSize, array $watermarkSize, string $position, int $size, int $margin, array $expectedBox): void
    {
        $sourcePath = $this->tmpPath('png');
        $source = new \Imagick();
        $source->newImage($sourceSize[0], $sourceSize[1], 'white');
        $source->setImageFormat('png');
        $source->writeImage($sourcePath);
        $source->clear();
        $watermarkPath = $this->tmpPath('png');
        $watermark = new \Imagick();
        $watermark->newImage($watermarkSize[0], $watermarkSize[1], 'black');
        $watermark->setImageFormat('png');
        $watermark->writeImage($watermarkPath);
        $watermark->clear();
        $output = $this->tmpPath('png');

        $this->processor->process(
            $sourcePath, $output, $sourceSize[0], null, null, 'png', 80,
            new WatermarkOptions($watermarkPath, $position, 100, $size, $margin),
        );

        self::assertSame($expectedBox, $this->darkBoundingBox(new \Imagick($output)));
    }

    /**
     * @return iterable<string, array{array{int, int}, array{int, int}, string, int, int, array{int, int, int, int}}>
     */
    public static function watermarksLargerThanTheOutput(): iterable
    {
        // 400x100 output, margin 10: a 100x100 watermark at size 40 (160 px) fits the 80 px between the margins.
        $x = ['left' => 10, 'center' => 160, 'right' => 310];
        foreach (['top', 'center', 'bottom'] as $row) {
            foreach ($x as $column => $left) {
                $position = 'center' === $row && 'center' === $column ? 'center' : "{$row}-{$column}";
                yield $position => [[400, 100], [100, 100], $position, 40, 10, [$left, 10, 80, 80]];
            }
        }
        // size 100 with a margin: the width between the margins, not the full width (a 3:1 watermark on 100x300).
        yield 'size 100 keeps the side margins' => [[100, 300], [300, 100], 'top-left', 100, 10, [10, 10, 80, 27]];
        // A 320x67 candidate of a wide crop with margin 40: the vertical margin is capped at 16 (a quarter of 67), the
        // watermark gets 35 px instead of the 1 px that 67 - 2 x 40 would leave.
        yield 'margin capped at a quarter of the side' => [[320, 67], [100, 100], 'bottom-right', 20, 40, [245, 16, 35, 35]];
        // A negative margin (from %env()%, not range-checked) counts as 0, it would enlarge the box past the output.
        yield 'negative margin counts as 0' => [[400, 100], [100, 100], 'bottom-right', 40, -20, [300, 0, 100, 100]];
    }

    /**
     * A JPEG watermark has no alpha channel: opacity must still apply (evaluateImage() on a missing alpha channel did
     * nothing, the watermark was composited fully opaque). Black at 50 % over white is mid-grey.
     */
    public function testOpacityAppliesToAWatermarkWithoutAlpha(): void
    {
        $watermarkPath = $this->tmpPath('jpg');
        $watermark = new \Imagick();
        $watermark->newImage(20, 20, 'black');
        $watermark->setImageFormat('jpeg');
        $watermark->writeImage($watermarkPath);
        $watermark->clear();
        $output = $this->tmpPath('png');

        $this->processor->process(
            $this->whiteSource(100, 100), $output, 100, null, null, 'png', 80,
            new WatermarkOptions($watermarkPath, 'top-left', 50, 50, 0),
        );

        self::assertEqualsWithDelta([128, 128, 128], (new \Imagick($output))->exportImagePixels(10, 10, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 3);
    }

    /**
     * frames.gif: 60x40 red first frame, 1x1 blue last frame. new \Imagick($path) left the iterator on the last frame,
     * so the watermark was blue; it must be the first frame, as for sources.
     */
    public function testMultiFrameWatermarkUsesTheFirstFrame(): void
    {
        $output = $this->tmpPath('png');

        $this->processor->process(
            $this->whiteSource(100, 100), $output, 100, null, null, 'png', 80,
            new WatermarkOptions(__DIR__.'/../Fixtures/frames.gif', 'top-left', 100, 60, 0),
        );

        self::assertEqualsWithDelta([255, 0, 0], (new \Imagick($output))->exportImagePixels(5, 5, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 3);
    }

    /**
     * rotated.jpg is stored 40x30 with EXIF Orientation=6 and displayed 30x40: the watermark is fitted and composited
     * upright, like a source (stored orientation: 30x23 at size 15 of 200 px).
     */
    public function testWatermarkFollowsItsExifOrientation(): void
    {
        $output = $this->tmpPath('png');

        $this->processor->process(
            $this->whiteSource(200, 200), $output, 200, null, null, 'png', 80,
            new WatermarkOptions(__DIR__.'/../Fixtures/rotated.jpg', 'top-left', 100, 15, 0),
        );

        self::assertSame([0, 0, 30, 40], $this->darkBoundingBox(new \Imagick($output)));
    }

    /**
     * adobergb-r03.jpg (no profile, EXIF InteropIndex=R03) as a watermark: converted like a source, rgb(0,200,67).
     */
    public function testCameraAdobeRgbWatermarkIsConvertedToSrgb(): void
    {
        $output = $this->tmpPath('png');

        $this->processor->process(
            $this->whiteSource(100, 100), $output, 100, null, null, 'png', 80,
            new WatermarkOptions(__DIR__.'/../Fixtures/adobergb-r03.jpg', 'top-left', 100, 50, 0),
        );

        self::assertEqualsWithDelta([0, 200, 67], (new \Imagick($output))->exportImagePixels(10, 10, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 3);
    }

    private function whiteSource(int $width, int $height): string
    {
        $path = $this->tmpPath('png');
        $source = new \Imagick();
        $source->newImage($width, $height, 'white');
        $source->setImageFormat('png');
        $source->writeImage($path);
        $source->clear();

        return $path;
    }

    /**
     * @return array{int, int, int, int} x, y, width and height of the pixels with a channel below mid-grey
     */
    private function darkBoundingBox(\Imagick $image): array
    {
        $width = $image->getImageWidth();
        $pixels = array_chunk($image->exportImagePixels(0, 0, $width, $image->getImageHeight(), 'RGB', \Imagick::PIXEL_CHAR), 3);
        $minX = $minY = \PHP_INT_MAX;
        $maxX = $maxY = -1;
        foreach ($pixels as $i => $rgb) {
            if (min($rgb) < 128) {
                $minX = min($minX, $i % $width);
                $maxX = max($maxX, $i % $width);
                $minY = min($minY, intdiv($i, $width));
                $maxY = max($maxY, intdiv($i, $width));
            }
        }
        $image->clear();

        return [$minX, $minY, $maxX - $minX + 1, $maxY - $minY + 1];
    }

    /**
     * adobergb-r03.jpg has no profile but EXIF InteropIndex=R03 (a DCF camera in Adobe RGB mode): the variant must
     * carry the sRGB values rgb(0,200,67) for the stored rgb(100,199,80). The tag is read before the fit, because
     * thumbnailImage() drops the EXIF block.
     */
    public function testCameraJpegInAdobeRgbModeIsConvertedToSrgb(): void
    {
        $output = $this->tmpPath('png');

        $this->processor->process(__DIR__.'/../Fixtures/adobergb-r03.jpg', $output, 32, null, null, 'png', 80);

        $result = new \Imagick($output);
        self::assertEqualsWithDelta([0, 200, 67], $result->exportImagePixels(16, 12, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 3);
        self::assertSame([], $result->getImageProfiles('icc', false));
    }

    /**
     * frames.gif: 60x40 red first frame, 1x1 blue last frame. pingImage() stops on the last frame, so a per-frame
     * pixel check would see 1 pixel while readImage() decodes everything; and the variant must come from the first
     * frame — before the fix the LAST frame was processed (a 30x30 blue square here).
     */
    public function testMultiFrameSourceIsCountedWholeAndReadFromTheFirstFrame(): void
    {
        $output = $this->tmpPath('png');

        $this->processor->process(__DIR__.'/../Fixtures/frames.gif', $output, 30, null, null, 'png', 80);

        $result = new \Imagick($output);
        self::assertSame([30, 20], [$result->getImageWidth(), $result->getImageHeight()]);
        self::assertEqualsWithDelta([255, 0, 0], $result->exportImagePixels(15, 10, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 1);

        // 2 401 pixels in total, 1 on the frame the ping stops at.
        $this->expectException(SourceTooLargeException::class);

        (new ImagickProcessor(new SourceSizeValidator(0, 2_400)))->process(__DIR__.'/../Fixtures/frames.gif', $this->tmpPath('png'), 30, null, null, 'png', 80);
    }

    public function testSrgbTaggedSourceKeepsItsColours(): void
    {
        $output = $this->tmpPath('png');

        $this->processor->process(__DIR__.'/../Fixtures/srgb-tagged.jpg', $output, 32, null, null, 'png', 80);

        $result = new \Imagick($output);
        self::assertEqualsWithDelta([100, 199, 80], $result->exportImagePixels(16, 12, 1, 1, 'RGB', \Imagick::PIXEL_CHAR), 1);
        self::assertSame([], $result->getImageProfiles('icc', false));
    }

    /**
     * The EXIF rotation runs after the fit. For the proportional resize the pixels must match rotating first
     * (a 90° rotation is a lossless permutation and Lanczos is symmetric under it) up to the 8-bit rounding of
     * the PNG round-trip, and the direction must be the displayed one: rotated.jpg stores a red top row and a
     * blue bottom row with Orientation=6, so the displayed image has red on the right and blue on the left.
     */
    public function testRotationAfterResizeMatchesRotationBeforeResize(): void
    {
        $output = $this->tmpPath('png');
        $this->processor->process(__DIR__.'/../Fixtures/rotated.jpg', $output, 20, null, null, 'png', 100);

        $reference = new \Imagick(__DIR__.'/../Fixtures/rotated.jpg');
        ExifOrientation::autoRotate($reference);
        $reference->resizeImage(20, 27, \Imagick::FILTER_LANCZOS, 1);
        $actual = new \Imagick($output);

        try {
            self::assertSame([20, 27], [$actual->getImageWidth(), $actual->getImageHeight()]);

            $expected = $reference->exportImagePixels(0, 0, 20, 27, 'RGB', \Imagick::PIXEL_CHAR);
            $pixels = $actual->exportImagePixels(0, 0, 20, 27, 'RGB', \Imagick::PIXEL_CHAR);
            $maxDiff = max(array_map(static fn (int|float $a, int|float $b): int => (int) abs($a - $b), $expected, $pixels));
            self::assertLessThanOrEqual(1, $maxDiff, 'rotate-after-resize must match rotate-before-resize up to 8-bit rounding');

            $left = $actual->getImagePixelColor(0, 13)->getColor();
            $right = $actual->getImagePixelColor(19, 13)->getColor();
            self::assertGreaterThan(200, $right['r'], 'stored top row (red) must end up on the right');
            self::assertGreaterThan(200, $left['b'], 'stored bottom row (blue) must end up on the left');
        } finally {
            $reference->clear();
            $actual->clear();
        }
    }

    /**
     * @return iterable<string, array{string, ?int, ?string, int, int}>
     */
    public static function rotatedFits(): iterable
    {
        // rotated.jpg: stored 40x30, EXIF 6, displayed 30x40
        yield 'cover 12x12' => ['cover', 12, 'cover', 12, 12];
        yield 'contain 12x12 → 9x12' => ['contain', 12, 'contain', 9, 12];
        yield 'scale-down 1200 keeps the source size' => ['scale-down', null, 'scale-down', 30, 40];
        yield 'scale-down 12x12 → 9x12' => ['scale-down', 12, 'scale-down', 9, 12];
    }

    #[DataProvider('rotatedFits')]
    public function testFitBoxIsSwappedForQuarterTurnSources(string $label, ?int $height, string $fit, int $expectedWidth, int $expectedHeight): void
    {
        $output = $this->tmpPath('png');
        $width = null === $height ? 1200 : 12;

        $this->processor->process(__DIR__.'/../Fixtures/rotated.jpg', $output, $width, $height, $fit, 'png', 100);

        $size = getimagesize($output);
        self::assertNotFalse($size);
        self::assertSame([$expectedWidth, $expectedHeight], [$size[0], $size[1]], $label);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function wideSources(): iterable
    {
        yield '1408x848' => [1408, 848];
        yield '1920x40' => [1920, 40];
    }

    private function renderSize(string $format, int $quality, bool $lossless = false): int
    {
        $output = $this->tmpPath($format);

        $this->processor->process(
            self::FIXTURE,
            $output,
            300,
            null,
            null,
            $format,
            $quality,
            null,
            $lossless,
        );

        $size = filesize($output);
        self::assertNotFalse($size);
        self::assertGreaterThan(0, $size);

        return $size;
    }

    private function tmpPath(string $format): string
    {
        $path = tempnam(sys_get_temp_dir(), 'imgproc_').'.'.$format;
        $this->tmpFiles[] = $path;

        return $path;
    }

    /**
     * AVIF read support does not imply encode support. CI without libheif-plugin-aomenc can
     * read AVIF but not write it — probe with a real encode and skip when it fails.
     */
    private function requireAvifEncoder(): void
    {
        if (!\in_array('AVIF', \Imagick::queryFormats('AVIF'), true)) {
            self::markTestSkipped('Imagick has no AVIF support.');
        }

        try {
            $probe = new \Imagick();
            $probe->newImage(2, 2, 'red');
            $probe->setImageFormat('AVIF');
            $blob = $probe->getImagesBlob();
            $probe->clear();

            if ('' === $blob) {
                self::markTestSkipped('AVIF encoder produced no output (no AV1 encoder available).');
            }
        } catch (\ImagickException $e) {
            self::markTestSkipped('AVIF encoder unavailable: '.$e->getMessage());
        }
    }
}
