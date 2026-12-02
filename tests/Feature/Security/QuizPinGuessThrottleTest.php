<?php

namespace Tests\Feature\Security;

use App\Models\Quiz\Quiz;
use App\Models\Quiz\QuizSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Security assessment 2026-12-02: the public quiz PIN lookup could be brute forced for class rosters.
 * Only WRONG guesses are limited: a whole class joins from one campus IP at the same moment.
 */
class QuizPinGuessThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeated_wrong_pins_are_blocked_on_lookup_and_join(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/quiz/lookup-pin', ['pin' => '000000'])->assertStatus(404);
        }

        $this->postJson('/quiz/lookup-pin', ['pin' => '000000'])->assertStatus(429);
        $this->postJson('/quiz/players/join', ['pin' => '000000', 'nickname' => 'x'])->assertStatus(429);
    }

    public function test_a_whole_class_using_the_right_pin_is_never_throttled(): void
    {
        $host = User::factory()->create();
        $quiz = Quiz::forceCreate(['title' => 'T', 'owner_id' => $host->id]);
        QuizSession::forceCreate(['quiz_id' => $quiz->id, 'host_user_id' => $host->id, 'game_pin' => '123456', 'status' => 'lobby']);

        for ($i = 0; $i < 80; $i++) {
            $this->postJson('/quiz/lookup-pin', ['pin' => '123456'])->assertOk();
        }
    }
}
