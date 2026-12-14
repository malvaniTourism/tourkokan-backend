<?php

namespace Tests\Unit;

use App\Services\Community\PlaceNameMatcher;
use App\Services\Geo\BoundaryMap;
use App\Services\Geo\SiteGoogleMatcher;
use Tests\TestCase;

/**
 * When a Google answer is taken without a person looking. Two side-by-side
 * talukas inside a district: West (73.4–73.5) and East (73.5–73.6).
 */
class SiteGoogleMatcherTest extends TestCase
{
    private SiteGoogleMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();

        $square = fn ($x0, $y0, $w, $h) => ['type' => 'Polygon', 'coordinates' => [[[$x0, $y0], [$x0 + $w, $y0], [$x0 + $w, $y0 + $h], [$x0, $y0 + $h], [$x0, $y0]]]];

        $this->matcher = new SiteGoogleMatcher(new BoundaryMap(['features' => [
            ['properties' => ['name' => SiteGoogleMatcher::DISTRICT], 'geometry' => $square(73.4, 16.0, 0.2, 0.2)],
            ['properties' => ['name' => 'West'], 'geometry' => $square(73.4, 16.0, 0.1, 0.2)],
            ['properties' => ['name' => 'East'], 'geometry' => $square(73.5, 16.0, 0.1, 0.2)],
        ]]), new PlaceNameMatcher());
    }

    private function place(string $name, float $lng, array $types = ['tourist_attraction'], float $lat = 16.1): array
    {
        return ['place_id' => strtolower(str_replace(' ', '-', $name)), 'name' => $name, 'lat' => $lat, 'lng' => $lng, 'types' => $types];
    }

    public function test_a_named_place_in_its_own_taluka_is_taken(): void
    {
        $result = $this->matcher->decide(['name' => 'Kolamb Beach', 'taluka' => 'West'], [$this->place('Kolamb Beach', 73.45, ['natural_feature'])]);

        $this->assertSame(['auto', 'West'], [$result['decision'], $result['taluka']]);
    }

    public function test_the_same_name_in_another_taluka_waits_for_a_person(): void
    {
        $result = $this->matcher->decide(['name' => 'Kolamb Beach', 'taluka' => 'West'], [$this->place('Kolamb Beach', 73.58)]);

        $this->assertSame(['review', ['other_taluka']], [$result['decision'], $result['reasons']]);
    }

    public function test_just_over_the_border_is_still_its_taluka(): void
    {
        // 0.005° (about half a kilometre) into East.
        $result = $this->matcher->decide(['name' => 'Kolamb Beach', 'taluka' => 'West'], [$this->place('Kolamb Beach', 73.505)]);

        $this->assertSame('auto', $result['decision']);
    }

    public function test_a_beach_is_not_answered_by_the_village_it_is_named_after(): void
    {
        $result = $this->matcher->decide(['name' => 'Kolamb Beach', 'taluka' => 'West'], [$this->place('Kolamb', 73.45, ['locality', 'political'])]);

        $this->assertSame('review', $result['decision']);
        $this->assertContains('village_not_place', $result['reasons']);
    }

    public function test_a_village_must_be_a_village_on_google(): void
    {
        $village = ['name' => 'Kolamb', 'taluka' => 'West', 'village' => true];

        $this->assertSame('auto', $this->matcher->decide($village, [$this->place('Kolamb', 73.45, ['locality', 'political'])])['decision']);
        $this->assertSame(['not_a_village'], $this->matcher->decide($village, [$this->place('Kolamb School', 73.45, ['school'])])['reasons']);
    }

    public function test_a_stop_must_be_a_bus_stop_and_never_the_temple_by_it(): void
    {
        $stop = ['name' => 'Rameshwar Mandir', 'stop' => true];

        $reasons = $this->matcher->decide($stop, [$this->place('Rameshwar Temple Bus Stand', 73.45, ['place_of_worship'])])['reasons'];
        $this->assertContains('name_differs', $reasons);
        $this->assertContains('not_a_bus_stop', $reasons);
        $this->assertSame('auto', $this->matcher->decide(['name' => 'Kolamb', 'stop' => true, 'taluka' => 'West'], [$this->place('Kolamb Bus Stop', 73.45, ['bus_stop'])])['decision']);
        // With no taluka it was searched district-wide: the same name is not enough.
        $this->assertSame(['review', ['stop_without_taluka']], array_values(array_intersect_key(
            $this->matcher->decide(['name' => 'Rameshwar Stop', 'stop' => true], [$this->place('Rameshwar', 73.45, ['bus_stop'])]),
            ['decision' => 1, 'reasons' => 1]
        )));
    }

    public function test_the_first_good_answer_wins_and_nothing_in_the_district_is_none(): void
    {
        $site = ['name' => 'Kolamb Beach', 'taluka' => 'West'];

        $result = $this->matcher->decide($site, [$this->place('Tarkarli Beach', 73.45), $this->place('Kolamb Beach', 73.46)]);
        $this->assertSame(['auto', 'kolamb-beach'], [$result['decision'], $result['candidate']['place_id']]);

        $this->assertSame(['none', ['outside_district']], array_values(array_intersect_key(
            $this->matcher->decide($site, [$this->place('Kolamb Beach', 73.20)]),
            ['decision' => 1, 'reasons' => 1]
        )));
        $this->assertSame(['not_found'], $this->matcher->decide($site, [])['reasons']);
    }

    public function test_the_search_says_what_and_where(): void
    {
        $this->assertSame('Kolamb bus stop, West taluka, Sindhudurg, Maharashtra', $this->matcher->query(['name' => 'Kolamb', 'stop' => true, 'taluka' => 'West']));
        $this->assertSame('Kolamb Bus Stand, Sindhudurg, Maharashtra', $this->matcher->query(['name' => 'Kolamb Bus Stand', 'stop' => true]));
        $this->assertSame('Rameshwar Temple, Kolamb, West taluka, Sindhudurg, Maharashtra', $this->matcher->query(['name' => 'Rameshwar Temple', 'village_name' => 'Kolamb', 'taluka' => 'West']));
    }

    /** Mistakes the first real sample made, now held back or taken. */
    public function test_names_from_the_first_real_run(): void
    {
        $decide = fn (array $site, string $google, array $types = ['tourist_attraction']) =>
            $this->matcher->decide($site + ['taluka' => 'West'], [$this->place($google, 73.45, $types)]);

        // Where the place is, in our name, never makes the taluka its answer.
        $this->assertContains('name_differs', $decide(['name' => 'Pendur (West) Grampanchayat', 'office' => true], 'West', ['administrative_area_level_4', 'political'])['reasons']);
        // Alike letters are not the same short name.
        $this->assertContains('name_differs', $decide(['name' => 'Palas', 'stop' => true], 'Palayewadi Bus Stop', ['bus_stop'])['reasons']);
        // The same words in another order, and a qualifier after a comma.
        $this->assertSame('auto', $decide(['name' => 'Narendra Dongar Hanuman Temple, Sawantwadi'], 'Lord Hanuman Temple, Narendra Dongar', ['hindu_temple'])['decision']);
        $this->assertSame('auto', $decide(['name' => 'Sonurli Grampanchayat', 'office' => true], 'Grampanchayat Sonurli', ['local_government_office'])['decision']);
        $this->assertSame('auto', $decide(['name' => 'Devbag Beach (Sangam)'], 'Devbagh Beach', ['beach'])['decision']);
        $this->assertSame('auto', $decide(['name' => 'Mangeli', 'village' => true], 'Mangali', ['locality', 'political'])['decision']);
        // Google may name more than we do, never less; one letter is not a spelling.
        $this->assertContains('name_differs', $decide(['name' => 'Modka Wad Pinguli', 'stop' => true], 'Pinguli', ['bus_stop'])['reasons']);
        $this->assertContains('name_differs', $decide(['name' => 'Herle', 'stop' => true], 'Sherle', ['bus_stop'])['reasons']);
        $this->assertSame('auto', $decide(['name' => 'Dhalavali Grampanchayat', 'office' => true], 'Dhalavali', ['locality', 'political'])['decision']);
        $this->assertSame('auto', $decide(['name' => 'Shree Dev Kunkeshwar Mandir'], 'Kunkeshwar mandir devgad', ['hindu_temple'])['decision']);
        // An office is a government office or its village, not what shares its name.
        $this->assertContains('not_an_office', $decide(['name' => 'Bandargaon Grampanchayat', 'office' => true], 'Kharepatan Bandargaon Masjid', ['mosque'])['reasons']);
        $this->assertSame('auto', $decide(['name' => 'Hirlok Grampanchayat', 'office' => true], 'Grampanchayat Hirlok', ['government_office'])['decision']);
        // Budruk is not Khurd; W and V are one letter.
        $this->assertContains('name_differs', $decide(['name' => 'Bandiwade Bk.', 'village' => true], 'Bandiwade Kh.', ['locality'])['reasons']);
        $this->assertSame('auto', $decide(['name' => 'Wayangani', 'village' => true], 'Vayangani', ['locality', 'political'])['decision']);
        // A stop: the very same name only, and never a temple's name alone.
        $this->assertContains('name_differs', $decide(['name' => 'Vetal', 'stop' => true], 'Vetal Bambarde', ['bus_stop'])['reasons']);
        $this->assertContains('name_differs', $decide(['name' => 'Kasral Gpo', 'stop' => true], 'Kasal Bus Stand', ['bus_station'])['reasons']);
        $this->assertSame('auto', $decide(['name' => 'Sade Waghotan', 'stop' => true], 'Sadevaghotan', ['bus_stop'])['decision']);
        $this->assertContains('stop_without_taluka', $this->matcher->decide(['name' => 'Ganesh Mandir', 'stop' => true], [$this->place('Ganesh Mandir', 73.45, ['bus_stop'])])['reasons']);
        // A village where buses stop is still judged as a village.
        $this->assertSame('auto', $decide(['name' => 'Kolamb', 'village' => true, 'stop' => true], 'Kolamb', ['locality', 'political'])['decision']);
        // A gram panchayat office may sit on its village's point; a fort may not.
        $this->assertSame('auto', $decide(['name' => 'Malkewadi Grampanchayat', 'office' => true], 'Malkewadi', ['locality', 'political'])['decision']);
        $this->assertContains('village_not_place', $decide(['name' => 'Nivti Fort'], 'Nivti', ['locality', 'political'])['reasons']);
    }
}
