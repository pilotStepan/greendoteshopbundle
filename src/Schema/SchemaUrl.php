<?php

namespace Greendot\EshopBundle\Schema;

/**
 * Absolute URLs of uploaded files for schema.org markup.
 */
final class SchemaUrl
{
    /**
     * Joins the site URL and an upload path. Older uploads store Windows-style paths (\uploads\images\1.jpg),
     * which browsers accept in <img src> but which are not valid URLs; they come out with forward slashes.
     * Returns null for an empty path, so the property is left out of the markup.
     */
    public static function upload(string $absoluteUrl, ?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        $path = str_replace('\\', '/', trim($path));
        if (preg_match('#^https?://#i', $path) === 1) {
            return $path;
        }

        return rtrim($absoluteUrl, '/') . '/' . ltrim($path, '/');
    }
}
