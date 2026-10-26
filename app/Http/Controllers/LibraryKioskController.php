<?php

namespace App\Http\Controllers;

use App\Services\Library\LibraryVisitorResolver;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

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

        // The kiosk page is public and employee ids/badges are short, so never echo an employee's
        // full name back to whoever typed the id; students keep the existing greeting.
        $name = $row['borrower_type'] === 'employee' ? $this->maskName($row['student_name']) : $row['student_name'];

        return response()->json([
            'ok'            => true,
            'student_name'  => $name,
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

        // The route throttle counts requests; this counts scans so a flood can't ride a few big batches.
        // Bucket on the real client: the origin only accepts Cloudflare traffic, which sets CF-Connecting-IP
        // itself, whereas $request->ip() follows a client-supplied X-Forwarded-For (trustProxies is '*').
        $cf = $request->headers->get('CF-Connecting-IP');
        $ip = $cf && filter_var($cf, FILTER_VALIDATE_IP) ? $cf : $request->ip();
        // increment() is atomic, so concurrent batches can't both slip under the cap.
        if (RateLimiter::increment('library-kiosk-sync-scans:'.$ip, 3600, count($data['scans'])) > 600) {
            abort(429, 'Too many scans');
        }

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

    /** "JUAN DELA CRUZ" -> "J*** D*** C***" */
    private function maskName(?string $name): ?string
    {
        if (! $name) {
            return null;
        }

        return collect(preg_split('/\s+/', trim($name)))
            ->map(fn ($w) => mb_substr($w, 0, 1).'***')
            ->implode(' ');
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
