<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Twig;

use IdSign\ImageBundle\Cache\CachePathResolver;
use IdSign\ImageBundle\Cache\LocalFilesystemCacheStorage;
use IdSign\ImageBundle\Service\FormatNegotiator;
use IdSign\ImageBundle\Service\ImageMetadataReader;
use IdSign\ImageBundle\Service\ImageUrlGenerator;
use IdSign\ImageBundle\Service\QualityResolver;
use IdSign\ImageBundle\Service\SourceSizeValidator;
use IdSign\ImageBundle\Service\UrlSigner;
use IdSign\ImageBundle\Source\LocalFilesystemSource;
use IdSign\ImageBundle\Twig\ImageUrlExtension;
use IdSign\ImageBundle\Twig\ImageUrlRuntime;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

class ImageUrlRuntimeTest extends TestCase
{
    private ImageUrlRuntime $extension;
    private RequestStack $requestStack;
    private ImageMetadataReader&\PHPUnit\Framework\MockObject\Stub $metadataReader;

    protected function setUp(): void
    {
        $signer = new UrlSigner('test-secret');
        $resolver = new CachePathResolver($signer);
        $negotiator = new FormatNegotiator(['avif', 'webp']);
        $generator = new ImageUrlGenerator($resolver, $negotiator, new QualityResolver(80), '/_image', 4096);

        $this->metadataReader = $this->createStub(ImageMetadataReader::class);
        $this->requestStack = new RequestStack();

        $this->extension = new ImageUrlRuntime(
            $generator,
            $this->metadataReader,
            $this->requestStack,
            null,
            false,
            false,
        );
    }

    public function testExplicitFormatIgnoresRequest(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT' => 'image/avif']);
        $this->requestStack->push($request);

        $url = $this->extension->imageUrl('photo.jpg', 800, format: 'webp');

        self::assertStringEndsWith('.webp', $url);
    }

    public function testNegotiatesFormatFromRequest(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT' => 'image/avif,image/webp']);
        $this->requestStack->push($request);

        $url = $this->extension->imageUrl('photo.jpg', 800);

        self::assertStringEndsWith('.avif', $url);
    }

    public function testFallsBackToWebpWithoutRequest(): void
    {
        $url = $this->extension->imageUrl('photo.jpg', 800);

        self::assertStringEndsWith('.webp', $url);
    }

    public function testWithoutRequestAndWithoutWebpConfiguredUsesTheSourceFallback(): void
    {
        $generator = new ImageUrlGenerator(new CachePathResolver(new UrlSigner('test-secret')), new FormatNegotiator(['avif']), new QualityResolver(80), '/_image', 4096);
        $extension = new ImageUrlRuntime($generator, $this->metadataReader, $this->requestStack, null, false, false);

        self::assertStringEndsWith('.jpeg', $extension->imageUrl('photo.jpg', 800));
    }

    public function testExplicitFormatTheControllerWouldNotServeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->extension->imageUrl('photo.jpg', 800, format: 'png');
    }

    public function testFallsBackToOriginalFormatWhenNoModernSupport(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT' => 'image/jpeg']);
        $this->requestStack->push($request);

        $url = $this->extension->imageUrl('photo.jpg', 800);

        self::assertStringEndsWith('.jpeg', $url);
    }

    public function testWatermarkProfile(): void
    {
        $url = $this->extension->imageUrl('photo.jpg', 800, format: 'webp', watermark: 'copyright');

        self::assertStringContainsString('_wm-copyright', $url);
    }

    public function testWatermarkFalseDisablesDefault(): void
    {
        $extension = new ImageUrlRuntime(
            $this->createUrlGenerator(),
            $this->metadataReader,
            $this->requestStack,
            'copyright',
            false,
            false,
        );

        $url = $extension->imageUrl('photo.jpg', 800, format: 'webp', watermark: false);

        self::assertStringNotContainsString('_wm-', $url);
    }

    public function testDefaultWatermarkAppliedWhenNull(): void
    {
        $extension = new ImageUrlRuntime(
            $this->createUrlGenerator(),
            $this->metadataReader,
            $this->requestStack,
            'copyright',
            false,
            false,
        );

        $url = $extension->imageUrl('photo.jpg', 800, format: 'webp');

        self::assertStringContainsString('_wm-copyright', $url);
    }

    public function testDefaultQualityUsedWhenNull(): void
    {
        $url1 = $this->extension->imageUrl('photo.jpg', 800, format: 'webp');
        $url2 = $this->extension->imageUrl('photo.jpg', 800, format: 'webp', quality: 80);

        self::assertSame($url1, $url2);
    }

    public function testExplicitQualityOverridesDefault(): void
    {
        $url1 = $this->extension->imageUrl('photo.jpg', 800, format: 'webp');
        $url2 = $this->extension->imageUrl('photo.jpg', 800, format: 'webp', quality: 50);

        self::assertNotSame($url1, $url2);
    }

    public function testNegotiatedFormatGetsItsConfiguredQuality(): void
    {
        $generator = new ImageUrlGenerator(new CachePathResolver(new UrlSigner('test-secret')), new FormatNegotiator(['avif', 'webp']), new QualityResolver(80, ['avif' => 50]), '/_image', 4096);
        $extension = new ImageUrlRuntime($generator, $this->metadataReader, $this->requestStack, null, false, false);
        $this->requestStack->push(Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT' => 'image/avif,image/webp']));

        self::assertStringEndsWith('_50.avif', $extension->imageUrl('photo.jpg', 800));
        self::assertStringEndsWith('_80.webp', $extension->imageUrl('photo.jpg', 800, format: 'webp'));
        self::assertStringEndsWith('_65.avif', $extension->imageUrl('photo.jpg', 800, quality: ['avif' => 65, 'webp' => 85]));
    }

    public function testUnknownFitThrowsBeforeReadingMetadata(): void
    {
        $metadataReader = $this->createMock(ImageMetadataReader::class);
        $metadataReader->expects($this->never())->method('calculateHeight');
        $extension = new ImageUrlRuntime($this->createUrlGenerator(), $metadataReader, $this->requestStack, null, true, false);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('fit must be cover, contain, scale-down');

        $extension->imageUrl('photo.jpg', 800, fit: 'none', format: 'webp');
    }

    public function testHeightBelowOneThrowsBeforeReadingMetadata(): void
    {
        $metadataReader = $this->createMock(ImageMetadataReader::class);
        $metadataReader->expects($this->never())->method('resolveScaleDownDimensions');
        $extension = new ImageUrlRuntime($this->createUrlGenerator(), $metadataReader, $this->requestStack, null, false, false);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('height must be at least 1');

        $extension->imageUrl('photo.jpg', 800, height: -1, fit: 'scale-down', format: 'webp');
    }

    public function testHeightAboveMaxWidthThrowsBeforeReadingMetadata(): void
    {
        $metadataReader = $this->createMock(ImageMetadataReader::class);
        $metadataReader->expects($this->never())->method('resolveScaleDownDimensions');
        $extension = new ImageUrlRuntime($this->createUrlGenerator(), $metadataReader, $this->requestStack, null, false, false);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('image_url() for src "photo.jpg": height must be at least 1 and at most id_sign_image.max_width (4096)');

        $extension->imageUrl('photo.jpg', 800, height: 4097, fit: 'scale-down', format: 'webp');
    }

    public function testInvalidQualityThrowsBeforeReadingMetadata(): void
    {
        $metadataReader = $this->createMock(ImageMetadataReader::class);
        $metadataReader->expects($this->never())->method('calculateHeight');
        $extension = new ImageUrlRuntime($this->createUrlGenerator(), $metadataReader, $this->requestStack, null, true, false);

        $this->expectException(\InvalidArgumentException::class);

        $extension->imageUrl('photo.jpg', 800, quality: 0, format: 'webp');
    }

    public function testAutoDimensionsCalculatesHeightWithFit(): void
    {
        $this->metadataReader->method('calculateHeight')
            ->willReturn(600);

        $url = $this->extension->imageUrl('photo.jpg', 800, fit: 'contain', autoDimensions: true, format: 'webp');

        self::assertStringContainsString('_600_', $url);
    }

    public function testAutoDimensionsWithoutFitDoesNotAffectUrl(): void
    {
        $this->metadataReader->method('calculateHeight')
            ->willReturn(600);

        $url = $this->extension->imageUrl('photo.jpg', 800, autoDimensions: true, format: 'webp');

        self::assertStringNotContainsString('_600_', $url);
    }

    public function testHeightWithoutFitDoesNotAffectUrl(): void
    {
        $url = $this->extension->imageUrl('photo.jpg', 800, height: 400, format: 'webp');

        self::assertStringNotContainsString('_400_', $url);
    }

    public function testHeightWithFitAffectsUrl(): void
    {
        $url = $this->extension->imageUrl('photo.jpg', 800, height: 400, fit: 'cover', format: 'webp');

        self::assertStringContainsString('_400_', $url);
    }

    public function testAutoDimensionsSkippedWhenHeightProvided(): void
    {
        $metadataReader = $this->createMock(ImageMetadataReader::class);
        $metadataReader->expects(self::never())->method('calculateHeight');

        $extension = new ImageUrlRuntime(
            $this->createUrlGenerator(),
            $metadataReader,
            $this->requestStack,
            null,
            false,
            false,
        );

        $url = $extension->imageUrl('photo.jpg', 800, height: 400, fit: 'contain', autoDimensions: true, format: 'webp');

        self::assertStringContainsString('_400_', $url);
    }

    public function testAutoDimensionsSkippedForSvg(): void
    {
        $metadataReader = $this->createMock(ImageMetadataReader::class);
        $metadataReader->expects(self::never())->method('calculateHeight');

        $extension = new ImageUrlRuntime(
            $this->createUrlGenerator(),
            $metadataReader,
            $this->requestStack,
            null,
            true,
            false,
        );

        $url = $extension->imageUrl('icons/logo.svg', 120, format: 'webp');

        self::assertSame('/_image/icons/logo.svg', $url, 'an SVG gets the passthrough URL, like <twig:Image>');
    }

    public function testAutoDimensionsWithMissingSourceKeepsAutoHeight(): void
    {
        $cacheDir = sys_get_temp_dir().'/id_sign_image_url_test_'.uniqid();
        $extension = new ImageUrlRuntime(
            $this->createUrlGenerator(),
            new ImageMetadataReader(new LocalFilesystemSource(__DIR__.'/../Fixtures'), new SourceSizeValidator(0), new LocalFilesystemCacheStorage($cacheDir, 3600, null, 0o770)),
            $this->requestStack,
            null,
            false,
            false,
        );

        $url = $extension->imageUrl('missing.jpg', 800, autoDimensions: true, format: 'webp');

        self::assertStringContainsString('_800_auto_', $url);
        self::assertDirectoryDoesNotExist($cacheDir);
    }

    public function testGlobalAutoDimensionsRespected(): void
    {
        $extension = new ImageUrlRuntime(
            $this->createUrlGenerator(),
            $this->metadataReader,
            $this->requestStack,
            null,
            true,
            false,
        );

        $this->metadataReader->method('calculateHeight')
            ->willReturn(600);

        $url = $extension->imageUrl('photo.jpg', 800, fit: 'contain', format: 'webp');

        self::assertStringContainsString('_600_', $url);
    }

    public function testImageUrlThrowsWhenWidthIsZero(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->extension->imageUrl('photo.jpg', 0);
    }

    public function testImageUrlThrowsWhenWidthExceedsMaxWidth(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max_width');

        $this->extension->imageUrl('photo.jpg', 10_000);
    }

    public function testLosslessParameterAddsLosslessSegment(): void
    {
        $url = $this->extension->imageUrl('icon.png', 800, format: 'webp', lossless: true);

        self::assertStringContainsString('_lossless', $url);
    }

    public function testLosslessFalseDoesNotAddSegment(): void
    {
        $url = $this->extension->imageUrl('photo.jpg', 800, format: 'webp', lossless: false);

        self::assertStringNotContainsString('_lossless', $url);
    }

    public function testGlobalLosslessAppliesWhenParamIsNull(): void
    {
        $extension = new ImageUrlRuntime(
            $this->createUrlGenerator(),
            $this->metadataReader,
            $this->requestStack,
            null,
            false,
            true, // global lossless on
        );

        $url = $extension->imageUrl('icon.png', 800, format: 'webp');

        self::assertStringContainsString('_lossless', $url);
    }

    public function testLosslessParameterOverridesGlobal(): void
    {
        $extension = new ImageUrlRuntime(
            $this->createUrlGenerator(),
            $this->metadataReader,
            $this->requestStack,
            null,
            false,
            true, // global lossless on
        );

        $url = $extension->imageUrl('icon.png', 800, format: 'webp', lossless: false);

        self::assertStringNotContainsString('_lossless', $url);
    }

    public function testScaleDownUsesSourceDimensionsWhenSourceFits(): void
    {
        $this->metadataReader->method('resolveScaleDownDimensions')
            ->willReturn(['width' => 100, 'height' => 75]);

        $url = $this->extension->imageUrl('photo.jpg', 800, fit: 'scale-down', format: 'webp');

        self::assertStringContainsString('_100_75_scale-down', $url);
    }

    public function testScaleDownKeepsRequestedWidthWhenSourceDoesNotFit(): void
    {
        $this->metadataReader->method('resolveScaleDownDimensions')->willReturn(null);

        $url = $this->extension->imageUrl('photo.jpg', 800, fit: 'scale-down', format: 'webp');

        self::assertStringContainsString('_800_auto_scale-down', $url);
    }

    public function testOtherFitDoesNotResolveScaleDownDimensions(): void
    {
        $url = $this->createExtensionNeverResolvingScaleDown()->imageUrl('photo.jpg', 800, fit: 'cover', format: 'webp');

        self::assertStringContainsString('_800_', $url);
    }

    public function testSvgDoesNotResolveScaleDownDimensions(): void
    {
        $url = $this->createExtensionNeverResolvingScaleDown()->imageUrl('icons/logo.svg', 120, fit: 'scale-down', format: 'webp');

        self::assertStringStartsWith('/_image/', $url);
    }

    private function createExtensionNeverResolvingScaleDown(): ImageUrlRuntime
    {
        $metadataReader = $this->createMock(ImageMetadataReader::class);
        $metadataReader->expects(self::never())->method('resolveScaleDownDimensions');

        return new ImageUrlRuntime(
            $this->createUrlGenerator(),
            $metadataReader,
            $this->requestStack,
            null,
            false,
            false,
        );
    }

    private function createUrlGenerator(): ImageUrlGenerator
    {
        $signer = new UrlSigner('test-secret');
        $resolver = new CachePathResolver($signer);
        $negotiator = new FormatNegotiator(['avif', 'webp']);

        return new ImageUrlGenerator($resolver, $negotiator, new QualityResolver(80), '/_image', 4096);
    }

    public function testDefaultSourcePrefixYieldsTheSameUrlAsNoPrefix(): void
    {
        self::assertSame(
            $this->extension->imageUrl('uploads/photo.jpg', 800, format: 'webp'),
            $this->extension->imageUrl('@default/uploads/photo.jpg', 800, format: 'webp'),
        );
    }

    public function testDefaultSourcePrefixIsStrippedBeforeMetadataLookup(): void
    {
        $signer = new UrlSigner('test-secret');
        $resolver = new CachePathResolver($signer);
        $metadataReader = $this->createMock(ImageMetadataReader::class);
        $metadataReader->expects($this->once())
            ->method('calculateHeight')
            ->with('uploads/photo.jpg', 800)
            ->willReturn(600);

        $extension = new ImageUrlRuntime(
            new ImageUrlGenerator($resolver, new FormatNegotiator(['avif', 'webp']), new QualityResolver(80), '/_image', 4096),
            $metadataReader,
            new RequestStack(),
            null,
            true,
            false,
        );

        $url = $extension->imageUrl('@default/uploads/photo.jpg', 800, fit: 'cover', format: 'webp');

        self::assertStringStartsWith('/_image/uploads/photo.jpg/', $url);
        self::assertStringContainsString('_800_600_cover_80.webp', $url);
    }

    public function testNamedSourcePrefixIsPartOfTheUrl(): void
    {
        $url = $this->extension->imageUrl('@reference/uploads/photo.jpg', 800, format: 'webp');

        self::assertStringStartsWith('/_image/%40reference/uploads/photo.jpg/', $url);
    }

    /**
     * The extension declares image_url() on the runtime, so Twig builds the services only when it is called.
     */
    public function testExtensionDeclaresTheFunctionOnTheRuntime(): void
    {
        $functions = (new ImageUrlExtension())->getFunctions();

        self::assertCount(1, $functions);
        self::assertSame('image_url', $functions[0]->getName());
        self::assertSame([ImageUrlRuntime::class, 'imageUrl'], $functions[0]->getCallable());
    }
}
