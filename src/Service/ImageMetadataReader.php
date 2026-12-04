<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Service;

use IdSign\ImageBundle\Cache\CacheStorageInterface;
use IdSign\ImageBundle\Source\ImageSourceInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

class ImageMetadataReader implements ResetInterface
{
    /** @var array<string, array{width: int, height: int}> */
    private array $cache = [];

    public function __construct(
        private readonly ImageSourceInterface $imageSource,
        private readonly SourceSizeValidator $sourceSizeValidator,
        private readonly CacheStorageInterface $cacheStorage,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Get the dimensions of a source image.
     *
     * @return array{width: int, height: int}
     */
    public function getDimensions(string $src): array
    {
        if (isset($this->cache[$src])) {
            return $this->cache[$src];
        }

        $cachePath = $src.'/meta.json';
        $dimensions = $this->readCache($cachePath);

        if (null === $dimensions) {
            // Not written to disk, so a source uploaded later is picked up after reset().
            if (!$this->imageSource->exists($src)) {
                return $this->cache[$src] = ['width' => 0, 'height' => 0];
            }

            try {
                $dimensions = $this->readDimensions($src);
            } catch (UnreadableSourceException $e) {
                // The header read fine, the full read of a WebP with EXIF failed (a damaged body, a resource limit):
                // expensive to repeat on every render, perhaps passing — marked broken for a while, like a
                // placeholder (PlaceholderCache::BROKEN_RETRY_SECONDS).
                $this->logger?->warning('The source image "{src}" cannot be read, it is rendered without dimensions: {message}', [
                    'src' => $src,
                    'message' => $e->getPrevious()?->getMessage() ?? $e->getMessage(),
                    'exception' => $e,
                ]);
                $this->writeCache($src, $cachePath, json_encode(['broken' => true], \JSON_THROW_ON_ERROR));

                return $this->cache[$src] = ['width' => 0, 'height' => 0];
            } catch (SourceTooLargeException) {
                // Like a missing source: the page renders without height, the image URL answers 413.
                return $this->cache[$src] = ['width' => 0, 'height' => 0];
            } catch (\ImagickException $e) {
                // A broken source (text with an image extension, a JPEG cut before its scan data) fails in
                // pingImage(), i.e. on the header: like a missing source, the page renders without height and the
                // image URL fails in the controller. Kept in memory only, so a fixed file is picked up without
                // deleteBySource(); the next request reads the header again, which is cheap. Logged on every
                // render on purpose — a broken upload has to show up in the log.
                $this->logger?->warning('The source image "{src}" cannot be read, it is rendered without dimensions: {message}', [
                    'src' => $src,
                    'message' => $e->getMessage(),
                    'exception' => $e,
                ]);

                return $this->cache[$src] = ['width' => 0, 'height' => 0];
            }

            $this->writeCache($src, $cachePath, json_encode($dimensions, \JSON_THROW_ON_ERROR));
        }

        return $this->cache[$src] = $dimensions;
    }

    /**
     * Calculate proportional height for a given target width based on source aspect ratio.
     * Returns null if source dimensions cannot be determined.
     */
    public function calculateHeight(string $src, int $width): ?int
    {
        $dimensions = $this->getDimensions($src);

        if ($dimensions['width'] <= 0) {
            return null;
        }

        // At least 1 px like ImagickProcessor::proportionalHeight(): a 1200×1 separator at 400 px rounds to 0, which
        // would go into a signed URL (with a fit) that parse() rejects, and into <img height="0">.
        return max(1, (int) round($dimensions['height'] * $width / $dimensions['width']));
    }

    /**
     * Source dimensions when a scale-down output keeps the source size (mirrors ImagickProcessor::fitScaleDown()),
     * otherwise null. A null height means the box is unbounded vertically.
     *
     * @return array{width: int, height: int}|null
     */
    public function resolveScaleDownDimensions(string $src, int $width, ?int $height): ?array
    {
        $dimensions = $this->getDimensions($src);

        if ($dimensions['width'] <= 0 || $dimensions['width'] > $width) {
            return null;
        }

        if (null !== $height && $dimensions['height'] > $height) {
            return null;
        }

        return $dimensions;
    }

    public function reset(): void
    {
        $this->cache = [];
    }

    /**
     * Read without the storage's TTL: dimensions change only when the source file is replaced, and
     * that purges the whole source directory anyway. An invalid cache path ("..", empty segment) counts
     * as a miss; an empty/corrupt file is deleted and rewritten.
     *
     * @return array{width: int, height: int}|null
     */
    private function readCache(string $cachePath): ?array
    {
        try {
            $path = $this->cacheStorage->getAbsolutePath($cachePath);
        } catch (\InvalidArgumentException) {
            return null;
        }

        if (!is_file($path)) {
            return null;
        }

        // A purge may remove the file between is_file() and the read: a miss, not a warning (an ErrorException in debug).
        $content = @file_get_contents($path);
        if (false === $content) {
            return null;
        }

        $data = json_decode($content, true);

        if (\is_array($data) && true === ($data['broken'] ?? null)) {
            // Within the retry window: 0×0 without a read; after it a miss, one more attempt (overwritten). The age
            // past PHP's stat cache, see PlaceholderCache::readCache().
            clearstatcache(true, $path);
            $modified = @filemtime($path);

            return false !== $modified && time() - $modified < PlaceholderCache::BROKEN_RETRY_SECONDS ? ['width' => 0, 'height' => 0] : null;
        }

        $width = \is_array($data) ? $data['width'] ?? null : null;
        $height = \is_array($data) ? $data['height'] ?? null : null;

        if (!\is_int($width) || !\is_int($height)) {
            $this->cacheStorage->delete($cachePath);

            return null;
        }

        return ['width' => $width, 'height' => $height];
    }

    /**
     * Atomic through the storage (staged next to the target, then rename()): a concurrent reader never sees a
     * truncated file. Deliberately without the directory lock, which the controller holds for the whole encode of a
     * variant — a page render must not wait for that; two workers writing the same dimensions twice is harmless.
     */
    private function writeCache(string $src, string $cachePath, string $json): void
    {
        $staged = null;
        try {
            $staged = self::stage($json);
            $this->cacheStorage->write($cachePath, $staged);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            // An invalid path (a custom source accepting a path the cache refuses) costs a ping next time, not the page.
            // write() leaves the staged file behind when it fails before moving it: remove it, or one temp file per
            // image and render piles up.
            if (null !== $staged) {
                @unlink($staged);
            }

            // The dimensions are known; a cache that cannot be written (permissions, a full disk, a purge racing the
            // write) costs a ping on the next request, not the page.
            $this->logger?->warning('The dimensions of "{src}" could not be cached: {message}', [
                'src' => $src,
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * A temp file with $content for CacheStorageInterface::write(), which moves it into the cache.
     */
    private static function stage(string $content): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'id_sign_image_');
        if (false === $tmp || false === file_put_contents($tmp, $content)) {
            if (false !== $tmp) {
                @unlink($tmp);
            }

            throw new \RuntimeException('Failed to stage the image metadata for the cache.');
        }

        return $tmp;
    }

    /**
     * @return array{width: int, height: int}
     */
    private function readDimensions(string $src): array
    {
        $sourcePath = $this->imageSource->getAbsolutePath($src);
        $this->sourceSizeValidator->assertFits($sourcePath);

        $imagick = new \Imagick();

        try {
            // pingImage reads only the header — orders of magnitude faster than new Imagick($path),
            // which decodes the full pixel buffer just to learn the dimensions.
            $imagick->pingImage($sourcePath);
            $this->sourceSizeValidator->assertPingedFits($imagick, $sourcePath);

            // ImageMagick's WebP coder returns from ping before it reads the EXIF chunk, so the orientation is lost.
            if ('WEBP' === $imagick->getImageFormat() && self::hasWebpExifFlag($sourcePath)) {
                $imagick->clear();
                try {
                    $imagick->readImage($sourcePath.'[0]'); // first frame only, see ImagickProcessor
                } catch (\ImagickException $e) {
                    throw UnreadableSourceException::forSource($src, $e); // after the header: marked broken
                }
            }

            $width = $imagick->getImageWidth();
            $height = $imagick->getImageHeight();

            if (ExifOrientation::isQuarterTurn($imagick)) {
                [$width, $height] = [$height, $width];
            }

            return ['width' => $width, 'height' => $height];
        } finally {
            $imagick->clear();
        }
    }

    private static function hasWebpExifFlag(string $path): bool
    {
        // @: the source may be replaced or removed after the ping — false reads as "no EXIF flag"
        $header = (string) @file_get_contents($path, false, null, 0, 21);

        return 21 === \strlen($header) && 'VP8X' === substr($header, 12, 4) && 0 !== (\ord($header[20]) & 0x08);
    }
}
