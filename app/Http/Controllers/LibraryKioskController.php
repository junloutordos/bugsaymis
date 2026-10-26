<?php

namespace App\Http\Controllers;

use App\Services\Library\LibraryVisitorResolver;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LibraryKioskController extends Controller
{
    public function index()
    {
        return view('library.kiosk');
    }

    public function scan(Request $request, LibraryVisitorResolver $resolver)
    {
        $pisay = trim((string) $request->input('pisay'));
        if ($pisay === '') {
            return response()->json(['error' => 'Missing pisay_systemid'], 422);
        }

        $row = $this->record($resolver, $pisay, Carbon::now('Asia/Manila'), $request->input('uuid'));

        return response()->json([
            'ok'            => true,
            'student_name'  => $row['student_name'],
            'borrower_type' => $row['borrower_type'],
            'attendance_id' => $row['id'],
        ]);
    }

    /**
     * Replay scans the kiosk queued while the connection was down. Idempotent on `uuid`,
     * so a retried batch never double-counts. CSRF-exempt (route) because the cached kiosk
     * page's token may have expired during a long outage.
     */
    public function sync(Request $request, LibraryVisitorResolver $resolver)
    {
        // CSRF is off for this route, so close the cross-site paths instead: a browser can only
        // send application/json cross-origin after a CORS preflight (which this app never grants),
        // and any Origin header it does send must be this site.
        if (! $request->isJson()) {
            abort(415, 'JSON required');
        }
        $origin = $request->headers->get('Origin');
        if ($origin !== null && rtrim($origin, '/') !== $request->getSchemeAndHttpHost()) {
            abort(403, 'Cross-origin sync refused');
        }

        $data = $request->validate([
            'scans'              => 'required|array|max:100',
            'scans.*.uuid'       => 'required|string|max:40',
            'scans.*.value'      => 'required|string|max:100',
            'scans.*.scanned_at' => 'required|date',
        ]);

        $now = Carbon::now('Asia/Manila');
        $floor = $now->copy()->subDays(7);
        $done = [];

        foreach ($data['scans'] as $scan) {
            $at = Carbon::parse($scan['scanned_at'])->setTimezone('Asia/Manila');
            // A wrong kiosk clock must not poison the reports.
            if ($at->gt($now) || $at->lt($floor)) {
                $at = $now->copy();
            }
            $this->record($resolver, trim($scan['value']), $at, $scan['uuid']);
            $done[] = $scan['uuid'];
        }

        return response()->json(['ok' => true, 'synced' => $done]);
    }

    /** Service worker lives under /library/ so its scope covers the kiosk page. */
    public function serviceWorker()
    {
        return response()->file(public_path('library-kiosk-sw.js'), [
            'Content-Type'           => 'application/javascript',
            'Service-Worker-Allowed' => '/library/',
            'Cache-Control'          => 'no-cache',
        ]);
    }

    private function record(LibraryVisitorResolver $resolver, string $value, Carbon $at, ?string $uuid): array
    {
        if ($uuid) {
            $existing = DB::table('library_attendances')->where('client_uuid', $uuid)->first();
            if ($existing) {
                return ['id' => $existing->id, 'student_name' => $existing->student_name, 'borrower_type' => $existing->borrower_type];
            }
        }

        $snapshot = $resolver->resolve($value);
        $stamp = $at->toDateTimeString();
        $id = DB::table('library_attendances')->insertGetId($snapshot + [
            'client_uuid' => $uuid,
            'scanned_at'  => $stamp,
            'created_at'  => Carbon::now('Asia/Manila')->toDateTimeString(),
            'updated_at'  => Carbon::now('Asia/Manila')->toDateTimeString(),
        ]);

        return ['id' => $id, 'student_name' => $snapshot['student_name'], 'borrower_type' => $snapshot['borrower_type']];
    }
}
