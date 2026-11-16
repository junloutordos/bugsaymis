<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Safe delivery of user-uploaded files from the app's own origin.
 *
 * Uploaded files were served inline with a CLIENT-supplied (or storage-derived) content type, so an uploaded .html/.svg
 * executed as script on the MIS origin. This decides the type from the file's own bytes and only lets a small set of
 * passive types render in the browser; everything else downloads as an opaque attachment.
 */
final class SafeFile
{
    /** Types a browser can show without running active content. */
    private const INLINE_SAFE = ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /** Types that can carry script and must never be stored or rendered from the app origin. */
    private const ACTIVE = ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xml', 'application/xml', 'text/javascript', 'application/javascript', 'application/x-javascript'];

    public static function sniff(string $bytes): string
    {
        return (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream';
    }

    /** True when the bytes are (or look like) script-capable markup, whatever the client claimed. */
    public static function isDangerous(string $bytes): bool
    {
        if (in_array(self::sniff($bytes), self::ACTIVE, true)) {
            return true;
        }

        // finfo can call a short snippet text/plain; catch the obvious active-content openers anyway.
        return (bool) preg_match('/<\s*(script|html|svg|iframe|object|embed|body|meta\s+http-equiv)\b/i', substr($bytes, 0, 4096));
    }

    /** @return array<string,string> response headers */
    public static function headers(string $bytes, string $filename): array
    {
        $mime = self::sniff($bytes);
        $inline = in_array($mime, self::INLINE_SAFE, true) && ! self::isDangerous($bytes);

        $fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($filename)) ?: 'file';

        return [
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition($inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT, basename($filename) ?: 'file', $fallback),
            'X-Content-Type-Options' => 'nosniff',
        ];
    }
}
