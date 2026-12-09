<?php

namespace App\Http\Controllers;

use App\Services\Signature\SignedPdfRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * Public "check a PDF file" for the verification pages. The file arrives as base64 in a JSON body (Cloudflare blocks
 * multipart uploads). `ref` is an opaque, encrypted pointer to the document the verification page is about.
 */
class PdfCheckController extends Controller
{
    private const MAX_BYTES = 15 * 1024 * 1024;

    public static function refFor(string $signableType, int $signableId): string
    {
        return Crypt::encryptString(json_encode([$signableType, $signableId]));
    }

    public function check(Request $request, SignedPdfRegistry $registry): JsonResponse
    {
        $data = $request->validate(['ref' => 'required|string', 'pdf_base64' => 'required|string']);

        try {
            [$type, $id] = json_decode(Crypt::decryptString($data['ref']), true, 4, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return response()->json(['message' => 'This verification page has expired. Scan the QR code again.'], 422);
        }

        $b64 = preg_replace('/^data:[^;]*;base64,/', '', $data['pdf_base64']);
        // Decoded size is about 3/4 of the encoded size: refuse before decoding anything large.
        if (strlen($b64) > (int) (self::MAX_BYTES * 4 / 3) + 8) {
            return response()->json(['message' => 'That file is too large to check (15 MB limit).'], 422);
        }
        $bytes = base64_decode($b64, true);
        if ($bytes === false) {
            return response()->json(['message' => 'That file could not be read.'], 422);
        }

        $result = $registry->check($bytes, (string) $type, (int) $id);

        return response()->json([
            'state' => $result['state'],
            'issued_at' => $result['issued_at']?->timezone('Asia/Manila')->format('F j, Y g:i A'),
            'older_than_latest_signature' => $result['older_than_latest_signature'],
            'document_has_records' => $result['document_has_records'] ?? true,
        ]);
    }
}
