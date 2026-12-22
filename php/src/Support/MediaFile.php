<?php
declare(strict_types=1);

namespace Tds\Ext\WebsiteCms\Support;

/**
 * Rules for an uploaded image (`cms_media`): which formats, how big, how it is
 * addressed and how it is served.
 *
 * The format is decided by the bytes, never by the client's media type or file
 * name, both of which are attacker-supplied on a multipart upload. SVG is
 * accepted because logos are usually drawn as vectors, but only without script,
 * event handlers, `javascript:` or `foreignObject`, and it is always served
 * with a sandboxing CSP, so even a file opened directly runs nothing.
 *
 * Pure functions with no PDO/PSR dependency, like `LegalDocFile`, so the module
 * test exercises them without a database.
 */
final class MediaFile
{
    /** A logo is a few kilobytes; a megabyte leaves room for a large PNG. */
    public const MAX_BYTES = 1024 * 1024;

    public const PNG = 'image/png';
    public const JPEG = 'image/jpeg';
    public const WEBP = 'image/webp';
    public const SVG = 'image/svg+xml';

    /** Served with every image: no sniffing, nothing executable, cached for good. */
    public const HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        'Cache-Control' => 'public, max-age=31536000, immutable',
    ];

    /** A fresh, unguessable address for one upload. */
    public static function newKey(): string
    {
        return bin2hex(random_bytes(12));
    }

    /** Keys are 24 lowercase hex characters; they appear in the public URL. */
    public static function keyValid(string $key): bool
    {
        return preg_match('/^[a-f0-9]{24}$/', $key) === 1;
    }

    /** The image type the bytes are, or null for anything else (and for unsafe SVG). */
    public static function sniff(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return self::PNG;
        }
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return self::JPEG;
        }
        if (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
            return self::WEBP;
        }
        return self::looksLikeSafeSvg($bytes) ? self::SVG : null;
    }

    /**
     * An SVG document: after an optional BOM, XML declaration, comments and
     * doctype the root element is `<svg`, and none of the active parts appear.
     */
    public static function looksLikeSafeSvg(string $bytes): bool
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $bytes) ?? '';
        $head = preg_replace('/^(\s*(<\?xml[^>]*\?>|<!--.*?-->|<!DOCTYPE[^>]*>))*\s*/is', '', $text) ?? '';
        if (preg_match('/^<svg[\s>]/i', $head) !== 1) {
            return false;
        }
        return preg_match('/<script|<foreignObject|\son[a-z]+\s*=|javascript:|<!ENTITY/i', $text) !== 1;
    }

    /**
     * A file name safe to store and to echo in an editor listing: everything
     * outside `[A-Za-z0-9._-]` collapses to `_`.
     */
    public static function sanitizeFilename(string $name): string
    {
        $safe = trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?? '', '._-');
        return substr($safe === '' ? 'bild' : $safe, -255);
    }
}
