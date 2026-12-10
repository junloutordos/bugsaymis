<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Access rules for the photo proxy routes. The file key comes from the URL, so a
 * key is only served when it sits in the route's own folder and the viewer is its
 * owner or already monitors that employee in the same module.
 */
class PrivatePhotoAccess
{
    /** Keys are written as "{folder}/{user id}/...". */
    public function ownerOfKey(string $key, string $folder): int
    {
        abort_unless(! str_contains($key, '..') && preg_match('#^'.preg_quote($folder, '#').'/(\d+)/#', $key, $m) === 1, 404);

        return (int) $m[1];
    }

    /** The owner of a pre-S3 WFH photo; any Drive file not recorded as one is refused. */
    public function ownerOfDriveWfhPhoto(string $fileId): int
    {
        abort_unless(preg_match('/^[a-zA-Z0-9_-]{10,}$/', $fileId) === 1, 404);

        $inLink = '%'.addcslashes($fileId, '_\\%').'%';

        $owner = DB::table('wfh_attendances')
            ->where('time_in_photo_file_id', $fileId)->orWhere('time_out_photo_file_id', $fileId)
            ->orWhere('time_in_photo_link', 'like', $inLink)->orWhere('time_out_photo_link', 'like', $inLink)
            ->value('user_id')
            ?? DB::table('wfh_accomplishments')
                ->where('google_drive_file_id', $fileId)->orWhere('google_drive_link', 'like', $inLink)
                ->value('user_id');

        abort_unless($owner, 404);

        return (int) $owner;
    }

    /** Same reach as the WFH monitoring list and attendance page. */
    public function authorizeWfh(User $viewer, int $ownerId): void
    {
        if ($viewer->id === $ownerId || $this->monitors($viewer, $ownerId, 'wfh.monitor')) {
            return;
        }

        $owner = User::find($ownerId);

        abort_unless($owner && (
            ($viewer->hasRole('DivisionChief') && $this->same($viewer->division_id, $owner->division_id))
            || ($viewer->hasRole('UnitHead') && $this->same($viewer->office_id, $owner->office_id))
        ), 403);
    }

    public function authorizeOnlinePunch(User $viewer, int $ownerId): void
    {
        abort_unless($viewer->id === $ownerId || $this->monitors($viewer, $ownerId, 'hr.online-punch.monitor'), 403);
    }

    public function authorizeFaceEnrollment(User $viewer, int $ownerId): void
    {
        abort_unless($viewer->id === $ownerId || $viewer->hasPermission('hr.face-enrollment.manage'), 403);
    }

    private function monitors(User $viewer, int $ownerId, string $permission): bool
    {
        if (! $viewer->hasPermission($permission)) {
            return false;
        }
        if ($viewer->isSuperAdmin() || $viewer->hasRole('HR')) {
            return true;
        }
        if ($viewer->hasRole('DivisionChief')) {
            return $this->same($viewer->division_id, User::whereKey($ownerId)->value('division_id'));
        }
        if ($viewer->hasRole('OCD')) {
            return $this->same($viewer->office_id, User::whereKey($ownerId)->value('office_id'));
        }

        return true;
    }

    private function same(mixed $mine, mixed $theirs): bool
    {
        return $mine !== null && (int) $mine === (int) $theirs;
    }
}
