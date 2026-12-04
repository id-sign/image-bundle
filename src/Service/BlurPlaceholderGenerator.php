<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Service;

use IdSign\ImageBundle\Source\ImageSourceInterface;
use Psr\Log\LoggerInterface;

/**
 * The default placeholder: the source shrunk to blur.size px on its longer side, enlarged 4× with a Gaussian filter and
 * blurred, as a JPEG (4:4:4). The blur is in the bitmap, so the browser only stretches it as a background — no CSS
 * filter, no script; an opaque image covers it once loaded.
 *
 * A source with transparent pixels gets no placeholder (it would show through), unless blur.transparent is on — then
 * the application removes the background after load with its own script.
 */
final class BlurPlaceholderGenerator implements PlaceholderGeneratorInterface
{
    /**
     * Raised with every change of the output for the same settings (filter, sigma, format): part of the cache key.
     */
    private const ENCODING_VERSION = 'v1';

    /**
     * The bitmap is the sample enlarged this many times; the sigma scales with it (3 for a 40 px bitmap).
     */
    private const SCALE = 4;

    public function __construct(
        private readonly ImageSourceInterface $imageSource,
        private readonly int $blurSize,
        private readonly int $blurQuality,
        private readonly bool $blurTransparent = false,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function getCacheKey(): string
    {
        return self::ENCODING_VERSION.'-'.$this->blurSize.'-'.$this->blurQuality.($this->blurTransparent ? '-t' : '');
    }

    public function generate(string $src): ?Placeholder
    {
        $sourcePath = $this->imageSource->getAbsolutePath($src);
        $imagick = new \Imagick();

        try {
            // The cache around the generator has pinged already (pixel limit); repeated here, at ~0.04 ms on a cache
            // miss, so that a direct call keeps the contract: a broken header is temporary, nothing to cache.
            try {
                $imagick->pingImage($sourcePath);
            } catch (\ImagickException $e) {
                throw UnreadableSourceException::forSource($src, $e);
            }
            $imagick->clear();

            // libjpeg scales by 1/2, 1/4 or 1/8 while decoding when the hint allows; ignored by other formats.
            $hint = $this->blurSize * 8;
            $imagick->setOption('jpeg:size', $hint.'x'.$hint);

            try {
                $imagick->readImage($sourcePath.'[0]'); // first frame only, see ImagickProcessor
            } catch (\ImagickException $e) {
                // The header was fine, the body is not — a PNG cut in half, or a passing failure that ImageMagick may
                // report with the same codes (a read error on a network filesystem, a resource limit of policy.xml).
                // The cache marks the source BROKEN for a while and tries again: not decoded on every render, not lost
                // for good.
                throw UnreadableSourceException::forSource($src, $e);
            }

            ColorProfile::tagFromExif($imagick);
            // The EXIF rotation runs on the 10 px sample, not on the decoded source (~136 ms for a 24 MP PNG/WebP/HEIC,
            // as in ImagickProcessor): the box below is square and opacity does not depend on rotation, so the result
            // is the same.
            $orientation = $imagick->getImageOrientation();

            // On the fully decoded source: small transparent corners average away in a 10 px sample. IsImageOpaque()
            // returns at once for an image without alpha and stops at the first transparent pixel otherwise; IM 6
            // answers "true", IM 7 "True". getImageAlphaChannel() is true for an opaque RGBA PNG too. Unknown (false)
            // counts as transparent: a missing placeholder is harmless, one showing through is not.
            if (!$this->blurTransparent) {
                $opaque = $imagick->identifyFormat('%[opaque]');
                if (false === $opaque || 0 !== strcasecmp($opaque, 'true')) {
                    return null;
                }
            }

            // The longer side: a tall screenshot or infographic would otherwise blow the bitmap (and the HTML) up.
            $imagick->thumbnailImage($this->blurSize, $this->blurSize, true);
            ExifOrientation::applyOrientation($imagick, $orientation);
            // Cheaper on the sample than on the enlarged bitmap; thumbnailImage() keeps the ICC profile.
            ColorProfile::normalizeToSrgb($imagick, $this->logger);

            if ($this->blurTransparent && $imagick->getImageAlphaChannel()) {
                // JPEG has no alpha: flatten onto white rather than onto whatever colour the transparent pixels hold.
                $imagick->setImageBackgroundColor('white');
                $imagick->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
            }

            // Exact dimensions (no bestfit), a Gaussian filter — ImageMagick's default (Mitchell/Lanczos) leaves a grid.
            $imagick->resizeImage($imagick->getImageWidth() * self::SCALE, $imagick->getImageHeight() * self::SCALE, \Imagick::FILTER_GAUSSIAN, 1);
            // Without "edge" the blur pulls in black or transparent pixels from outside: dark, fading borders.
            $imagick->setImageVirtualPixelMethod(\Imagick::VIRTUALPIXELMETHOD_EDGE);
            $imagick->blurImage(0, 0.3 * $this->blurSize);

            $imagick->stripImage();
            $imagick->setImageFormat('JPEG');
            $imagick->setImageCompressionQuality($this->blurQuality);
            // 4:4:4: subsampled chroma stretched ~25× shows as colour blocks.
            $imagick->setSamplingFactors(['1x1', '1x1', '1x1']);
            $blob = $imagick->getImageBlob();
        } finally {
            $imagick->clear();
        }

        return Placeholder::fromBinary('image/jpeg', $blob);
    }
}
