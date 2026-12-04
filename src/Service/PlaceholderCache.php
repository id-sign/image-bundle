<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Service;

use IdSign\ImageBundle\Cache\CacheStorageInterface;
use IdSign\ImageBundle\Source\ImageSourceInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What the bundle does around PlaceholderGeneratorInterface, the same for every generator: the source must exist and
 * fit max_source_bytes / max_source_pixels before the generator runs, the result is cached in
 * {src}/placeholder-{key}.txt (a data URI, or NONE for "no placeholder") and read without the storage's TTL, and the
 * data URI is built and checked by Placeholder only. Not an extension point: change placeholders through the
 * generator.
 *
 * @internal
 */
final class PlaceholderCache implements ResetInterface
{
    /**
     * Content of a cache file for a source that gets no placeholder.
     */
    public const NONE = 'none';

    private const KEY_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._-';

    /** @var array<string, Placeholder|null> */
    private array $memo = [];

    public function __construct(
        private readonly PlaceholderGeneratorInterface $generator,
        private readonly ImageSourceInterface $imageSource,
        private readonly SourceSizeValidator $sourceSizeValidator,
        private readonly CacheStorageInterface $cacheStorage,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function get(string $src): ?Placeholder
    {
        if (\array_key_exists($src, $this->memo)) {
            return $this->memo[$src];
        }

        $cachePath = $src.'/placeholder-'.$this->cacheKey().'.txt';
        $cached = $this->readCache($cachePath);
        if (false !== $cached) {
            return $this->memo[$src] = $cached;
        }

        // The cases below are kept in memory only, so a source uploaded, fixed or shrunk later is picked up on the next
        // request: a missing source, one above the limits, one whose header cannot be read.
        if (!$this->imageSource->exists($src)) {
            return $this->memo[$src] = null;
        }

        try {
            $this->assertSourceFits($src);
            $placeholder = $this->generator->generate($src);
        } catch (SourceTooLargeException) {
            return $this->memo[$src] = null;
        } catch (UnreadableSourceException $e) {
            // Logged on every render that shows it, on purpose: a broken upload has to show up in the log.
            $this->logger?->warning('The source image "{src}" cannot be read, it is rendered without a placeholder: {message}', [
                'src' => $src,
                'message' => $e->getPrevious()?->getMessage() ?? $e->getMessage(),
                'exception' => $e,
            ]);

            return $this->memo[$src] = null;
        }

        // Atomic through the storage (staged next to the target, then rename()). Without the directory lock, which the
        // controller holds for the whole encode of a variant — a page render must not wait for that.
        $this->cacheStorage->write($cachePath, self::stage($placeholder?->getDataUri() ?? self::NONE));

        return $this->memo[$src] = $placeholder;
    }

    public function reset(): void
    {
        $this->memo = [];
    }

    private function cacheKey(): string
    {
        $key = $this->generator->getCacheKey();
        $length = \strlen($key);

        if ($length < 1 || $length > 64 || strspn($key, self::KEY_ALPHABET) !== $length) {
            throw new \LogicException(\sprintf('%s::getCacheKey() must return 1-64 characters from [A-Za-z0-9._-], got "%s".', $this->generator::class, $key));
        }

        return $key;
    }

    /**
     * The limits hold for every generator, checked from the header before it decodes anything (see
     * SourceSizeValidator). A header ImageMagick cannot read is a temporary failure like in the default generator.
     *
     * @throws SourceTooLargeException
     * @throws UnreadableSourceException
     */
    private function assertSourceFits(string $src): void
    {
        $sourcePath = $this->imageSource->getAbsolutePath($src);
        $this->sourceSizeValidator->assertFits($sourcePath);

        $imagick = new \Imagick();
        try {
            $imagick->pingImage($sourcePath);
            $this->sourceSizeValidator->assertPingedFits($imagick, $sourcePath);
        } catch (\ImagickException $e) {
            throw UnreadableSourceException::forSource($src, $e);
        } finally {
            $imagick->clear();
        }
    }

    /**
     * @return Placeholder|false|null false = miss (no file, an invalid path, or content that is neither NONE nor a
     *                                valid data URI — deleted, then generated again)
     */
    private function readCache(string $cachePath): Placeholder|false|null
    {
        try {
            $path = $this->cacheStorage->getAbsolutePath($cachePath);
        } catch (\InvalidArgumentException) {
            return false;
        }

        if (!is_file($path)) {
            return false;
        }

        $content = (string) file_get_contents($path);
        if (self::NONE === $content) {
            return null;
        }

        // As strict as when the bundle builds it: a corrupt or planted file cannot leave url("…") either.
        try {
            return Placeholder::fromDataUri($content);
        } catch (\InvalidArgumentException) {
            $this->cacheStorage->delete($cachePath);

            return false;
        }
    }

    /**
     * A temp file with $content for CacheStorageInterface::write(), which moves it into the cache.
     */
    private static function stage(string $content): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'id_sign_image_');
        if (false === $tmp || false === file_put_contents($tmp, $content)) {
            throw new \RuntimeException('Failed to stage the placeholder for the cache.');
        }

        return $tmp;
    }
}
