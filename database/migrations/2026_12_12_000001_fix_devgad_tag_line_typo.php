<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Devgad's tag line came in from the site seed (excels/tourkokan.csv) as
 * "Land of Exquisite Alphonso Mangoeso king" — "o king" is a stray fragment.
 * The Marathi line beside it means "Land of delicious Alphonso mangoes", so
 * the English is corrected to match.
 *
 * Matched on the exact old text, not on an id or a name: the id differs
 * between databases, and a tag line someone has already corrected (or
 * rewritten) in the admin panel is theirs and is left alone. `down()` puts the
 * typo back only where this migration's own text is still in place.
 */
return new class extends Migration
{
    private const OLD = 'Land of Exquisite Alphonso Mangoeso king';

    private const NEW = 'Land of Exquisite Alphonso Mangoes';

    public function up(): void
    {
        DB::table('sites')->where('tag_line', self::OLD)
            ->update(['tag_line' => self::NEW, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('sites')->where('tag_line', self::NEW)
            ->update(['tag_line' => self::OLD, 'updated_at' => now()]);
    }
};
