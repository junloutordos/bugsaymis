<?php

namespace App\Services\RequestCenter;

use SimpleSoftwareIO\QrCode\Facades\QrCode;

class Qr
{
    public static function dataUri(string $text): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode((string) QrCode::format('svg')->size(320)->margin(1)->generate($text));
    }
}
