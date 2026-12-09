<?php

namespace App\Http\Middleware;

use App\Services\Signature\SignedPdfRegistry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fingerprints every signed PDF the web app sends. A generator marks the request with SignedPdfRegistry::tag();
 * here the finished PDF body is hashed and registered against each tagged document. Does nothing for requests
 * that were not tagged, so ordinary responses are never read.
 */
class CaptureSignedPdfs
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (SignedPdfRegistry::tags() === [] || ! str_contains((string) $response->headers->get('Content-Type'), 'pdf')) {
            return $response;
        }

        $register = function (string $bytes): void {
            foreach (SignedPdfRegistry::tags() as [$type, $id]) {
                app(SignedPdfRegistry::class)->issued($bytes, $type, $id); // registers only documents that carry a signature
            }
        };

        if ($response instanceof StreamedResponse && $response->getCallback()) {
            $original = $response->getCallback();
            $response->setCallback(function () use ($original, $register) {
                ob_start();
                $original();
                $bytes = (string) ob_get_clean();
                $register($bytes);
                echo $bytes;
            });
        } elseif ($response instanceof BinaryFileResponse) {
            $register((string) file_get_contents($response->getFile()->getPathname()));
        } elseif (is_string($content = $response->getContent())) {
            $register($content);
        }

        return $response;
    }
}
