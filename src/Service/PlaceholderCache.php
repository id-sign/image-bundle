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
 * {src}/placeholder-{key}.txt (a data URI, NONE for "no placeholder", or BROKEN for a source that failed — retried
 * after BROKEN_RETRY_SECONDS) and read without the storage's TTL, and the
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

    /**
     * Content of a cache file for a source the generator failed on after its header read fine (a damaged body, a
     * resource limit of policy.xml, a read error): no placeholder for BROKEN_RETRY_SECONDS, then one more attempt. Not
     * decoded on every render, not lost for good to a passing failure — and findable in the cache
     * (grep -rlx broken --include='placeholder-*.txt' <cache.path>).
     */
    public const BROKEN = 'broken';

    public const BROKEN_RETRY_SECONDS = 600;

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

        // A placeholder that cannot be cached would be decoded again on every render of every page that shows it.
        // Catches a cache directory with wrong permissions (the usual deployment mistake); a full disk still fails
        // only at the write.
        if (!$this->isCacheWritable($cachePath)) {
            $this->logger?->warning('The placeholder of "{src}" cannot be cached (the cache directory is not writable, or the cache refuses the path), it is rendered without one.', ['src' => $src]);

            return $this->memo[$src] = null;
        }

        // Resolved once for the lock and the limits: a custom source may do work here (the generator resolves it once
        // more, it gets only $src). The lock assumes the same path for the same source on every call.
        $sourcePath = $this->imageSource->getAbsolutePath($src);

        // One worker per source generates; the others render this page without the placeholder instead of decoding
        // the same source in parallel (all placeholders are missing at once after a deploy that changes the key).
        $lock = $this->tryLock($sourcePath);
        if (false === $lock) {
            return $this->memo[$src] = null;
        }

        try {
            // Another worker may have finished while this one checked the source.
            $cached = $this->readCache($cachePath);
            if (false !== $cached) {
                return $this->memo[$src] = $cached;
            }

            return $this->memo[$src] = $this->generate($src, $sourcePath, $cachePath);
        } finally {
            if (null !== $lock) {
                [$handle, $path] = $lock;
                @unlink($path);
                flock($handle, \LOCK_UN);
                fclose($handle);
            }
        }
    }

    public function reset(): void
    {
        $this->memo = [];
    }

    private function generate(string $src, string $sourcePath, string $cachePath): ?Placeholder
    {
        try {
            $this->assertSourceFits($src, $sourcePath);
        } catch (SourceTooLargeException) {
            return null;
        } catch (UnreadableSourceException $e) {
            // The header cannot be read: cheap to check again, so memory only — a fixed file is picked up on the next
            // request. Logged on every render that shows it, on purpose: a broken upload has to show up in the log.
            $this->warnUnreadable($src, $e);

            return null;
        }

        try {
            $placeholder = $this->generator->generate($src);
        } catch (SourceTooLargeException) {
            return null;
        } catch (UnreadableSourceException|\ImagickException $e) {
            // A placeholder is decoration: a failure after the header read fine — a damaged body, a resource limit, an
            // unusual profile — renders the page without one. Expensive to repeat, perhaps passing, so BROKEN is
            // cached for a while: decoded once per BROKEN_RETRY_SECONDS, logged as often. Other exceptions of a
            // generator are bugs and reach the page.
            $this->warnUnreadable($src, $e);
            $this->writeCache($src, $cachePath, self::BROKEN);

            return null;
        }

        $this->writeCache($src, $cachePath, $placeholder?->getDataUri() ?? self::NONE);

        return $placeholder;
    }

    private function warnUnreadable(string $src, \Exception $e): void
    {
        $this->logger?->warning('The source image "{src}" cannot be read, it is rendered without a placeholder: {message}', [
            'src' => $src,
            'message' => $e instanceof UnreadableSourceException ? ($e->getPrevious()?->getMessage() ?? $e->getMessage()) : $e->getMessage(),
            'exception' => $e,
        ]);
    }

    private function writeCache(string $src, string $cachePath, string $content): void
    {
        // Atomic through the storage (staged next to the target, then rename()). Without the directory lock, which the
        // controller holds for the whole encode of a variant — a page render must not wait for that.
        $staged = null;
        try {
            $staged = self::stage($content);
            $this->cacheStorage->write($cachePath, $staged);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            // write() leaves the staged file behind when it fails before moving it (the directory cannot be created):
            // one temp file per image and render would pile up.
            if (null !== $staged) {
                @unlink($staged);
            }

            // Permissions, a full disk, a purge racing the write: the placeholder is known, the page keeps it.
            $this->logger?->warning('The placeholder of "{src}" could not be cached: {message}', [
                'src' => $src,
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * Whether the cache file could be created: the nearest existing directory on its path is writable. A few stat()
     * calls, on a cache miss only.
     */
    private function isCacheWritable(string $cachePath): bool
    {
        try {
            $dir = \dirname($this->cacheStorage->getAbsolutePath($cachePath));
        } catch (\InvalidArgumentException) {
            // A path the source accepts but the cache refuses (a custom source with laxer rules): nothing can be cached,
            // so nothing is generated.
            return false;
        }

        while (!is_dir($dir) && \dirname($dir) !== $dir) {
            $dir = \dirname($dir);
        }

        return is_writable($dir);
    }

    /**
     * A lock file in the system temp directory, named after the source: one per source, removed after use. Not a lock on
     * the source itself — on Windows and on SMB/CIFS mounts flock() is a mandatory lock that would keep ImageMagick (and
     * the controller encoding a variant) from reading the source. A process that opens the file just as the holder
     * removes it may lock an orphaned inode; the worst case is one decode twice. Named after the absolute path, so it
     * needs ImageSourceInterface::getAbsolutePath() to return the same path for a source every time — a custom source
     * that copies to a fresh temp file per call gets no mutual exclusion (generation still works).
     *
     * @internal public for the tests
     */
    public static function lockPath(string $absoluteSourcePath): string
    {
        return sys_get_temp_dir().'/id_sign_image_placeholder_'.sha1($absoluteSourcePath).'.lock';
    }

    /**
     * @return array{resource, string}|false|null the held lock and its path; false when another process holds it; null
     *                                            when there is no lock to take — then generate unlocked
     */
    private function tryLock(string $sourcePath): array|false|null
    {
        $path = self::lockPath($sourcePath);
        $handle = @fopen($path, 'c');
        if (false === $handle) {
            return null;
        }

        if (flock($handle, \LOCK_EX | \LOCK_NB, $wouldBlock)) {
            return [$handle, $path];
        }

        fclose($handle);

        return $wouldBlock ? false : null;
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
    private function assertSourceFits(string $src, string $sourcePath): void
    {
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
     * @return Placeholder|false|null false = miss (no file, an invalid path, BROKEN older than the retry window, or
     *                                content that is neither a marker nor a valid data URI — deleted, then generated
     *                                again)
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

        // A purge may remove the file between is_file() and the read: a miss, not a warning (an ErrorException in debug).
        $content = @file_get_contents($path);
        if (false === $content) {
            return false;
        }

        if (self::NONE === $content) {
            return null;
        }

        if (self::BROKEN === $content) {
            // Within the retry window: no placeholder, no decode. After it: a miss, one more attempt (overwritten).
            // is_file() above may have answered from PHP's stat cache, which outlives a request in worker mode (and
            // PHP 8.2 keeps it across a touch()): the age must come from the file.
            clearstatcache(true, $path);
            $modified = @filemtime($path);

            return false !== $modified && time() - $modified < self::BROKEN_RETRY_SECONDS ? null : false;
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
            if (false !== $tmp) {
                @unlink($tmp);
            }

            throw new \RuntimeException('Failed to stage the placeholder for the cache.');
        }

        return $tmp;
    }
}
