<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Service;

/**
 * The source exists but cannot be read — typically a header ImageMagick does not understand (text saved with an image
 * extension, a file cut off before its image data) or a body that fails to decode after a good header.
 *
 * How long it counts depends on where it is thrown. From PlaceholderCache's own header ping it is kept in memory only,
 * so a fixed file is picked up on the next request. From a PlaceholderGeneratorInterface::generate() — after that ping
 * passed — the cache writes "broken": no placeholder and no new attempt for PlaceholderCache::BROKEN_RETRY_SECONDS.
 * ImageMetadataReader writes {"broken":true} to meta.json for the same time when the full read of a WebP with EXIF
 * fails.
 */
final class UnreadableSourceException extends \RuntimeException
{
    public static function forSource(string $src, \Throwable $previous): self
    {
        return new self(\sprintf('The source image "%s" cannot be read: %s', $src, $previous->getMessage()), 0, $previous);
    }
}
