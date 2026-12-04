<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Service;

/**
 * Makes the placeholder of a source image. The bundle wraps it: it checks that the source exists and fits
 * max_source_bytes / max_source_pixels before calling generate(), caches the result next to the variants
 * ({src}/placeholder-{getCacheKey()}.txt, read without TTL) and builds the data URI. Point the service alias of this
 * interface to your own implementation, or decorate it, to change the placeholders of the component,
 * image_attributes() and image_placeholder() alike.
 *
 * The result goes into the HTML of every page that shows the image: keep it small (a few hundred bytes).
 */
interface PlaceholderGeneratorInterface
{
    /**
     * @param string $src source path as given to <twig:Image> (normalized, "@name/" prefix included); resolve it
     *                    through ImageSourceInterface
     *
     * @return Placeholder|null null = this source gets no placeholder; cached like a placeholder, so the source is not
     *                          read again until the cache is purged or deleteBySource() runs
     *
     * @throws UnreadableSourceException when the source cannot be read (a damaged file, a read error, a resource
     *                                   limit): the page renders without a placeholder, a warning is logged and the
     *                                   source is cached as "broken" for PlaceholderCache::BROKEN_RETRY_SECONDS, then
     *                                   tried again. Any other exception (a bug in a generator) reaches the page.
     * @throws \ImagickException         the same as UnreadableSourceException
     * @throws SourceTooLargeException   like a source above the limits: nothing is cached
     */
    public function generate(string $src): ?Placeholder;

    /**
     * Identifies what generate() produces: part of the cache file name, so a new key makes every placeholder be
     * generated again without a purge. Change it whenever the output changes (encoding, settings). 1-64 characters
     * from [A-Za-z0-9._-].
     */
    public function getCacheKey(): string;
}
