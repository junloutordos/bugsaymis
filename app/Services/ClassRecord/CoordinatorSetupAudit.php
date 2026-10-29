<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Cache;

/**
 * A Homeroom Coordinator changed a teacher's Setup tab: leave an audit row every time, and tell the
 * teacher(s) on the record (bell only, at most once per coordinator+record every 15 minutes).
 */
class CoordinatorSetupAudit
{
    public function record(ClassRecord $record, User $coordinator, string $what, int $quarter): void
    {
        AuditLogger::log([
            'action' => 'class_record.setup_coordinator_edit',
            'auditable_type' => ClassRecord::class,
            'auditable_id' => $record->id,
            'new_values' => ['quarter' => $quarter, 'change' => $what, 'by' => $coordinator->name],
        ]);

        if (! Cache::add("cr-setup-notice:{$record->id}:{$coordinator->id}", 1, now()->addMinutes(15))) {
            return;
        }

        $label = trim(($record->subject_name ?? 'Class record').' — '.($record->year_level_section ?? ''), ' —');
        User::whereIn('id', $record->allTeacherIds())->get()->each(
            fn (User $teacher) => NotificationService::notifyUser(
                $teacher,
                'Class Record',
                $label,
                "Setup changed by Homeroom Coordinator {$coordinator->name}",
                route('class-records.page.show', $record->id),
                $what,
            )
        );
    }
}
