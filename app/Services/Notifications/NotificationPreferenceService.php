<?php

namespace App\Services\Notifications;

use App\Models\User;
use App\Models\UserNotificationPreference;
use App\Models\UserNotificationSetting;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class NotificationPreferenceService
{
    public const CHANNELS = ['in_app', 'email'];

    /** @return array<string,array{label:string,description:string,mandatory:bool}> */
    public static function categories(): array
    {
        return config('notification_categories.categories');
    }

    public static function categoryFor(?string $requestType): string
    {
        $map = config('notification_categories.request_types');

        return $map[$requestType] ?? config('notification_categories.default_category');
    }

    public static function isMandatory(string $category): bool
    {
        return (bool) (self::categories()[$category]['mandatory'] ?? false);
    }

    /** Preferences apply to employee accounts only; students/parents are never gated. */
    public static function appliesTo(User $user): bool
    {
        return $user->isSelfServiceEligible();
    }

    /** Whether the user wants $category on $channel ('in_app' | 'email'). */
    public static function shouldDeliver(User $user, string $category, string $channel): bool
    {
        if (self::isMandatory($category) || ! self::appliesTo($user)) {
            return true;
        }

        $pref = UserNotificationPreference::where('user_id', $user->id)
            ->where('category', $category)
            ->first();

        return $pref ? (bool) $pref->{$channel} : true;
    }

    /**
     * Do Not Disturb silences real-time delivery (toast + Web Push) only; the
     * bell entry is still stored. Email is never affected.
     */
    public static function isDndActive(User $user, ?CarbonInterface $now = null): bool
    {
        if (! self::appliesTo($user)) {
            return false;
        }

        $s = UserNotificationSetting::where('user_id', $user->id)->first();
        if (! $s) {
            return false;
        }

        $now = ($now ?? now())->copy()->setTimezone(config('app.timezone'));

        if ($s->dnd_enabled && ($s->dnd_until === null || $s->dnd_until->isFuture())) {
            return true;
        }

        return $s->quiet_enabled && self::inQuietHours($s, $now);
    }

    /** Should a notification in $category be delivered live (toast + push) right now? */
    public static function shouldAlertNow(User $user, string $category): bool
    {
        return self::isMandatory($category) || ! self::isDndActive($user);
    }

    private static function inQuietHours(UserNotificationSetting $s, CarbonInterface $now): bool
    {
        if (! $s->quiet_start || ! $s->quiet_end) {
            return false;
        }

        $start = Carbon::parse($s->quiet_start, $now->timezone);
        $end   = Carbon::parse($s->quiet_end, $now->timezone);
        $days  = $s->quiet_days;
        $cur   = $now->copy()->setDate(2000, 1, 1)->format('H:i');
        $st    = $start->format('H:i');
        $en    = $end->format('H:i');

        $today = (int) $now->dayOfWeek;
        $dayOk = fn (int $d) => $days === null || $days === [] || in_array($d, $days, true);

        if ($st <= $en) {                       // same-day window
            return $cur >= $st && $cur < $en && $dayOk($today);
        }

        // Window crosses midnight: evening part belongs to today, morning part to yesterday.
        if ($cur >= $st) {
            return $dayOk($today);
        }

        return $cur < $en && $dayOk(($today + 6) % 7);
    }

    // ── Settings page payload / persistence ──────────────────────────────────

    public static function forUser(User $user): array
    {
        $prefs = UserNotificationPreference::where('user_id', $user->id)->get()->keyBy('category');
        $s     = UserNotificationSetting::where('user_id', $user->id)->first();

        $rows = [];
        foreach (self::categories() as $key => $meta) {
            $p = $prefs->get($key);
            $rows[] = [
                'key'         => $key,
                'label'       => $meta['label'],
                'description' => $meta['description'],
                'mandatory'   => $meta['mandatory'],
                'in_app'      => $meta['mandatory'] ? true : ($p ? $p->in_app : true),
                'email'       => $meta['mandatory'] ? true : ($p ? $p->email : true),
            ];
        }

        return [
            'categories' => $rows,
            'dnd' => [
                'active'        => self::isDndActive($user),
                'manual'        => (bool) ($s?->dnd_enabled && ($s->dnd_until === null || $s->dnd_until->isFuture())),
                'until'         => $s?->dnd_until?->toIso8601String(),
                'quiet_enabled' => (bool) $s?->quiet_enabled,
                'quiet_start'   => $s?->quiet_start ? substr($s->quiet_start, 0, 5) : '22:00',
                'quiet_end'     => $s?->quiet_end ? substr($s->quiet_end, 0, 5) : '07:00',
                'quiet_days'    => $s?->quiet_days ?? [],
            ],
        ];
    }

    /** @param array<int,array{category:string,in_app:bool,email:bool}> $rows */
    public static function savePreferences(User $user, array $rows): void
    {
        foreach ($rows as $r) {
            if (! isset(self::categories()[$r['category']]) || self::isMandatory($r['category'])) {
                continue;
            }

            if ($r['in_app'] && $r['email']) {            // back to default → no row
                UserNotificationPreference::where('user_id', $user->id)->where('category', $r['category'])->delete();
                continue;
            }

            UserNotificationPreference::updateOrCreate(
                ['user_id' => $user->id, 'category' => $r['category']],
                ['in_app' => $r['in_app'], 'email' => $r['email']],
            );
        }
    }

    public static function saveQuietHours(User $user, array $d): void
    {
        UserNotificationSetting::updateOrCreate(['user_id' => $user->id], [
            'quiet_enabled' => (bool) $d['quiet_enabled'],
            'quiet_start'   => $d['quiet_start'],
            'quiet_end'     => $d['quiet_end'],
            'quiet_days'    => array_values(array_map('intval', $d['quiet_days'] ?? [])),
        ]);
    }

    /** $duration: '1h' | '4h' | 'tomorrow' | 'indefinite' | 'off' */
    public static function pause(User $user, string $duration): void
    {
        $until = match ($duration) {
            '1h'       => now()->addHour(),
            '4h'       => now()->addHours(4),
            'tomorrow' => now()->timezone(config('app.timezone'))->addDay()->setTime(8, 0),
            default    => null,
        };

        UserNotificationSetting::updateOrCreate(['user_id' => $user->id], [
            'dnd_enabled' => $duration !== 'off',
            'dnd_until'   => $until,
        ]);
    }
}
