<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `max_towns` stopped being a ceiling: longer trips now get a town a day past
 * it (see App\Services\Trip\TownLimit). Only the admin-facing description
 * changes — the value is somebody's setting and is left exactly as it is.
 */
return new class extends Migration
{
    private const OLD = 'Most towns one trip may be based in';

    private const NEW = 'Towns allowed for a short trip; longer trips get one town per day, up to max_days';

    public function up(): void
    {
        DB::table('ai_configs')->where('key', 'max_towns')
            ->update(['description' => self::NEW, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('ai_configs')->where('key', 'max_towns')
            ->update(['description' => self::OLD, 'updated_at' => now()]);
    }
};
