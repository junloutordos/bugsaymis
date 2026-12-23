<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StorageProxyController extends Controller
{
    /**
     * The only S3 key prefixes this proxy will stream. It used to serve any
     * existing key to any logged-in user (payroll, medical, WFH photos...).
     * Add a prefix here only when a feature really serves it through /media.
     */
    private const ALLOWED_PREFIXES = [
        'profile_pictures/',
        'signatures/',
        'rewards/gantimpala/signatures/',
        'chat/attachments/',
        'announcements/',
    ];

    private const CHAT_PREFIX = 'chat/attachments/';

    private const SIGNATURE_PREFIX = 'signatures/';

    private const GANTIMPALA_SIGNATURE_PREFIX = 'rewards/gantimpala/signatures/';

    /**
     * Serve a private S3 file through the app.
     * Requires authentication — prevents unauthenticated scraping.
     *
     * GET /media/{path}
     */
    public function serve(Request $request, string $path): StreamedResponse|\Illuminate\Http\Response
    {
        abort_unless($this->isAllowed($request, $path), 404);

        if (! Storage::disk('s3')->exists($path)) {
            abort(404);
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        $mime = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png'         => 'image/png',
            'gif'         => 'image/gif',
            'webp'        => 'image/webp',
            'svg'         => 'image/svg+xml',
            'pdf'         => 'application/pdf',
            default       => 'application/octet-stream',
        };

        // svg can carry inline <script> — never render it inline. Everything
        // that isn't a raster image is forced to download, using the caller's
        // display name (falls back to the storage path's basename).
        $isRasterImage = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
        $downloadName  = $request->query('name') ?: basename($path);

        $headers = [
            'Content-Type'           => $mime,
            'Cache-Control'          => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if (! $isRasterImage) {
            $headers['Content-Disposition'] = 'attachment; filename="' . addslashes($downloadName) . '"';
        }

        return response()->stream(function () use ($path) {
            $stream = Storage::disk('s3')->readStream($path);
            fpassthru($stream);
            fclose($stream);
        }, 200, $headers);
    }

    private function isAllowed(Request $request, string $path): bool
    {
        if (str_contains($path, '..') || str_contains($path, "\0")) {
            return false;
        }

        $allowed = false;
        foreach (self::ALLOWED_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                $allowed = true;
                break;
            }
        }
        if (! $allowed) {
            return false;
        }

        // A signature image is only ever served to the person it belongs to; documents embed it server-side.
        if (str_starts_with($path, self::SIGNATURE_PREFIX)) {
            $user = $request->user();

            return $user instanceof User
                && ($path === $user->electronic_signature
                    || $path === self::SIGNATURE_PREFIX.$user->electronic_signature
                    || str_starts_with($path, self::SIGNATURE_PREFIX."user_{$user->getKey()}_"));
        }

        // Copies kept on a nomination: only for those who can open the nomination page that shows them.
        if (str_starts_with($path, self::GANTIMPALA_SIGNATURE_PREFIX)) {
            $user = $request->user();

            return $user instanceof User && $user->hasPermission('rewards.gantimpala.view');
        }

        // Conversation attachments are private to the conversation's participants.
        if (str_starts_with($path, self::CHAT_PREFIX)) {
            $user = $request->user();

            return $user instanceof User
                && Message::where('attachment_path', $path)
                    ->whereHas('conversation.participants', fn ($q) => $q->where('users.id', $user->getKey()))
                    ->exists();
        }

        return true;
    }
}
