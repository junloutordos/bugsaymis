<?php

namespace App\Support;

use App\Models\Facility;
use App\Models\FacilityRequest;

/**
 * Maps a FacilityRequest onto the fixed checkboxes of QMS form GSM-02
 * (Permit to Use School Facilities). Anything the printed form has no box
 * for lands in the form's own "Others" line.
 */
class FacilityPermitForm
{
    public const VENUES = [
        'Boardroom', 'Audio-Visual Room', 'Auditorium', 'Gymnasium',
        'Training Room', 'Conference Room', 'SLRC', 'Grounds',
    ];

    /** form label => [aliases used by the request form / legacy columns] */
    private const EQUIPMENT = [
        'Chairs'              => ['chairs'],
        'Tables'              => ['tables'],
        'Microphones'         => ['microphone', 'microphones', 'mic'],
        'White Board'         => ['whiteboard', 'white board'],
        'LCD Projector'       => ['projector', 'lcd projector'],
        'Electric Fans'       => ['electric fans', 'electric fan', 'elecfans'],
        'Airconditioning Unit' => ['airconditioner', 'airconditioning unit', 'aircon', 'air conditioner'],
        'Trash Bins'          => ['trashbins', 'trash bins', 'trash bin'],
    ];

    /** Left column then right column, as printed on the form. */
    private const ROW_ORDER = [
        ['Chairs', 'LCD Projector'],
        ['Tables', 'Electric Fans'],
        ['Microphones', 'Airconditioning Unit'],
        ['White Board', 'Trash Bins'],
    ];

    public static function build(FacilityRequest $fr): array
    {
        // Nature of activity: "Curricular" | "Co-Curricular" | "Others: detail"
        $natureRaw = trim((string) $fr->nature);
        $nature = $natureOther = '';
        if (stripos($natureRaw, 'others') === 0) {
            $nature = 'Others';
            $natureOther = trim(preg_replace('/^others:?\s*/i', '', $natureRaw));
        } elseif (strcasecmp($natureRaw, 'Co-Curricular') === 0) {
            $nature = 'Co-Curricular';
        } elseif (strcasecmp($natureRaw, 'Curricular') === 0) {
            $nature = 'Curricular';
        } elseif ($natureRaw !== '') {
            $nature = 'Others';
            $natureOther = $natureRaw;
        }

        [$venueChecked, $venueOther] = self::venues($fr);
        [$equipmentRows, $othersText] = self::equipment($fr);

        return [
            'nature'         => $nature,
            'natureOther'    => $natureOther,
            'venueOptions'   => self::VENUES,
            'venueChecked'   => $venueChecked,
            'venueOther'     => $venueOther,
            'equipmentRows'  => $equipmentRows,
            'othersText'     => $othersText,
        ];
    }

    private static function norm(string $v): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($v));
    }

    private static function venues(FacilityRequest $fr): array
    {
        $ids = $fr->venue;
        if (! is_array($ids)) {
            $ids = $ids ? [$ids] : [];
        }
        $ids = array_values(array_filter($ids));

        $names = [];
        if ($ids) {
            $names = Facility::whereIn('id', $ids)->pluck('name')->all();
            if (! $names) {
                $names = array_map('strval', $ids); // legacy: names stored directly
            }
        }

        $formKeys = [];
        foreach (array_merge(self::VENUES, ['Dormitory']) as $label) {
            $formKeys[self::norm($label)] = $label;
        }

        $checked = [];
        $other = [];
        foreach ($names as $name) {
            $key = self::norm((string) $name);
            if (isset($formKeys[$key])) {
                $checked[] = $formKeys[$key];
            } else {
                $other[] = $name;
            }
        }

        return [$checked, implode(', ', $other)];
    }

    private static function equipment(FacilityRequest $fr): array
    {
        $selected = $fr->equipment;
        if (! is_array($selected)) {
            $selected = $selected ? [$selected] : [];
        }
        $qtys = $fr->equipment_quantities;
        if (! is_array($qtys)) {
            $qtys = $qtys ? (json_decode($qtys, true) ?: []) : [];
        }

        $byLabel = [];
        $unmatched = [];

        foreach ($selected as $name) {
            $label = self::labelFor((string) $name);
            $qty = $qtys[$name] ?? null;
            if ($label) {
                $byLabel[$label] = ['checked' => true, 'qty' => $qty];
            } else {
                $unmatched[] = $qty ? "{$name} ({$qty})" : $name;
            }
        }

        // Legacy per-item columns (chairs, tables, mic, ...)
        foreach (['chairs' => 'Chairs', 'tables' => 'Tables', 'mic' => 'Microphones', 'whiteboard' => 'White Board',
                  'projector' => 'LCD Projector', 'elecfans' => 'Electric Fans', 'aircon' => 'Airconditioning Unit',
                  'trashbins' => 'Trash Bins'] as $col => $label) {
            if (! isset($byLabel[$label]) && (int) $fr->{$col} > 0) {
                $byLabel[$label] = ['checked' => true, 'qty' => (int) $fr->{$col}];
            }
        }

        $rows = [];
        foreach (self::ROW_ORDER as $pair) {
            $rows[] = array_map(fn ($label) => [
                'label'   => $label,
                'checked' => $byLabel[$label]['checked'] ?? false,
                'qty'     => $byLabel[$label]['qty'] ?? null,
            ], $pair);
        }

        if (! empty($fr->others)) {
            $unmatched[] = $fr->others;
        }

        return [$rows, implode(', ', $unmatched)];
    }

    private static function labelFor(string $name): ?string
    {
        $n = strtolower(trim($name));
        foreach (self::EQUIPMENT as $label => $aliases) {
            if ($n === strtolower($label) || in_array($n, $aliases, true)) {
                return $label;
            }
        }

        return null;
    }
}
