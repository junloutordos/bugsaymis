<?php

namespace App\Services\RequestCenter;

use App\Mail\RequestCenter\CodeMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/** Six-digit code proving an outside requester owns their email address. */
class EmailCode
{
    private const MINUTES = 10;
    private const TRIES = 5;
    private const SENDS = 3;

    /** False when this address has had its share of codes for now. */
    public function send(string $email): bool
    {
        $email = mb_strtolower(trim($email));
        $recent = DB::table('rc_email_codes')->where('email', $email)->where('created_at', '>', now()->subMinutes(self::MINUTES))->count();
        if ($recent >= self::SENDS) {
            return false;
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        DB::table('rc_email_codes')->insert([
            'email' => $email, 'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(self::MINUTES), 'created_at' => now(), 'updated_at' => now(),
        ]);
        Mail::to($email)->send(new CodeMail($code));

        return true;
    }

    public function verify(string $email, string $code): bool
    {
        $row = $this->latest($email);
        if (! $row || $row->attempts >= self::TRIES || now()->gt($row->expires_at)) {
            return false;
        }
        if (Hash::check($code, $row->code_hash)) {
            return true;
        }
        DB::table('rc_email_codes')->where('id', $row->id)->increment('attempts');

        return false;
    }

    public function consume(string $email): void
    {
        DB::table('rc_email_codes')->where('email', mb_strtolower(trim($email)))->whereNull('consumed_at')->update(['consumed_at' => now()]);
    }

    private function latest(string $email): ?object
    {
        return DB::table('rc_email_codes')->where('email', mb_strtolower(trim($email)))->whereNull('consumed_at')->orderByDesc('id')->first();
    }
}
