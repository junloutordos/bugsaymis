<?php

namespace App\Http\Controllers\RequestCenter;

use App\Http\Controllers\Controller;
use App\Models\RequestCenter\Setting;
use App\Models\RequestCenter\Ticket;
use Inertia\Inertia;

/** The public "Now serving" screen: numbers and window names only. */
class DisplayController extends Controller
{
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

        return [
            'serving' => Ticket::with('window')->where('day', $today)->where('status', 'serving')->orderByDesc('called_at')->get()
                ->map(fn (Ticket $t) => ['code' => $t->code, 'window' => $t->window->name, 'called_at' => $t->called_at->toIso8601String()])->all(),
            'waiting' => Ticket::where('day', $today)->where('status', 'waiting')->orderByDesc('priority')->orderBy('created_at')->orderBy('id')
                ->limit(8)->get()->map->code->all(),
        ];
    }
}
