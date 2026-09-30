<?php

namespace App\Services\Meetings;

use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class MeetingAudioStreamer
{
    public function respond(string $key, ?string $rangeHeader, string $mime = 'audio/webm'): Response
    {
        $disk = Storage::disk('s3');
        $size = $disk->size($key);

        [$start, $end, $partial] = $this->parseRange($rangeHeader, $size);
        if ($start === null) {
            return response('', 416, ['Content-Range' => "bytes */{$size}"]);
        }

        $headers = [
            'Content-Type' => $mime,
            'Accept-Ranges' => 'bytes',
            'Content-Length' => $end - $start + 1,
            'Cache-Control' => 'private, max-age=3600',
        ];
        if ($partial) {
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        return response()->stream(function () use ($disk, $key, $start, $end) {
            if ($disk instanceof AwsS3V3Adapter) {
                $object = $disk->getClient()->getObject([
                    'Bucket' => config('filesystems.disks.s3.bucket'),
                    'Key' => $disk->path($key),
                    'Range' => "bytes={$start}-{$end}",
                ]);
                $body = $object['Body'];
                while (! $body->eof()) {
                    echo $body->read(65536);
                }

                return;
            }

            echo substr($disk->get($key), $start, $end - $start + 1); // local/fake disk (tests)
        }, $partial ? 206 : 200, $headers);
    }

    /** @return array{0:?int,1:int,2:bool} start (null = unsatisfiable), end, isPartial */
    private function parseRange(?string $header, int $size): array
    {
        if (! $header) {
            return [0, max(0, $size - 1), false];
        }
        if (! preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) || ($m[1] === '' && $m[2] === '')) {
            return [null, 0, false];
        }

        if ($m[1] === '') {                       // suffix range: last N bytes
            $length = (int) $m[2];
            $start = max(0, $size - $length);
            $end = $size - 1;
        } else {
            $start = (int) $m[1];
            $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        }

        if ($start >= $size || $start > $end) {
            return [null, 0, false];
        }

        return [$start, $end, true];
    }
}
