<?php

namespace Tests\Unit\Services\HR;

use App\Services\CampusPresenceService;
use App\Services\HR\DTRService;
use App\Services\HR\FaceRecognitionService;
use ReflectionMethod;
use Tests\TestCase;

class FaceRecognitionServiceLivenessTest extends TestCase
{
    private FaceRecognitionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new FaceRecognitionService(
            \Mockery::mock(DTRService::class),
            \Mockery::mock(CampusPresenceService::class),
        );
    }

    private function evaluate(string $challengeType, array $faceDetails): array
    {
        $method = new ReflectionMethod(FaceRecognitionService::class, 'evaluateChallenge');
        $method->setAccessible(true);

        return $method->invoke($this->service, $challengeType, $faceDetails);
    }

    public function test_turn_head_passes_when_yaw_range_meets_threshold(): void
    {
        $result = $this->evaluate('turn_head', [
            ['Pose' => ['Yaw' => 0.0]],
            ['Pose' => ['Yaw' => 15.0]],
            ['Pose' => ['Yaw' => 2.0]],
        ]);

        $this->assertTrue($result['pass']);
        $this->assertSame(15.0, $result['confidence']);
    }

    public function test_turn_head_fails_when_yaw_range_is_too_small(): void
    {
        $result = $this->evaluate('turn_head', [
            ['Pose' => ['Yaw' => 0.0]],
            ['Pose' => ['Yaw' => 5.0]],
            ['Pose' => ['Yaw' => 3.0]],
        ]);

        $this->assertFalse($result['pass']);
        $this->assertSame(5.0, $result['confidence']);
    }

    public function test_nod_passes_when_pitch_range_meets_threshold(): void
    {
        $result = $this->evaluate('nod', [
            ['Pose' => ['Pitch' => 0.0]],
            ['Pose' => ['Pitch' => -14.0]],
            ['Pose' => ['Pitch' => 1.0]],
        ]);

        $this->assertTrue($result['pass']);
        $this->assertSame(15.0, $result['confidence']);
    }

    public function test_nod_fails_when_pitch_range_is_too_small(): void
    {
        $result = $this->evaluate('nod', [
            ['Pose' => ['Pitch' => 0.0]],
            ['Pose' => ['Pitch' => 4.0]],
            ['Pose' => ['Pitch' => 2.0]],
        ]);

        $this->assertFalse($result['pass']);
        $this->assertSame(4.0, $result['confidence']);
    }

    public function test_nod_treats_missing_pose_data_as_zero(): void
    {
        $result = $this->evaluate('nod', [
            [],
            ['Pose' => ['Pitch' => 20.0]],
        ]);

        $this->assertTrue($result['pass']);
        $this->assertSame(20.0, $result['confidence']);
    }
}
