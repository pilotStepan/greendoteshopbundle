<?php

namespace Greendot\EshopBundle\Tests\Schema;

use Greendot\EshopBundle\Schema\SchemaUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SchemaUrlTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string, ?string}>
     */
    public static function uploads(): iterable
    {
        yield 'leading slash'         => ['https://example.com', '/uploads/images/1.jpg', 'https://example.com/uploads/images/1.jpg'];
        yield 'no leading slash'      => ['https://example.com', 'uploads/images/1.jpg', 'https://example.com/uploads/images/1.jpg'];
        yield 'site URL with slash'   => ['https://example.com/', '/uploads/images/1.jpg', 'https://example.com/uploads/images/1.jpg'];
        yield 'windows-style path'    => ['https://example.com', '\\uploads\\images\\1.jpg', 'https://example.com/uploads/images/1.jpg'];
        yield 'already absolute'      => ['https://example.com', 'https://cdn.example.org/1.jpg', 'https://cdn.example.org/1.jpg'];
        yield 'null'                  => ['https://example.com', null, null];
        yield 'empty'                 => ['https://example.com', '  ', null];
    }

    #[DataProvider('uploads')]
    public function testUpload(string $absoluteUrl, ?string $path, ?string $expected): void
    {
        $this->assertSame($expected, SchemaUrl::upload($absoluteUrl, $path));
    }
}
