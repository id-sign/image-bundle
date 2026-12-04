<?php

declare(strict_types=1);

namespace IdSign\ImageBundle\Tests\Service;

use IdSign\ImageBundle\Service\Placeholder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PlaceholderTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validProvider(): iterable
    {
        yield 'jpeg' => ['data:image/jpeg;base64,/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAEB', 'image/jpeg'];
        yield 'png, one padding' => ['data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAE=', 'image/png'];
        yield 'gif, two paddings' => ['data:image/gif;base64,R0lGODlhAQ==', 'image/gif'];
        yield 'webp' => ['data:image/webp;base64,UklGRhoAAABXRUJQ', 'image/webp'];
        yield 'avif' => ['data:image/avif;base64,AAAAHGZ0eXBhdmlm', 'image/avif'];
        yield 'svg' => ['data:image/svg+xml;base64,PHN2Zy8+', 'image/svg+xml'];
    }

    #[DataProvider('validProvider')]
    public function testFromDataUriKeepsTheDataUriUnchanged(string $dataUri, string $mimeType): void
    {
        $placeholder = Placeholder::fromDataUri($dataUri);

        self::assertSame($dataUri, $placeholder->getDataUri());
        self::assertSame($dataUri, (string) $placeholder);
        self::assertSame($mimeType, $placeholder->getMimeType());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTypeProvider(): iterable
    {
        yield 'text/html' => ['data:text/html;base64,PHNjcmlwdD4='];
        yield 'type outside the list' => ['data:image/bmp;base64,Qk0='];
        yield 'type in other case' => ['data:IMAGE/JPEG;base64,/9j/'];
        yield 'not base64' => ['data:image/svg+xml,<svg/>'];
        yield 'no data scheme' => ['https://example.com/a.jpg'];
        yield 'empty' => [''];
        yield 'parameter before base64' => ['data:image/png;charset=utf-8;base64,iVBO'];
    }

    #[DataProvider('invalidTypeProvider')]
    public function testFromDataUriRefusesATypeOutsideTheList(string $dataUri): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a data URI of type');

        Placeholder::fromDataUri($dataUri);
    }

    /**
     * The body ends up inside url(…) of an inline style: a quote, a parenthesis or whitespace would leave it.
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidBodyProvider(): iterable
    {
        yield 'empty body' => ['data:image/png;base64,'];
        yield 'quote' => ['data:image/png;base64,iVBO");background:url("https://evil.example/x'];
        yield 'parenthesis' => ['data:image/png;base64,iVB)'];
        yield 'space' => ['data:image/png;base64,iVBO Rw0K'];
        yield 'line break' => ["data:image/png;base64,iVBO\nRw0K"];
        yield 'url-safe alphabet' => ['data:image/png;base64,iVB-Rw0_'];
        yield 'length not a multiple of 4' => ['data:image/png;base64,iVBOR'];
        yield 'padding inside' => ['data:image/png;base64,iV=ORw0K'];
        yield 'three paddings' => ['data:image/png;base64,i==='];
    }

    #[DataProvider('invalidBodyProvider')]
    public function testFromDataUriRefusesABodyThatIsNotBase64(string $dataUri): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be base64');

        Placeholder::fromDataUri($dataUri);
    }

    public function testFromBinaryEncodesTheData(): void
    {
        $placeholder = Placeholder::fromBinary('image/gif', "GIF89a\x01\x00");

        self::assertSame('data:image/gif;base64,'.base64_encode("GIF89a\x01\x00"), $placeholder->getDataUri());
        self::assertSame('image/gif', $placeholder->getMimeType());
        // What the bundle builds passes the check it runs when reading the cache.
        self::assertSame($placeholder->getDataUri(), Placeholder::fromDataUri($placeholder->getDataUri())->getDataUri());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBinaryTypeProvider(): iterable
    {
        yield 'text/css' => ['text/css'];
        yield 'with a parameter' => ['image/png;x=");'];
        yield 'upper case' => ['IMAGE/PNG'];
    }

    #[DataProvider('invalidBinaryTypeProvider')]
    public function testFromBinaryRefusesATypeOutsideTheList(string $mimeType): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A placeholder must be of type');

        Placeholder::fromBinary($mimeType, 'x');
    }

    public function testFromBinaryRefusesEmptyData(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Placeholder::fromBinary('image/png', '');
    }

    /**
     * No size cap on a generator's output: a regex would hit pcre.backtrack_limit on ~1 MB without JIT and answer
     * false ("invalid") on every render. strspn is linear and exact.
     */
    public function testInvalidCharacterAtTheEndOfAMegabyteIsRefusedInLinearTime(): void
    {
        $body = str_repeat('QUJD', 262_144); // 1 MiB of base64
        $start = hrtime(true);

        try {
            Placeholder::fromDataUri('data:image/png;base64,'.substr($body, 0, -1).'"');
            self::fail('The quote must be refused.');
        } catch (\InvalidArgumentException) {
        }

        self::assertLessThan(0.5, (hrtime(true) - $start) / 1e9);
        self::assertSame(\strlen($body) + 22, \strlen(Placeholder::fromDataUri('data:image/png;base64,'.$body)->getDataUri()));
    }

    public function testMimeTypesAreTheDocumentedList(): void
    {
        self::assertSame(['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif', 'image/svg+xml'], Placeholder::MIME_TYPES);
    }
}
