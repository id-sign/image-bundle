<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Service;

/**
 * The source exists but cannot be read for now — typically a header ImageMagick does not understand (text saved with an
 * image extension, a file cut off before its image data). Kept in memory only, like a missing source, so a fixed file
 * is picked up on the next request.
 */
final class UnreadableSourceException extends \RuntimeException
{
    public static function forSource(string $src, \Throwable $previous): self
    {
        return new self(\sprintf('The source image "%s" cannot be read: %s', $src, $previous->getMessage()), 0, $previous);
    }
}
