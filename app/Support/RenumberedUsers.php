<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Translates a user id saved inside signed evidence (never rewritten) to the account's current id. */
final class RenumberedUsers
{
    public static function current(int $id): int
    {
        return (int) (DB::table('user_id_renumberings')->where('old_id', $id)->value('new_id') ?? $id);
    }
}
