<?php

namespace App\Services\Meetings;

use Aws\TranscribeService\TranscribeServiceClient;

class TranscribeClientFactory
{
    public function make(): TranscribeServiceClient
    {
        $config = [
            'region' => config('services.transcribe.region', 'ap-southeast-1'),
            'version' => 'latest',
        ];

        // Explicit credentials only when configured locally; otherwise the ECS task role
        // (same approach as DynaBedrockClientFactory).
        $key = config('filesystems.disks.s3.key');
        if ($key) {
            $config['credentials'] = [
                'key' => $key,
                'secret' => config('filesystems.disks.s3.secret'),
            ];
        }

        return new TranscribeServiceClient($config);
    }
}
