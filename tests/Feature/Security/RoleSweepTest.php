<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Pen-test harness (dev scratch DB only). Logs in as a plain employee with NO roles/permissions and calls every
 * authenticated route that has no permission/role middleware. A 403 means something guards it; a 2xx/422/500 means the
 * request got past authorization (candidate hole); 404 is inconclusive (route-model binding failed first).
 * Runs only with SECURITY_SWEEP=1. Output: storage/sweep-results.json
 */
class RoleSweepTest extends TestCase
{
    use RefreshDatabase;

    private const SKIP = '#^(logout|impersonate|dyna|api/dyna|api/internal|auth/|downloads/|storage/|broadcasting|_|up$|livewire|pulse|api/webhooks|iclock|horizon|telescope)#';

    public function test_plain_employee_sweep(): void
    {
        if (! env('SECURITY_SWEEP')) {
            $this->markTestSkipped('Set SECURITY_SWEEP=1');
        }

        Http::fake(); Mail::fake(); Notification::fake(); Queue::fake(); Bus::fake(); Event::fake();
        Storage::fake('s3'); Storage::fake('local');
        $this->withoutVite();

        $user = User::factory()->create(['name' => 'Plain Sweep', 'email' => 'plain.sweep@crc.pshs.edu.ph', 'status' => 'active']);
        $persona = env('SWEEP_PERSONA', 'plain');

        $results = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (preg_match(self::SKIP, $uri)) {
                continue;
            }
            $mw = implode(' ', array_map(fn ($m) => is_string($m) ? $m : 'closure', $route->gatherMiddleware()));
            $hasAuth = preg_match('/(^| )auth($|:| )|Authenticate/', $mw);
            $hasAuthz = preg_match('/permission|CheckPermission|RoleMiddleware|role:|can:|EnsureHazard|NoSelfApproval|EnsureDyna|swr\.agent|student\.|attendance\.|ict-agent|signed|EnsureEmployee/', $mw);
            if (! $hasAuth || $hasAuthz) {
                continue;
            }

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $path = '/'.preg_replace_callback('/\{([^}?]+)(\?)?\}/', function ($m) use ($route) {
                    $name = $m[1];
                    $where = $route->wheres[$name] ?? null;
                    if ($where && ! preg_match('/^'.$where.'$/', '1')) {
                        return str_contains($where, 'itjr') ? 'ITJR-2026-0001' : (preg_match('/^'.$where.'$/', 'a1') ? 'a1' : '1');
                    }

                    return '1';
                }, $uri);

                DB::beginTransaction();
                try {
                    $res = $this->actingAs($user)->call($method, $path, [], [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
                    $status = $res->getStatusCode();
                    $body = substr(preg_replace('/\s+/', ' ', (string) $res->getContent()), 0, 120);
                    $loc = $res->headers->get('Location');
                } catch (\Throwable $e) {
                    $status = 599;
                    $body = substr(get_class($e).': '.$e->getMessage(), 0, 120);
                    $loc = null;
                } finally {
                    DB::rollBack();
                }
                $results[] = ['m' => $method, 'uri' => $uri, 'status' => $status, 'loc' => $loc, 'body' => $body, 'action' => $route->getActionName(), 'persona' => $persona];
            }
        }

        file_put_contents(storage_path('sweep-results-'.$persona.'.json'), json_encode($results, JSON_PRETTY_PRINT));
        $this->assertNotEmpty($results);
    }
}
