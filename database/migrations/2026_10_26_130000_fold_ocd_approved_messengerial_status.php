<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The separate OCD approval step of the Messengerial Request was dropped (it is not in the QMS process; the
 * Division Chief approves, then Records processes). Rows already at "OCD Approved" simply become "Approved".
 * Data-only, so it is safe while the old code is still serving (it reads "Approved" everywhere).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('messengerial_requests')->where('status', 'OCD Approved')->update(['status' => 'Approved']);
    }

    public function down(): void
    {
        // Not reversible: which rows were once "OCD Approved" is not recorded, and "Approved" is valid on its own.
    }
};
