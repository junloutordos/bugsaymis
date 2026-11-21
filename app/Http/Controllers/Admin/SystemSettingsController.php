<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SystemSettings;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SystemSettingsController extends Controller
{
    private const GROUPS = [
        'maintenance' => 'Maintenance',
        'banner' => 'Announcement banner',
        'security' => 'Security',
        'notifications' => 'Notifications',
    ];

    public function __construct(private SystemSettings $settings) {}

    public function index(Request $request)
    {
        $definitions = config('system-settings.settings', []);

        $groups = [];
        foreach (self::GROUPS as $groupKey => $label) {
            $values = $this->settings->group($groupKey);
            $items = [];
            foreach ($definitions as $key => $def) {
                if ($def['group'] !== $groupKey) {
                    continue;
                }
                $item = [
                    'key' => $key,
                    'label' => $def['label'],
                    'type' => $def['type'],
                    'value' => $values[$key] ?? null,
                    'default' => isset($def['default_config']) ? config($def['default_config']) : ($def['default'] ?? null),
                ];
                $options = $this->options($def['rules']);
                if ($options !== null) {
                    $item['options'] = $options;
                }
                $items[] = $item;
            }
            $groups[] = ['key' => $groupKey, 'label' => $label, 'settings' => $items];
        }

        return Inertia::render('Admin/Settings/Index', [
            'groups' => $groups,
            'canManage' => (bool) $request->user()?->isSuperAdmin(),
        ]);
    }

    public function update(Request $request, string $group)
    {
        abort_unless(array_key_exists($group, self::GROUPS), 404);

        // Flat {"maintenance.enabled": true, ...}; Inertia's _method spoof field is not a setting.
        $this->settings->setMany($request->except(['_method', '_token']), $request->user(), $group);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Settings saved.']);
        }

        return back()->with('success', 'Settings saved.');
    }

    /** Allowed values when a rule is an "in:a,b,c" list. */
    private function options(array $rules): ?array
    {
        foreach ($rules as $rule) {
            if (is_string($rule) && str_starts_with($rule, 'in:')) {
                return explode(',', substr($rule, 3));
            }
        }

        return null;
    }
}
