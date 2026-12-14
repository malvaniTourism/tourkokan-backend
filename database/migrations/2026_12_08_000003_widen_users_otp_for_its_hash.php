<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `users.otp` was created as an unsigned INT, for the six-digit code. Since OTPs are stored
 * as an HMAC (User::hashOtp — 64 hex characters), the column cannot hold them: with strict
 * mode off MySQL keeps only the leading digits ("4" from "4f1a…"), so verifyOtp compared
 * the code against a truncated hash and every OTP failed as "Invalid OTP".
 *
 * Widen it to fit the hash. Whatever is in it now is a truncated hash that can never
 * match, and OTPs expire within minutes anyway, so it is cleared rather than converted.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('UPDATE users SET otp = NULL');
        DB::statement('ALTER TABLE users MODIFY otp VARCHAR(64) NULL');
    }

    public function down(): void
    {
        DB::statement('UPDATE users SET otp = NULL');
        DB::statement('ALTER TABLE users MODIFY otp INT UNSIGNED NULL');
    }
};
