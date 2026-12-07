<?php

namespace App\Services;

use App\Models\User;

/**
 * Screenshot "highlight" slides of a release (app_versions.highlights).
 * Filtering happens server-side so a slide a user may not see never reaches their browser or inbox.
 */
class AppVersionHighlights
{
    private const KEYS = ['type', 'title', 'body', 'image', 'alt', 'permission', 'route', 'anchor', 'cta'];

    /**
     * Slides the user may see, normalized and re-indexed.
     * Only `type: image` slides with a title and an image are rendered; anything else is skipped.
     */
    public static function forUser(?array $highlights, ?User $user): array
    {
        $out = [];

        foreach ($highlights ?? [] as $slide) {
            if (! is_array($slide) || ($slide['type'] ?? 'image') !== 'image') {
                continue;
            }
            if (blank($slide['title'] ?? null) || blank($slide['image'] ?? null)) {
                continue;
            }
            $permission = $slide['permission'] ?? null;
            if (filled($permission) && ! $user?->hasPermission($permission)) {
                continue;
            }

            $row = [];
            foreach (self::KEYS as $key) {
                $row[$key] = $slide[$key] ?? null;
            }
            $row['type'] = 'image';
            $row['alt'] = filled($row['alt']) ? $row['alt'] : $row['title'];
            $row['email_image'] = self::emailImageUrl($row['image']);
            $row['image'] = self::publicImageUrl($row['image']);

            $out[] = $row;
        }

        return $out;
    }

    /**
     * Mail apps such as Outlook do not render WebP, so the email uses a JPEG twin (same name) when one exists.
     */
    public static function emailImageUrl(string $path): string
    {
        if (! str_starts_with($path, 'http://') && ! str_starts_with($path, 'https://') && str_ends_with($path, '.webp')) {
            $twin = substr($path, 0, -5).'.jpg';
            if (is_file(public_path(ltrim($twin, '/')))) {
                return self::publicImageUrl($twin);
            }
        }

        return self::publicImageUrl($path);
    }

    public static function publicImageUrl(string $path): string
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return asset(ltrim($path, '/'));
    }
}
