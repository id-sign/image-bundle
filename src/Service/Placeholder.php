<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Service;

/**
 * A placeholder image as a data URI, checked when it is created: a MIME type from MIME_TYPES and a base64 body. That is
 * what makes it safe inside an inline style — url(…) cannot be left from a body of [A-Za-z0-9+/=], whatever produced
 * it. There is no public constructor; every instance passes the check. A generator returns fromBinary() (the bundle
 * encodes), the cache reads fromDataUri().
 */
final class Placeholder implements \Stringable
{
    public const MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif', 'image/svg+xml'];

    private const BASE64_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';

    private function __construct(
        private readonly string $dataUri,
        private readonly string $mimeType,
    ) {
    }

    /**
     * @param string $mimeType one of MIME_TYPES
     * @param string $data     the image file (binary), e.g. a JPEG
     *
     * @throws \InvalidArgumentException for a type outside MIME_TYPES or empty data
     */
    public static function fromBinary(string $mimeType, string $data): self
    {
        if (!\in_array($mimeType, self::MIME_TYPES, true)) {
            throw new \InvalidArgumentException(\sprintf('A placeholder must be of type %s, got "%s".', implode(', ', self::MIME_TYPES), self::excerpt($mimeType)));
        }

        if ('' === $data) {
            throw new \InvalidArgumentException('A placeholder cannot be empty; return null for "no placeholder".');
        }

        return new self('data:'.$mimeType.';base64,'.base64_encode($data), $mimeType);
    }

    /**
     * @throws \InvalidArgumentException when the text is not data:{type from MIME_TYPES};base64,{base64}
     */
    public static function fromDataUri(string $dataUri): self
    {
        $marker = strpos($dataUri, ';base64,');
        $mimeType = str_starts_with($dataUri, 'data:') && false !== $marker ? substr($dataUri, 5, $marker - 5) : '';

        if (!\in_array($mimeType, self::MIME_TYPES, true)) {
            throw new \InvalidArgumentException(\sprintf('A placeholder must be a data URI of type %s, got "%s".', implode(', ', self::MIME_TYPES), self::excerpt($dataUri)));
        }

        // strspn, not a regular expression: a long body runs into pcre.backtrack_limit without JIT, and a false from
        // preg_match() would read as "invalid" on every render.
        $body = substr($dataUri, (int) $marker + 8);
        $data = rtrim($body, '=');
        $length = \strlen($body);
        if (0 === $length || 0 !== $length % 4 || $length - \strlen($data) > 2 || strspn($data, self::BASE64_ALPHABET) !== \strlen($data)) {
            throw new \InvalidArgumentException(\sprintf('The body of a placeholder data URI must be base64, got "%s".', self::excerpt($dataUri)));
        }

        return new self($dataUri, $mimeType);
    }

    public function getDataUri(): string
    {
        return $this->dataUri;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function __toString(): string
    {
        return $this->dataUri;
    }

    private static function excerpt(string $text): string
    {
        return \strlen($text) > 60 ? substr($text, 0, 60).'…' : $text;
    }
}
