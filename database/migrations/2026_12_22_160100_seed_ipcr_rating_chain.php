<?php

use App\Services\IPCRV2\Rating\DefaultRatingChain;
use Illuminate\Database\Migrations\Migration;

/** Loads the approved default rating chain. Never overwrites a rule that already exists; no down() for that reason. */
return new class extends Migration
{
    public function up(): void
    {
        app(DefaultRatingChain::class)->apply();
    }
};
