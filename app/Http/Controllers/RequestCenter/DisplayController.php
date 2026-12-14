<?php

namespace App\Http\Controllers\RequestCenter;

use App\Http\Controllers\Controller;
use App\Models\RequestCenter\Line;
use App\Models\RequestCenter\Setting;
use App\Models\RequestCenter\Ticket;
use App\Services\RequestCenter\JoinCode;
use App\Services\RequestCenter\Qr;
use App\Services\RequestCenter\QueueDesk;
use Inertia\Inertia;

/** The public "Now serving" screen: numbers and window names only. */
class DisplayController extends Controller
{
    public function __construct(private QueueDesk $desk, private JoinCode $codes) {}

    public function show(string $key)
    {
        $this->check($key);

        return Inertia::render('RequestCenter/Display', ['displayKey' => $key, 'initial' => $this->payload()]);
    }

    public function data(string $key)
    {
        $this->check($key);

        return response()->json($this->payload());
    }

    private function check(string $key): void
    {
        abort_unless(hash_equals((string) Setting::get('display_key'), $key), 404);
    }

    private function payload(): array
    {
        $today = now('Asia/Manila')->toDateString();
        $lines = Line::where('is_active', true)->orderBy('id')->get();

        return [
            'serving' => Ticket::with('window')->where('day', $today)->where('status', 'serving')->orderByDesc('called_at')->limit(4)->get()
                ->map(fn (Ticket $t) => ['code' => $t->code, 'window' => $t->window?->name, 'called_at' => $t->called_at->toIso8601String()])->all(),
            'lines' => $lines->map(fn (Line $l) => ['name' => $l->name, 'waiting' => $this->desk->waiting($l)->take(4)->map->code->values()->all()])->all(),
            'join' => $lines->contains('is_open', true) ? Qr::dataUri($this->codes->url()) : null,
        ];
    }
}
