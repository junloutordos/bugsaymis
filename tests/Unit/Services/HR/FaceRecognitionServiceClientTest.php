<?php

namespace Tests\Unit\Services\HR;

use App\Services\HR\FaceRecognitionService;
use Tests\TestCase;

class FaceRecognitionServiceClientTest extends TestCase
{
    public function test_the_rekognition_client_is_built_once_and_reused(): void
    {
        $service = app(FaceRecognitionService::class);
        $client = new \ReflectionMethod($service, 'rekognition');
        $client->setAccessible(true);

        // A punch makes up to 8 Rekognition calls; each fresh client costs a credential lookup and a TLS handshake.
        $this->assertSame($client->invoke($service), $client->invoke($service));
    }
}
