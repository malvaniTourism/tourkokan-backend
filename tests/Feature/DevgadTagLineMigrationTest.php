<?php

namespace Tests\Feature;

use App\Models\Site;
use Tests\ApiTestCase;

/**
 * The "Mangoeso king" typo in Devgad's tag line, corrected by a data
 * migration that matches the exact old text — never an id, which differs
 * between databases, and never a line someone has since rewritten.
 */
class DevgadTagLineMigrationTest extends ApiTestCase
{
    private const OLD = 'Land of Exquisite Alphonso Mangoeso king';

    private const NEW = 'Land of Exquisite Alphonso Mangoes';

    private function migration(): object
    {
        return require database_path('migrations/2026_12_12_000001_fix_devgad_tag_line_typo.php');
    }

    private function site(string $name, ?string $tagLine): Site
    {
        return Site::create([
            'name' => $name, 'description' => 'A Kokan town used for testing.', 'tag_line' => $tagLine,
            'status' => true, 'submission_status' => 'approved',
        ]);
    }

    public function test_only_the_exact_typo_is_corrected_and_down_restores_it(): void
    {
        $devgad    = $this->site('Devgad', self::OLD);
        $rewritten = $this->site('Vijaydurg', 'Land of Exquisite Alphonso Mangoeso king and forts');
        $other     = $this->site('Malvan', 'Land of Malvani food');

        $this->migration()->up();

        $this->assertSame(self::NEW, $devgad->fresh()->getRawOriginal('tag_line'));
        $this->assertSame('Land of Exquisite Alphonso Mangoeso king and forts', $rewritten->fresh()->getRawOriginal('tag_line'));
        $this->assertSame('Land of Malvani food', $other->fresh()->getRawOriginal('tag_line'));

        $this->migration()->down();

        $this->assertSame(self::OLD, $devgad->fresh()->getRawOriginal('tag_line'));
        $this->assertSame('Land of Malvani food', $other->fresh()->getRawOriginal('tag_line'));
    }

    public function test_the_seed_file_no_longer_carries_the_typo(): void
    {
        $csv = file_get_contents(base_path('excels/tourkokan.csv'));

        $this->assertStringNotContainsString('Mangoeso', $csv);
        $this->assertStringContainsString('Devgad,देवगड,Sindhudurg,city,Depo,,' . self::NEW . ',', $csv);
    }
}
