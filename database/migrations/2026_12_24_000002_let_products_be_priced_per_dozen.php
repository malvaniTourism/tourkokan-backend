<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kokan mangoes are sold by the dozen, and the app's Add-Product form has offered
 * "per dozen" all along, but the column did not accept it, so saving such a product
 * failed. `per_dozen` joins the fixed list of units (Product::UNITS).
 */
return new class extends Migration
{
    private const BEFORE = ['per_night', 'per_person', 'per_plate', 'per_kg', 'per_hour', 'per_piece', 'per_package'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return; // SQLite stores an enum as text with no list to change
        }

        $this->setUnits([...self::BEFORE, 'per_dozen']);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // a product priced per dozen would block the narrower column, so it loses its unit
        DB::table('products')->where('unit', 'per_dozen')->update(['unit' => null]);
        $this->setUnits(self::BEFORE);
    }

    private function setUnits(array $units): void
    {
        $list = implode(', ', array_map(fn ($u) => "'{$u}'", $units));
        DB::statement("ALTER TABLE products MODIFY unit ENUM({$list}) NULL");
    }
};
